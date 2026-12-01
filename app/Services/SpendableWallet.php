<?php

namespace App\Services;

use App\Models\Member;
use App\Models\PackagePurchaseReservation;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Support\WalletLedgerDirection;
use App\Support\WithdrawalStatus;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * One spendable balance: Working column plus any ROI column not yet consolidated.
 * Activation Wallet is never included. Debits reduce the Working column first,
 * then a remaining ROI column, inside the caller's lock and transaction.
 */
class SpendableWallet
{
    public const WALLET = 'wallet';

    /** @var list<string> */
    public const LABELS = ['working', 'roi', 'wallet'];

    public function __construct(
        private readonly WorkingWalletFunds $workingFunds,
        private readonly WithdrawalBalances $balances,
    ) {
    }

    public function stored(Member $member): string
    {
        return bcadd($this->column($member, 'working'), $this->column($member, 'roi'), 4);
    }

    public function reserved(Member $member): string
    {
        $reserved = bcadd(
            $this->workingFunds->reserved($member),
            $this->balances->reserved($member, 'roi'),
            4
        );

        return bcadd($reserved, $this->walletLabeledHolds($member), 4);
    }

    public function available(Member $member): string
    {
        $available = bcsub($this->stored($member), $this->reserved($member), 4);

        return bccomp($available, '0', 4) === -1 ? '0.0000' : $available;
    }

    /**
     * @return array{opening: string, closing: string}
     */
    public function credit(Member $member, string $amount): array
    {
        $amount = bcadd($amount, '0', 4);
        if (bccomp($amount, '0', 4) !== 1) {
            throw new RuntimeException('The credit must be greater than 0.0000.');
        }
        $opening = $this->stored($member);
        $member->working_wallet_amount = bcadd($this->column($member, 'working'), $amount, 4);

        return [
            'opening' => $opening,
            'closing' => bcadd($opening, $amount, 4),
        ];
    }

    /**
     * @return array{opening: string, closing: string, working: string, roi: string}
     */
    public function debit(Member $member, string $amount): array
    {
        $amount = bcadd($amount, '0', 4);
        if (bccomp($amount, '0', 4) !== 1) {
            throw new RuntimeException('The debit must be greater than 0.0000.');
        }
        $opening = $this->stored($member);
        if (bccomp($opening, $amount, 4) === -1) {
            throw new RuntimeException('The debit would take the wallet below 0.0000.');
        }

        $working = $this->column($member, 'working');
        $roi = $this->column($member, 'roi');
        $fromWorking = '0.0000';
        if (bccomp($working, '0', 4) === 1) {
            $fromWorking = bccomp($working, $amount, 4) >= 0 ? $amount : $working;
        }
        $fromRoi = bcsub($amount, $fromWorking, 4);
        if (bccomp($roi, $fromRoi, 4) === -1) {
            throw new RuntimeException('The debit would take the wallet below 0.0000.');
        }

        $member->working_wallet_amount = bcsub($working, $fromWorking, 4);
        $member->roi_wallet_amount = bcsub($roi, $fromRoi, 4);

        return [
            'opening' => $opening,
            'closing' => bcsub($opening, $amount, 4),
            'working' => $fromWorking,
            'roi' => $fromRoi,
        ];
    }

    public function isSpendable(string $wallet): bool
    {
        return in_array($wallet, self::LABELS, true);
    }

    private function column(Member $member, string $which): string
    {
        $value = $which === 'roi' ? $member->roi_wallet_amount : $member->working_wallet_amount;

        return bcadd((string) ($value ?? '0'), '0', 4);
    }

    private function walletLabeledHolds(Member $member): string
    {
        $total = '0.0000';
        if (Schema::hasTable('withdrawal_requests')) {
            $total = bcadd($total, bcadd((string) WithdrawalRequest::query()
                ->where('member_id', $member->member_id)
                ->where('source_wallet', self::WALLET)
                ->whereIn('status', [
                    WithdrawalStatus::PENDING_REVIEW,
                    WithdrawalStatus::APPROVED,
                    WithdrawalStatus::PROCESSING,
                ])
                ->sum('amount'), '0', 4), 4);
        }
        if (Schema::hasTable('wallet_ledger_entries')) {
            $total = bcadd($total, bcadd((string) WalletLedgerEntry::query()
                ->where('member_id', $member->member_id)
                ->where('wallet', self::WALLET)
                ->where('direction', WalletLedgerDirection::HOLD)
                ->whereNull('withdrawal_request_id')
                ->sum('amount'), '0', 4), 4);
        }
        if (Schema::hasTable('package_purchase_reservations')) {
            $rows = PackagePurchaseReservation::query()
                ->where('member_id', $member->member_id)
                ->where('status', PackagePurchaseReservation::ACTIVE)
                ->get(['allocations']);
            foreach ($rows as $row) {
                $allocations = is_array($row->allocations) ? $row->allocations : [];
                if (isset($allocations[self::WALLET])) {
                    $total = bcadd($total, bcadd((string) $allocations[self::WALLET], '0', 4), 4);
                }
            }
        }

        return $total;
    }
}
