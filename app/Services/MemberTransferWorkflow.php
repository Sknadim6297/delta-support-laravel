<?php

namespace App\Services;

use App\Models\Member;
use App\Models\MemberTransfer;
use App\Models\MemberTransferSetting;
use App\Models\User;
use App\Support\MoneyDisplay;
use App\Support\WalletLedgerDirection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MemberTransferWorkflow
{
    public function __construct(
        private readonly WorkingWalletFunds $funds,
        private readonly WithdrawalBalances $balances,
        private readonly SpendableWallet $spendable,
        private readonly WalletLedgerPoster $ledger,
        private readonly MemberSecurityPin $pins,
        private readonly LocalTestMarker $marker,
    ) {
    }

    public function settings(): MemberTransferSetting
    {
        return MemberTransferSetting::current();
    }

    public function enabled(): bool
    {
        return $this->settings()->transfersEnabled();
    }

    /**
     * @return array{receiver: Member, amount: string, fee: string, total: string, available: string, source_wallet: string, destination_wallet: string, recipient_credit: string}
     */
    public function quote(Member $sender, string $receiverId, string $amount, string $sourceWallet = MemberTransfer::WALLET): array
    {
        $this->assertEnabled();
        $sourceWallet = $this->canonicalWallet($sourceWallet);
        $amount = $this->amount($amount);
        $receiver = $this->receiver($receiverId);
        $this->assertParty($sender, 'sender');
        $this->assertParty($receiver, 'receiver');
        $this->assertDistinct($sender, $receiver);
        $settings = $this->settings();
        $this->assertLimits($settings, $amount);
        $fee = $settings->calculateFee($amount);
        $total = bcadd($amount, $fee, 4);
        $available = $this->spendable->available($sender->fresh() ?? $sender);
        if (bccomp($available, $total, 4) === -1) {
            throw ValidationException::withMessages([
                'amount' => 'The available '.$this->walletLabel($sourceWallet).' balance is '.$available.' USDT.',
            ]);
        }
        $this->assertDaily($sender, $total, (string) $settings->daily_limit);

        return [
            'receiver' => $receiver,
            'amount' => $amount,
            'fee' => $fee,
            'total' => $total,
            'available' => $available,
            'source_wallet' => MemberTransfer::UNIFIED,
            'destination_wallet' => MemberTransfer::UNIFIED,
            'recipient_credit' => $amount,
        ];
    }

    /**
     * @param  array{receiver_member_id: string, amount: string, idempotency_key: string, security_pin: string, source_wallet?: string}  $input
     */
    public function execute(Member $sender, array $input): MemberTransfer
    {
        $this->assertEnabled();
        $amount = $this->amount((string) ($input['amount'] ?? ''));
        $sourceWallet = $this->canonicalWallet((string) ($input['source_wallet'] ?? MemberTransfer::UNIFIED));
        $receiverId = trim((string) ($input['receiver_member_id'] ?? ''));
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        $pin = (string) ($input['security_pin'] ?? '');
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Submit the transfer once with a valid idempotency key.',
            ]);
        }

        $receiver = $this->receiver($receiverId);
        $this->assertDistinct($sender, $receiver);
        $this->assertParty($sender, 'sender');
        $this->assertParty($receiver, 'receiver');
        $this->pins->authorizeTransaction($sender, $pin);

        try {
            return DB::transaction(function () use ($sender, $receiver, $amount, $key, $pin, $sourceWallet): MemberTransfer {
                [$lockedSender, $lockedReceiver] = $this->lockPair($sender, $receiver);
                $this->assertEnabled();
                $this->pins->assertCurrent($lockedSender, $pin);

                $existing = MemberTransfer::query()->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($existing) {
                    if ($existing->sender_member_id !== $lockedSender->member_id) {
                        throw new RuntimeException('This idempotency key belongs to another member. No funds were moved.');
                    }
                    if ((string) $existing->source_wallet !== $sourceWallet
                        || bccomp((string) $existing->amount, $amount, 4) !== 0
                        || $existing->receiver_member_id !== $lockedReceiver->member_id) {
                        throw new RuntimeException('This idempotency key was already used for a different transfer. No funds were moved.');
                    }

                    return $existing;
                }

                $this->assertParty($lockedSender, 'sender');
                $this->assertParty($lockedReceiver, 'receiver');
                $settings = MemberTransferSetting::current();
                $this->assertLimits($settings, $amount);
                $fee = $settings->calculateFee($amount);
                $total = bcadd($amount, $fee, 4);

                return $this->post($lockedSender, $lockedReceiver, $amount, $fee, $total, $key, (string) $settings->daily_limit, $sourceWallet);
            });
        } catch (QueryException $exception) {
            $existing = MemberTransfer::query()->where('idempotency_key', $key)->first();
            if ($existing && $existing->sender_member_id === $sender->member_id && $this->isUniqueConflict($exception)) {
                if ((string) $existing->source_wallet !== $sourceWallet
                    || bccomp((string) $existing->amount, $amount, 4) !== 0
                    || $existing->receiver_member_id !== $receiver->member_id) {
                    throw new RuntimeException('This idempotency key was already used for a different transfer. No funds were moved.');
                }

                return $existing;
            }

            throw $exception;
        }
    }

    public function reverse(MemberTransfer $transfer, User $admin, string $reason): MemberTransfer
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Enter the reason for the reversal.']);
        }

        return DB::transaction(function () use ($transfer, $admin, $reason): MemberTransfer {
            $parties = MemberTransfer::query()->whereKey($transfer->id)->first();
            if (! $parties) {
                throw new RuntimeException('Member transfer was not found.');
            }
            $sender = Member::query()->where('member_id', $parties->sender_member_id)->firstOrFail();
            $receiver = Member::query()->where('member_id', $parties->receiver_member_id)->firstOrFail();
            [$lockedSender, $lockedReceiver] = $this->lockPair($sender, $receiver);
            $locked = MemberTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== MemberTransfer::COMPLETED) {
                throw new RuntimeException('Only a completed transfer can be reversed. No funds were moved.');
            }
            $amount = bcadd((string) $locked->amount, '0', 4);
            $fee = bcadd((string) $locked->fee_amount, '0', 4);
            $total = bcadd($amount, $fee, 4);
            $sourceWallet = $this->storedWallet((string) ($locked->source_wallet ?: MemberTransfer::WALLET));
            $destinationWallet = $this->storedWallet((string) ($locked->destination_wallet ?: MemberTransfer::WALLET));
            $receiverAvailable = $destinationWallet === MemberTransfer::ROI
                ? $this->available($lockedReceiver, MemberTransfer::ROI)
                : $this->spendable->available($lockedReceiver);
            if (bccomp($receiverAvailable, $amount, 4) === -1) {
                throw ValidationException::withMessages([
                    'reason' => 'The receiver no longer has '.$amount.' USDT available in the '.$this->walletLabel($destinationWallet).'. No funds were moved.',
                ]);
            }

            if ($sourceWallet === MemberTransfer::ROI) {
                // Historical ROI-source transfers restore the ROI column only.
                $senderOpening = bcadd((string) ($lockedSender->roi_wallet_amount ?? '0'), '0', 4);
                $senderClosing = bcadd($senderOpening, $total, 4);
                $lockedSender->roi_wallet_amount = $senderClosing;
            } else {
                $credited = $this->spendable->credit($lockedSender, $total);
                $senderOpening = $credited['opening'];
                $senderClosing = $credited['closing'];
            }
            if ($destinationWallet === MemberTransfer::ROI) {
                $receiverOpening = bcadd((string) ($lockedReceiver->roi_wallet_amount ?? '0'), '0', 4);
                $receiverClosing = bcsub($receiverOpening, $amount, 4);
                if (bccomp($receiverClosing, '0', 4) === -1) {
                    throw ValidationException::withMessages([
                        'reason' => 'The reversal would take the ROI Wallet below 0.0000. No funds were moved.',
                    ]);
                }
                $lockedReceiver->roi_wallet_amount = $receiverClosing;
            } else {
                try {
                    $debited = $this->spendable->debit($lockedReceiver, $amount);
                } catch (RuntimeException) {
                    throw ValidationException::withMessages([
                        'reason' => 'The reversal would take the wallet below 0.0000. No funds were moved.',
                    ]);
                }
                $receiverOpening = $debited['opening'];
                $receiverClosing = $debited['closing'];
            }
            $lockedSender->save();
            $lockedReceiver->save();

            $credit = $this->ledger->append(
                WalletLedgerDirection::CREDIT,
                $lockedSender->member_id,
                $sourceWallet,
                $total,
                $locked->transfer_reference.'-REV-CR',
                (string) Str::uuid(),
                'Reversal of member transfer '.$locked->transfer_reference,
                null,
                $senderOpening,
                $senderClosing,
                null,
                'admin:'.$admin->id
            );
            $this->ledger->append(
                WalletLedgerDirection::DEBIT,
                $lockedReceiver->member_id,
                $destinationWallet,
                $amount,
                $locked->transfer_reference.'-REV-DR',
                (string) Str::uuid(),
                'Reversal of member transfer '.$locked->transfer_reference,
                null,
                $receiverOpening,
                $receiverClosing,
                null,
                'admin:'.$admin->id,
                $credit->id
            );

            $locked->forceFill([
                'status' => MemberTransfer::REVERSED,
                'reversed_at' => now(),
                'reversal_actor' => 'admin:'.$admin->id,
                'reversal_reason' => $reason,
            ])->save();

            return $locked->fresh();
        });
    }

    private function post(Member $sender, Member $receiver, string $amount, string $fee, string $total, string $key, string $dailyLimit, string $sourceWallet): MemberTransfer
    {
        $sourceWallet = $this->sourceWallet($sourceWallet);
        $destinationWallet = MemberTransfer::WALLET;
        $senderAvailable = $this->spendable->available($sender);
        if (bccomp($senderAvailable, $total, 4) === -1) {
            throw ValidationException::withMessages([
                'amount' => 'The available wallet balance is '.$senderAvailable.' USDT.',
            ]);
        }
        $this->assertDaily($sender, $total, $dailyLimit);

        try {
            $debited = $this->spendable->debit($sender, $total);
        } catch (RuntimeException) {
            throw ValidationException::withMessages([
                'amount' => 'The transfer would take the wallet below 0.0000.',
            ]);
        }
        $credited = $this->spendable->credit($receiver, $amount);
        $senderOpening = $debited['opening'];
        $senderClosing = $debited['closing'];
        $receiverOpening = $credited['opening'];
        $receiverClosing = $credited['closing'];
        $sender->save();
        $receiver->save();

        $reference = $this->reference();
        $businessDate = now()->timezone((string) config('deltasupport.report_timezone', 'Asia/Kolkata'))->toDateString();
        $transfer = MemberTransfer::query()->create([
            'transfer_reference' => $reference,
            'sender_member_id' => $sender->member_id,
            'receiver_member_id' => $receiver->member_id,
            'source_wallet' => MemberTransfer::UNIFIED,
            'destination_wallet' => MemberTransfer::UNIFIED,
            'amount' => $amount,
            'fee_amount' => $fee,
            'currency' => MoneyDisplay::USDT,
            'status' => MemberTransfer::COMPLETED,
            'idempotency_key' => $key,
            'business_date' => $businessDate,
            'completed_at' => now(),
        ]);

        $debit = null;
        foreach (['working' => $debited['working'], 'roi' => $debited['roi']] as $column => $part) {
            if (bccomp($part, '0', 4) !== 1) {
                continue;
            }
            $debit = $this->ledger->append(
                WalletLedgerDirection::DEBIT,
                $sender->member_id,
                $column,
                $part,
                $reference.'-DR-'.strtoupper($column),
                (string) Str::uuid(),
                'Member transfer to '.$receiver->member_id.'. Transfer amount '.$amount.' USDT; admin fee '.$fee.' USDT; total debit '.$total.' USDT.',
                null,
                $senderOpening,
                $senderClosing,
                null,
                'member:'.$sender->member_id,
                $debit?->id
            );
        }
        $this->ledger->append(
            WalletLedgerDirection::CREDIT,
            $receiver->member_id,
            'working',
            $amount,
            $reference.'-CR',
            (string) Str::uuid(),
            'Member transfer from '.$sender->member_id.' into the wallet. Receiver credit '.$amount.' USDT; admin fee '.$fee.' USDT.',
            null,
            $receiverOpening,
            $receiverClosing,
            null,
            'member:'.$sender->member_id,
            $debit?->id
        );

        return $transfer;
    }

    private function canonicalWallet(string $wallet): string
    {
        $wallet = trim($wallet);
        if ($wallet === '' || in_array($wallet, MemberTransfer::SOURCE_WALLETS, true)) {
            return MemberTransfer::UNIFIED;
        }

        throw ValidationException::withMessages([
            'source_wallet' => 'Transfers use the wallet balance.',
        ]);
    }

    private function storedWallet(string $wallet): string
    {
        $wallet = trim($wallet);
        if (in_array($wallet, [MemberTransfer::WALLET, MemberTransfer::ROI, MemberTransfer::UNIFIED], true)) {
            return $wallet;
        }

        return MemberTransfer::WALLET;
    }

    private function sourceWallet(string $wallet): string
    {
        return $this->canonicalWallet($wallet);
    }

    private function walletLabel(string $wallet): string
    {
        return match ($wallet) {
            MemberTransfer::ROI => 'ROI Wallet',
            MemberTransfer::UNIFIED => 'wallet',
            default => 'Working Wallet',
        };
    }

    private function available(Member $member, string $wallet): string
    {
        if ($wallet === MemberTransfer::ROI) {
            $available = $this->balances->available($member, MemberTransfer::ROI);

            return bccomp($available, '0', 4) === -1 ? '0.0000' : $available;
        }

        return $this->funds->available($member);
    }

    private function stored(Member $member, string $wallet): string
    {
        if ($wallet === MemberTransfer::ROI) {
            return bcadd((string) ($member->roi_wallet_amount ?? '0'), '0', 4);
        }

        return $this->funds->balance($member);
    }

    private function writeBalance(Member $member, string $wallet, string $closing): void
    {
        if (bccomp($closing, '0', 4) === -1) {
            throw ValidationException::withMessages([
                'amount' => 'The transfer would take the '.$this->walletLabel($wallet).' below 0.0000.',
            ]);
        }

        if ($wallet === MemberTransfer::ROI) {
            $member->roi_wallet_amount = $closing;

            return;
        }

        $member->working_wallet_amount = $closing;
    }

    /**
     * @return array{0: Member, 1: Member}
     */
    private function lockPair(Member $sender, Member $receiver): array
    {
        $firstId = min((int) $sender->id, (int) $receiver->id);
        $secondId = max((int) $sender->id, (int) $receiver->id);
        $first = Member::query()->whereKey($firstId)->lockForUpdate()->firstOrFail();
        $second = Member::query()->whereKey($secondId)->lockForUpdate()->firstOrFail();
        $lockedSender = $first->member_id === $sender->member_id ? $first : $second;
        $lockedReceiver = $first->member_id === $receiver->member_id ? $first : $second;

        return [$lockedSender, $lockedReceiver];
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Member transfers are disabled. No funds were moved.');
        }
    }

    private function receiver(string $memberId): Member
    {
        $memberId = trim($memberId);
        $receiver = Member::query()->where('member_id', $memberId)->first();
        if (! $receiver) {
            throw ValidationException::withMessages([
                'receiver_member_id' => 'No member matches that ID.',
            ]);
        }

        return $receiver;
    }

    private function assertParty(Member $member, string $role): void
    {
        if ($this->marker->isEmail($member->email)) {
            $message = $role === 'sender'
                ? 'This account cannot send a transfer.'
                : 'This member cannot receive a transfer.';
            throw ValidationException::withMessages([
                $role === 'sender' ? 'transfer' : 'receiver_member_id' => $message,
            ]);
        }
        if ($role === 'sender') {
            if ($member->status !== 'active') {
                throw ValidationException::withMessages([
                    'transfer' => 'Your account must be active before you can transfer funds.',
                ]);
            }

            return;
        }

        // Receivers: valid active or inactive members may receive funds.
        // Other statuses stay blocked. Receiving funds does not activate the account.
        if (! in_array($member->status, ['active', 'inactive'], true)) {
            throw ValidationException::withMessages([
                'receiver_member_id' => 'This member cannot receive a transfer.',
            ]);
        }
    }

    private function assertDistinct(Member $sender, Member $receiver): void
    {
        if ($sender->member_id === $receiver->member_id) {
            throw ValidationException::withMessages([
                'receiver_member_id' => 'You cannot transfer to your own member ID.',
            ]);
        }
    }

    private function assertLimits(MemberTransferSetting $settings, string $amount): void
    {
        $minimum = bcadd((string) $settings->minimum_amount, '0', 4);
        $maximum = bcadd((string) $settings->maximum_amount, '0', 4);
        if (bccomp($amount, $minimum, 4) === -1) {
            throw ValidationException::withMessages([
                'amount' => 'The minimum transfer is '.$minimum.' USDT.',
            ]);
        }
        if (bccomp($amount, $maximum, 4) === 1) {
            throw ValidationException::withMessages([
                'amount' => 'The maximum transfer is '.$maximum.' USDT.',
            ]);
        }
    }

    private function assertDaily(Member $sender, string $total, string $dailyLimit): void
    {
        $limit = bcadd($dailyLimit, '0', 4);
        $date = now()->timezone((string) config('deltasupport.report_timezone', 'Asia/Kolkata'))->toDateString();
        $used = '0.0000';
        foreach (MemberTransfer::query()
            ->where('sender_member_id', $sender->member_id)
            ->whereDate('business_date', $date)
            ->whereIn('status', [MemberTransfer::COMPLETED, MemberTransfer::REVERSED])
            ->get(['amount', 'fee_amount']) as $row) {
            $used = bcadd($used, bcadd((string) $row->amount, (string) $row->fee_amount, 4), 4);
        }
        if (bccomp(bcadd($used, $total, 4), $limit, 4) === 1) {
            throw ValidationException::withMessages([
                'amount' => 'The daily transfer limit is '.$limit.' USDT.',
            ]);
        }
    }

    private function amount(string $amount): string
    {
        $amount = trim($amount);
        if (! preg_match('/^\d+(\.\d{1,4})?$/', $amount)) {
            throw ValidationException::withMessages([
                'amount' => 'Enter a positive USDT amount with at most four decimal places.',
            ]);
        }
        $normalized = bcadd($amount, '0', 4);
        if (bccomp($normalized, '0', 4) !== 1) {
            throw ValidationException::withMessages([
                'amount' => 'Enter a positive USDT amount with at most four decimal places.',
            ]);
        }

        return $normalized;
    }

    private function reference(): string
    {
        do {
            $reference = 'MT-'.now()->timezone((string) config('deltasupport.report_timezone', 'Asia/Kolkata'))->format('Ymd').'-'.strtoupper(Str::random(6));
        } while (MemberTransfer::query()->where('transfer_reference', $reference)->exists());

        return $reference;
    }

    private function isUniqueConflict(QueryException $exception): bool
    {
        $state = (string) $exception->getCode();

        return $state === '23000' || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
