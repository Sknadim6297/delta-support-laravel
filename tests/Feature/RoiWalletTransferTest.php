<?php

namespace Tests\Feature;

use App\Http\Controllers\Member\MemberTransferController;
use App\Models\FinancialControl;
use App\Models\Member;
use App\Models\MemberTransfer;
use App\Models\MemberTransferSetting;
use App\Models\PackageRoiAccrual;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\MemberTransferWorkflow;
use App\Services\WalletBalanceReconciliation;
use App\Support\WalletLedgerDirection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class RoiWalletTransferTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '482913';

    public function test_unified_wallet_transfer_debits_the_combined_balance_with_one_percent_fee(): void
    {
        $sender = $this->member('STROI100', '100.0000', '50.0000');
        $receiver = $this->member('STROI200', '0.0000', '0.0000');
        $this->fundRoi($sender, '50.0000');
        $this->enableTransfers('1.0000');

        $this->withSession(['member_context_id' => $sender->member_id])
            ->get(route('member.transfers.create'))
            ->assertOk()
            ->assertSeeText('Available wallet balance')
            ->assertSeeText('USDT 150.0000')
            ->assertDontSee('name="source_wallet" value="roi"', false)
            ->assertDontSee('<select name="source_wallet"', false);

        $this->review($sender, $receiver->member_id, '100', 'wallet')
            ->assertRedirect(route('member.transfers.confirm'));
        $this->withSession(['member_context_id' => $sender->member_id])
            ->get(route('member.transfers.confirm'))
            ->assertOk()
            ->assertSeeText('USDT 100.0000')
            ->assertSeeText('USDT 1.0000')
            ->assertSeeText('USDT 101.0000');

        $this->confirm($sender)->assertRedirect();
        $transfer = MemberTransfer::query()->firstOrFail();
        $this->assertSame('wallet', $transfer->source_wallet);
        $this->assertSame('wallet', $transfer->destination_wallet);
        $this->assertSame('100.0000', (string) $transfer->amount);
        $this->assertSame('1.0000', (string) $transfer->fee_amount);
        $sender->refresh();
        $this->assertSame('49.0000', bcadd((string) $sender->working_wallet_amount, (string) $sender->roi_wallet_amount, 4));
        $this->assertSame('100.0000', (string) $receiver->fresh()->working_wallet_amount);
        $this->assertSame('0.0000', (string) $receiver->fresh()->roi_wallet_amount);
        $this->assertSame('0.0000', (string) $sender->activation_wallet_amount);

        $debits = WalletLedgerEntry::query()->where('direction', WalletLedgerDirection::DEBIT)->get();
        $credit = WalletLedgerEntry::query()->where('direction', WalletLedgerDirection::CREDIT)->firstOrFail();
        $this->assertSame('101.0000', $debits->reduce(fn ($sum, $row) => bcadd($sum, (string) $row->amount, 4), '0.0000'));
        $this->assertSame('working', $credit->wallet);
        $this->assertSame('100.0000', (string) $credit->amount);

        $report = app(WalletBalanceReconciliation::class);
        $this->assertSame('0.0000', $report->inspect($sender->fresh())['roi']['variance']);
        $this->assertSame('0.0000', $report->inspect($receiver->fresh())['working']['variance']);

        $this->withSession(['member_context_id' => $sender->member_id])
            ->get(route('member.transfers.history'))
            ->assertOk()
            ->assertSeeText('Wallet');

        $this->assertTrue((bool) MemberTransferSetting::current()->member_transfers_enabled);
        $this->assertFinancialSwitchesStayOff();
    }

    public function test_roi_transfer_rejects_insufficient_balance_self_transfer_unknown_wallet_and_duplicates(): void
    {
        $sender = $this->member('STROI100', '5.0000', '5.0000');
        $receiver = $this->member('STROI200', '0.0000', '0.0000');
        $this->enableTransfers('1.0000');

        $this->review($sender, $receiver->member_id, '10', 'wallet')->assertSessionHasErrors('amount');
        $this->review($sender, $sender->member_id, '1', 'wallet')->assertSessionHasErrors('receiver_member_id');
        $this->review($sender, $receiver->member_id, '1', 'activation')->assertSessionHasErrors('source_wallet');
        $this->assertSame('5.0000', (string) $sender->fresh()->roi_wallet_amount);
        $this->assertSame('5.0000', (string) $sender->fresh()->working_wallet_amount);
        $this->assertSame(0, MemberTransfer::query()->count());

        $this->enableTransfers('0.0000');
        MemberTransferSetting::current()->forceFill(['fee_type' => 'flat', 'fee_value' => '0.0000', 'fee_amount' => '0.0000'])->save();
        $workflow = app(MemberTransferWorkflow::class);
        $key = (string) Str::uuid();
        $first = $workflow->execute($sender, $this->payload($receiver->member_id, '4', $key, 'wallet'));
        $second = $workflow->execute($sender->fresh(), $this->payload($receiver->member_id, '4', $key, 'working'));
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, MemberTransfer::query()->count());
        $this->assertSame('6.0000', bcadd((string) $sender->fresh()->working_wallet_amount, (string) $sender->fresh()->roi_wallet_amount, 4));

        try {
            $workflow->execute($sender->fresh(), $this->payload($receiver->member_id, '9', $key, 'wallet'));
            $this->fail('The same key cannot move a different amount.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('different transfer', $exception->getMessage());
        }

        try {
            $workflow->execute($sender->fresh(), $this->payload($receiver->member_id, '7', (string) Str::uuid(), 'wallet'));
            $this->fail('The second spend should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertSame('6.0000', bcadd((string) $sender->fresh()->working_wallet_amount, (string) $sender->fresh()->roi_wallet_amount, 4));
        $this->assertSame('0.0000', (string) $sender->fresh()->activation_wallet_amount);
    }

    public function test_disabled_transfers_stay_disabled_and_roi_reversal_restores_the_source_wallet(): void
    {
        $sender = $this->member('STROI100', '0.0000', '40.0000');
        $receiver = $this->member('STROI200', '0.0000', '0.0000');
        $this->fundRoi($sender, '40.0000');

        $this->review($sender, $receiver->member_id, '5', 'roi')->assertSessionHasErrors('transfer');
        $this->assertFalse((bool) MemberTransferSetting::current()->member_transfers_enabled);
        $this->assertSame(0, MemberTransfer::query()->count());

        $this->enableTransfers('0.0000');
        MemberTransferSetting::current()->forceFill(['fee_type' => 'flat', 'fee_value' => '0.0000', 'fee_amount' => '0.0000'])->save();
        $this->review($sender, $receiver->member_id, '10', 'roi')->assertRedirect(route('member.transfers.confirm'));
        $this->confirm($sender)->assertRedirect();
        $transfer = MemberTransfer::query()->firstOrFail();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->post(route('admin.member-transfers.reverse', $transfer), [
            'reason' => 'Wrong wallet test.',
        ])->assertRedirect();

        $this->assertSame(MemberTransfer::REVERSED, $transfer->fresh()->status);
        $this->assertSame('40.0000', bcadd((string) $sender->fresh()->working_wallet_amount, (string) $sender->fresh()->roi_wallet_amount, 4));
        $this->assertSame('0.0000', (string) $receiver->fresh()->working_wallet_amount);
        $report = app(WalletBalanceReconciliation::class);
        $this->assertSame('0.0000', $report->inspect($sender->fresh())['roi']['variance']);
        $this->assertSame('0.0000', $report->inspect($receiver->fresh())['working']['variance']);
        $this->assertFinancialSwitchesStayOff();
    }

    private function review(Member $sender, string $receiverId, string $amount, string $source)
    {
        return $this->withSession(['member_context_id' => $sender->member_id])
            ->post(route('member.transfers.review'), [
                'receiver_member_id' => $receiverId,
                'amount' => $amount,
                'source_wallet' => $source,
            ]);
    }

    private function confirm(Member $sender)
    {
        $preview = session(MemberTransferController::PREVIEW, []);

        return $this->withSession(['member_context_id' => $sender->member_id])
            ->post(route('member.transfers.store'), [
                'receiver_member_id' => $preview['receiver_member_id'] ?? '',
                'source_wallet' => $preview['source_wallet'] ?? 'roi',
                'amount' => $preview['amount'] ?? '',
                'idempotency_key' => $preview['idempotency_key'] ?? (string) Str::uuid(),
                'security_pin' => self::PIN,
            ]);
    }

    /**
     * @return array{receiver_member_id: string, amount: string, idempotency_key: string, security_pin: string, source_wallet: string}
     */
    private function payload(string $receiverId, string $amount, string $key, string $source): array
    {
        return [
            'receiver_member_id' => $receiverId,
            'amount' => $amount,
            'idempotency_key' => $key,
            'security_pin' => self::PIN,
            'source_wallet' => $source,
        ];
    }

    private function enableTransfers(string $percent): void
    {
        MemberTransferSetting::current()->forceFill([
            'member_transfers_enabled' => true,
            'minimum_amount' => '1.0000',
            'maximum_amount' => '1000.0000',
            'daily_limit' => '5000.0000',
            'fee_type' => 'percent',
            'fee_value' => $percent,
            'fee_amount' => '0.0000',
        ])->save();
    }

    private function member(string $memberId, string $working, string $roi): Member
    {
        $member = Member::query()->create([
            'member_id' => $memberId,
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Member '.$memberId,
            'mobile_no' => '9000000002',
            'email' => strtolower($memberId).'@example.test',
            'status' => 'active',
            'password' => bcrypt('password'),
            'working_wallet_amount' => $working,
            'roi_wallet_amount' => $roi,
            'activation_wallet_amount' => '0.0000',
        ]);
        $member->forceFill([
            'security_pin_hash' => Hash::make(self::PIN),
            'security_pin_set_at' => now(),
        ])->save();

        return $member;
    }

    private function fundRoi(Member $member, string $amount): void
    {
        $package = \App\Models\Package::query()->firstOrCreate(
            ['code' => 'DST-ROI-002'],
            [
                'name' => 'Gold',
                'price_usd' => '100.0000',
                'denomination' => 'USDT',
                'package_type' => 'tour_roi',
                'is_active' => true,
            ]
        );
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-'.$member->member_id,
            'package_id' => $package->id,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'Gold',
            'package_type' => 'tour_roi',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-'.$member->member_id,
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
        PackageRoiAccrual::query()->create([
            'reference' => 'ROI-'.$member->member_id,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'member_name' => $member->member_name,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'Gold',
            'business_date' => '2026-11-01',
            'amount' => $amount,
            'status' => 'accrued',
        ]);
    }

    private function assertFinancialSwitchesStayOff(): void
    {
        $controls = FinancialControl::current();
        foreach ([
            'roi_calculation_enabled',
            'roi_wallet_crediting_enabled',
            'level_calculation_enabled',
            'level_wallet_crediting_enabled',
            'withdrawal_requests_enabled',
            'external_payouts_enabled',
            'daily_financial_cycle_enabled',
        ] as $flag) {
            $this->assertFalse((bool) $controls->{$flag}, $flag);
        }
    }
}
