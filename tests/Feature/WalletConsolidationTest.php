<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\MemberTransferSetting;
use App\Models\User;
use App\Models\WalletConsolidation;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalRequest;
use App\Services\MemberTransferWorkflow;
use App\Services\SpendableWallet;
use App\Services\WalletBalanceReconciliation;
use App\Services\WalletConsolidationService;
use App\Support\WalletLedgerDirection;
use App\Support\WithdrawalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class WalletConsolidationTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '482913';

    public function test_preview_is_read_only_and_execution_stays_gated(): void
    {
        $member = $this->member('STU100', '100.0000', '50.0000', '7.0000');

        $preview = app(WalletConsolidationService::class)->preview();

        $this->assertFalse($preview['mutates']);
        $this->assertSame('150.0000', $preview['unified_total']);
        $this->assertSame('7.0000', $preview['activation_total']);
        $this->assertSame('100.0000', (string) $member->fresh()->working_wallet_amount);
        $this->assertSame('50.0000', (string) $member->fresh()->roi_wallet_amount);
        $this->artisan('financial:consolidate-spendable-wallets', ['--confirm' => 'consolidate-spendable-wallets'])
            ->assertSuccessful();
        $this->assertSame(0, WalletConsolidation::query()->count());
        $this->assertFalse((bool) config('deltasupport.wallet_unification.consolidation_authorized'));
    }

    public function test_consolidation_preserves_the_sum_and_a_second_run_does_not_credit_again(): void
    {
        config(['deltasupport.wallet_unification.consolidation_authorized' => true]);
        $member = $this->member('STU100', '100.2500', '50.1250', '3.0000');
        $service = app(WalletConsolidationService::class);

        $first = $service->consolidateMember($member->id, 'test');
        $second = $service->consolidateMember($member->id, 'test');

        $member->refresh();
        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame('150.3750', (string) $member->working_wallet_amount);
        $this->assertSame('0.0000', (string) $member->roi_wallet_amount);
        $this->assertSame('3.0000', (string) $member->activation_wallet_amount);
        $this->assertSame(1, WalletConsolidation::query()->count());
        $this->assertSame(1, WalletLedgerEntry::query()->where('direction', WalletLedgerDirection::DEBIT)->where('wallet', 'roi')->count());
        $report = app(WalletBalanceReconciliation::class)->inspect($member);
        $this->assertSame('50.1250', $report['roi']['variance']);
    }

    public function test_a_negative_balance_is_refused_without_a_partial_move(): void
    {
        config(['deltasupport.wallet_unification.consolidation_authorized' => true]);
        $member = $this->member('STU100', '-1.0000', '4.0000', '2.0000');

        try {
            app(WalletConsolidationService::class)->consolidateMember($member->id, 'test');
            $this->fail('A negative balance must stop consolidation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('negative', $exception->getMessage());
        }

        $member->refresh();
        $this->assertSame('-1.0000', (string) $member->working_wallet_amount);
        $this->assertSame('4.0000', (string) $member->roi_wallet_amount);
        $this->assertSame('2.0000', (string) $member->activation_wallet_amount);
        $this->assertSame(0, WalletConsolidation::query()->count());
    }

    public function test_consolidation_keeps_reservations_and_later_credits_stay_on_working(): void
    {
        config(['deltasupport.wallet_unification.consolidation_authorized' => true]);
        $member = $this->member('STU200', '100.0000', '50.0000', '8.0000');
        WithdrawalRequest::query()->create([
            'reference' => 'WD-STU200',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'source_wallet' => 'roi',
            'amount' => '20.0000',
            'charge_amount' => '0.0000',
            'net_amount' => '20.0000',
            'denomination' => 'USDT',
            'status' => WithdrawalStatus::PENDING_REVIEW,
            'receiving_address' => 'TTEST',
        ]);

        $spendable = app(SpendableWallet::class);
        $this->assertSame('130.0000', $spendable->available($member));

        app(WalletConsolidationService::class)->consolidateMember($member->id, 'test');
        $member->refresh();

        $this->assertSame('150.0000', (string) $member->working_wallet_amount);
        $this->assertSame('0.0000', (string) $member->roi_wallet_amount);
        $this->assertSame('8.0000', (string) $member->activation_wallet_amount);
        $this->assertSame('20.0000', $spendable->reserved($member));
        $this->assertSame('130.0000', $spendable->available($member));

        $credit = $spendable->credit($member, '5.0000');
        $member->save();
        $this->assertSame('150.0000', $credit['opening']);
        $this->assertSame('155.0000', (string) $member->fresh()->working_wallet_amount);
        $this->assertSame('0.0000', (string) $member->fresh()->roi_wallet_amount);
    }

    public function test_post_consolidation_transfer_reversal_and_spendable_debit_use_working_only(): void
    {
        config(['deltasupport.wallet_unification.consolidation_authorized' => true]);
        $sender = $this->member('STU300', '80.0000', '40.0000', '0.0000');
        $receiver = $this->member('STU301', '10.0000', '0.0000', '0.0000');
        app(WalletConsolidationService::class)->consolidateMember($sender->id, 'test');
        $sender->refresh();

        MemberTransferSetting::current()->forceFill([
            'member_transfers_enabled' => true,
            'minimum_amount' => '1.0000',
            'maximum_amount' => '1000.0000',
            'daily_limit' => '5000.0000',
            'fee_type' => 'percent',
            'fee_value' => '1.0000',
            'fee_amount' => '0.0000',
        ])->save();

        $transfer = app(MemberTransferWorkflow::class)->execute($sender, [
            'receiver_member_id' => $receiver->member_id,
            'amount' => '50.0000',
            'idempotency_key' => (string) Str::uuid(),
            'security_pin' => self::PIN,
            'source_wallet' => 'wallet',
        ]);

        $sender->refresh();
        $receiver->refresh();
        $this->assertSame('69.5000', (string) $sender->working_wallet_amount);
        $this->assertSame('0.0000', (string) $sender->roi_wallet_amount);
        $this->assertSame('60.0000', (string) $receiver->working_wallet_amount);

        $admin = User::factory()->create(['is_admin' => true]);
        app(MemberTransferWorkflow::class)->reverse($transfer, $admin, 'Post-consolidation check.');

        $sender->refresh();
        $receiver->refresh();
        $this->assertSame('120.0000', (string) $sender->working_wallet_amount);
        $this->assertSame('0.0000', (string) $sender->roi_wallet_amount);
        $this->assertSame('10.0000', (string) $receiver->working_wallet_amount);
        $this->assertSame('0.0000', (string) $receiver->roi_wallet_amount);
    }

    private function member(string $memberId, string $working, string $roi, string $activation): Member
    {
        $member = Member::query()->create([
            'member_id' => $memberId,
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Member '.$memberId,
            'mobile_no' => '9000000003',
            'email' => strtolower($memberId).'@example.test',
            'status' => 'active',
            'password' => bcrypt('password'),
            'working_wallet_amount' => $working,
            'roi_wallet_amount' => $roi,
            'activation_wallet_amount' => $activation,
        ]);
        $member->forceFill([
            'security_pin_hash' => Hash::make(self::PIN),
            'security_pin_set_at' => now(),
        ])->save();

        return $member;
    }
}
