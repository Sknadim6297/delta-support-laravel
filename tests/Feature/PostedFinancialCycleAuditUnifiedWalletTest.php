<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePurchase;
use App\Models\PackagePurchaseReservation;
use App\Models\PackageRoiAccrual;
use App\Models\WalletLedgerEntry;
use App\Services\PostedFinancialCycleAudit;
use App\Services\WalletConsolidationService;
use App\Services\WalletLedgerPoster;
use App\Support\WalletLedgerDirection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostedFinancialCycleAuditUnifiedWalletTest extends TestCase
{
    use RefreshDatabase;

    public function test_roi_day_ledger_counts_historical_roi_and_unified_working_credits(): void
    {
        $historical = $this->member('ST900001');
        $unified = $this->member('ST900002');
        $purchaseA = $this->purchase($historical, 'PUR-A');
        $purchaseB = $this->purchase($unified, 'PUR-B');

        $this->roiAccrual($historical, $purchaseA, 'PROI-1-ST900001-20261202', '1.2500', 'roi');
        $this->ledger($historical->member_id, 'roi', '1.2500', 'PROI-1-ST900001-20261202', '0.0000', '1.2500');
        $historical->forceFill(['roi_wallet_amount' => '1.2500'])->save();

        $this->roiAccrual($unified, $purchaseB, 'PROI-2-ST900002-20261202', '2.5000', 'working');
        $this->ledger($unified->member_id, 'working', '2.5000', 'PROI-2-ST900002-20261202', '0.0000', '2.5000');
        $unified->forceFill(['working_wallet_amount' => '2.5000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertSame(2, $day['roi']['accrued']);
        $this->assertSame(2, $day['roi']['ledger_rows']);
        $this->assertSame('3.7500', $day['roi']['ledger_amount']);
        $this->assertSame(1, $day['roi']['ledger_by_wallet']['roi']['rows']);
        $this->assertSame('1.2500', $day['roi']['ledger_by_wallet']['roi']['amount']);
        $this->assertSame(1, $day['roi']['ledger_by_wallet']['working']['rows']);
        $this->assertSame('2.5000', $day['roi']['ledger_by_wallet']['working']['amount']);
        $this->assertTrue($day['ok']);
        $this->assertSame([], $day['wallet_variances_unexplained']);
    }

    public function test_consolidation_explains_working_versus_ledger_gap_without_failing_the_day(): void
    {
        config(['deltasupport.wallet_unification.consolidation_authorized' => true]);

        $member = $this->member('ST900010');
        $member->forceFill([
            'working_wallet_amount' => '10.0000',
            'roi_wallet_amount' => '5.0000',
        ])->save();
        $this->ledger($member->member_id, 'working', '10.0000', 'SEED-W-ST900010', '0.0000', '10.0000');
        $this->ledger($member->member_id, 'roi', '5.0000', 'SEED-R-ST900010', '0.0000', '5.0000');

        app(WalletConsolidationService::class)->consolidateMember($member->id, 'test');
        $member->refresh();
        $this->assertSame('15.0000', (string) $member->working_wallet_amount);
        $this->assertSame('0.0000', (string) $member->roi_wallet_amount);

        $purchase = $this->purchase($member, 'PUR-C');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900010-20261202', '0.2000');
        $this->ledger($member->member_id, 'working', '0.2000', 'PLVL-9-ST900010-20261202', '15.0000', '15.2000');
        $member->forceFill(['working_wallet_amount' => '15.2000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertCount(1, $day['wallet_variances_explained']);
        $this->assertSame([], $day['wallet_variances_unexplained']);
        $this->assertSame([], $day['wallet_variances']);
        $this->assertTrue($day['ok']);
        $this->assertSame('5.0000', $day['wallet_variances_explained'][0]['evidence']['consolidation']['roi_before']);
        $this->assertSame('0.0000', $day['wallet_variances_explained'][0]['working_residual']);
        $this->assertContains('wallet_consolidation', $day['wallet_variances_explained'][0]['explanation']);
    }

    public function test_unexplained_wallet_residual_is_reported_and_fails_the_day(): void
    {
        $member = $this->member('ST900020');
        $purchase = $this->purchase($member, 'PUR-D');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900020-20261202', '0.2000');
        $this->ledger($member->member_id, 'working', '0.2000', 'PLVL-9-ST900020-20261202', '0.0000', '0.2000');
        $member->forceFill(['working_wallet_amount' => '9.2000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertFalse($day['ok']);
        $this->assertCount(1, $day['wallet_variances_unexplained']);
        $this->assertSame('9.0000', $day['wallet_variances_unexplained'][0]['working_residual']);
        $this->assertContains('unexplained_residual', $day['wallet_variances_unexplained'][0]['explanation']);
        $this->assertSame([], $day['wallet_variances_explained']);
    }

    public function test_opening_balance_explains_pre_ledger_wallet_basis(): void
    {
        $member = $this->member('ST900030');
        $purchase = $this->purchase($member, 'PUR-E');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900030-20261202', '0.2000');
        $this->ledger($member->member_id, 'working', '0.2000', 'PLVL-9-ST900030-20261202', '4.0000', '4.2000');
        $member->forceFill(['working_wallet_amount' => '4.2000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertTrue($day['ok']);
        $this->assertCount(1, $day['wallet_variances_explained']);
        $this->assertSame('4.0000', $day['wallet_variances_explained'][0]['evidence']['opening_balance_working']);
        $this->assertContains('ledger_opening_balance', $day['wallet_variances_explained'][0]['explanation']);
    }

    public function test_premium_recovery_credits_match_exact_ledger_entries(): void
    {
        $member = $this->member('ST900040');
        $purchase = $this->purchase($member, 'PUR-PREM', 'DST-TOUR-003', 'Premium');
        $total = '0.0000';
        for ($i = 1; $i <= 42; $i++) {
            $amount = '0.1943';
            if ($i === 42) {
                // 41 * 0.1943 = 7.9663; final line brings total to 8.1600
                $amount = '0.1937';
            }
            $date = \Carbon\CarbonImmutable::parse('2026-10-01')->addDays($i - 1)->toDateString();
            $ymd = str_replace('-', '', $date);
            $reference = 'PLVL-PREM-'.$purchase->id.'-'.$member->member_id.'-'.$ymd;
            PackageLevelAccrual::query()->create([
                'reference' => $reference,
                'idempotency_key' => $purchase->id.'|'.$member->member_id.'|'.$date.'|'.$i,
                'package_purchase_id' => $purchase->id,
                'member_id' => $member->member_id,
                'member_name' => $member->member_name,
                'from_member_id' => 'ST900041',
                'from_member_name' => 'Buyer',
                'level' => 1,
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'Premium',
                'business_date' => $date,
                'pool_amount' => '200.0000',
                'rate_percentage' => '0.1000',
                'amount' => $amount,
                'status' => 'accrued',
            ]);
            $opening = $total;
            $total = bcadd($total, $amount, 4);
            $this->ledger($member->member_id, 'working', $amount, $reference, $opening, $total);
        }
        $member->forceFill(['working_wallet_amount' => $total])->save();
        $this->assertSame('8.1600', $total);

        // Touch the audit day with an ordinary level accrual so date inspect stays valid.
        $dayPurchase = $this->purchase($member, 'PUR-DAY');
        $this->levelAccrual($member, $dayPurchase, 'PLVL-9-ST900040-20261202', '0.0100');
        $this->ledger($member->member_id, 'working', '0.0100', 'PLVL-9-ST900040-20261202', $total, bcadd($total, '0.0100', 4));
        $member->forceFill(['working_wallet_amount' => bcadd($total, '0.0100', 4)])->save();

        $report = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02']);
        $premium = $report['premium_recovery'];

        $this->assertSame(42, $premium['accrual_rows']);
        $this->assertSame(42, $premium['accrued_rows']);
        $this->assertSame('8.1600', $premium['accrual_amount']);
        $this->assertSame(42, $premium['ledger_rows']);
        $this->assertSame('8.1600', $premium['ledger_amount']);
        $this->assertSame([], $premium['missing_ledger']);
        $this->assertSame([], $premium['amount_mismatches']);
        $this->assertTrue($premium['ok']);
        $this->assertTrue($report['dates'][0]['ok']);
    }

    public function test_premium_recovery_mismatch_is_not_suppressed(): void
    {
        $member = $this->member('ST900050');
        $purchase = $this->purchase($member, 'PUR-MIS', 'DST-TOUR-003', 'Premium');
        $reference = 'PLVL-PREM-'.$purchase->id.'-ST900050-20261120';
        PackageLevelAccrual::query()->create([
            'reference' => $reference,
            'idempotency_key' => $purchase->id.'|ST900050|2026-11-20',
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'member_name' => $member->member_name,
            'from_member_id' => 'ST900051',
            'from_member_name' => 'Buyer',
            'level' => 1,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'Premium',
            'business_date' => '2026-11-20',
            'pool_amount' => '200.0000',
            'rate_percentage' => '0.1000',
            'amount' => '0.2000',
            'status' => 'accrued',
        ]);
        $this->ledger($member->member_id, 'working', '0.1500', $reference, '0.0000', '0.1500');

        $premium = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['premium_recovery'];

        $this->assertFalse($premium['ok']);
        $this->assertNotEmpty($premium['amount_mismatches']);
        $this->assertSame('0.2000', $premium['amount_mismatches'][0]['accrual_amount']);
        $this->assertSame('0.1500', $premium['amount_mismatches'][0]['ledger_amount']);
    }

    public function test_non_moving_withdrawal_hold_does_not_create_false_residual(): void
    {
        $member = $this->member('ST900060');
        $purchase = $this->purchase($member, 'PUR-HOLD');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900060-20261202', '2.8938');
        $this->ledger($member->member_id, 'working', '2.8938', 'PLVL-9-ST900060-20261202', '17.0000', '19.8938');
        $this->appendLedger(
            WalletLedgerDirection::HOLD,
            $member->member_id,
            'working',
            '17.0000',
            'HOLD-WD-ST900060',
            '17.9246',
            '17.9246'
        );
        $member->forceFill(['working_wallet_amount' => '19.8938'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertTrue($day['ok']);
        $this->assertSame([], $day['wallet_variances_unexplained']);
        $this->assertCount(1, $day['wallet_variances_explained']);
        $this->assertSame('0.0000', $day['wallet_variances_explained'][0]['working_residual']);
        $this->assertSame('19.8938', $day['wallet_variances_explained'][0]['working_expected']);
        $this->assertSame([], $day['wallet_variances_explained'][0]['evidence']['ledger_direction_anomalies']);
    }

    public function test_non_moving_withdrawal_release_does_not_affect_expected_balance(): void
    {
        $member = $this->member('ST900061');
        $purchase = $this->purchase($member, 'PUR-REL');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900061-20261202', '1.0000');
        $this->ledger($member->member_id, 'working', '1.0000', 'PLVL-9-ST900061-20261202', '5.0000', '6.0000');
        $this->appendLedger(
            WalletLedgerDirection::RELEASE,
            $member->member_id,
            'working',
            '2.5000',
            'RELEASE-WD-ST900061',
            '6.0000',
            '6.0000'
        );
        $member->forceFill(['working_wallet_amount' => '6.0000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertTrue($day['ok']);
        $this->assertSame('0.0000', $day['wallet_variances_explained'][0]['working_residual']);
        $this->assertSame('6.0000', $day['wallet_variances_explained'][0]['working_expected']);
    }

    public function test_hold_then_release_pair_leaves_stored_balance_reconciled(): void
    {
        $member = $this->member('ST900062');
        $purchase = $this->purchase($member, 'PUR-HR');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900062-20261202', '0.5000');
        $this->ledger($member->member_id, 'working', '0.5000', 'PLVL-9-ST900062-20261202', '10.0000', '10.5000');
        $this->appendLedger(WalletLedgerDirection::HOLD, $member->member_id, 'working', '4.0000', 'HOLD-WD-ST900062', '10.5000', '10.5000');
        $this->appendLedger(WalletLedgerDirection::RELEASE, $member->member_id, 'working', '4.0000', 'RELEASE-WD-ST900062', '10.5000', '10.5000');
        $member->forceFill(['working_wallet_amount' => '10.5000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertTrue($day['ok']);
        $this->assertSame('0.0000', $day['wallet_variances_explained'][0]['working_residual']);
        $this->assertSame('10.5000', $day['wallet_variances_explained'][0]['working_expected']);
    }

    public function test_actual_withdrawal_debit_reduces_expected_balance(): void
    {
        $member = $this->member('ST900063');
        $purchase = $this->purchase($member, 'PUR-SET');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900063-20261202', '0.1000');
        $this->ledger($member->member_id, 'working', '0.1000', 'PLVL-9-ST900063-20261202', '20.0000', '20.1000');
        $this->appendLedger(WalletLedgerDirection::HOLD, $member->member_id, 'working', '7.0000', 'HOLD-WD-ST900063', '20.1000', '20.1000');
        $this->appendLedger(WalletLedgerDirection::DEBIT, $member->member_id, 'working', '7.0000', 'SETTLE-WD-ST900063', '20.1000', '13.1000');
        $member->forceFill(['working_wallet_amount' => '13.1000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertTrue($day['ok']);
        $this->assertSame('13.1000', $day['wallet_variances_explained'][0]['working_expected']);
        $this->assertSame('0.0000', $day['wallet_variances_explained'][0]['working_residual']);
    }

    public function test_wallet_funded_package_reservation_without_hold_ledger_stays_reconciled(): void
    {
        $member = $this->member('ST900064');
        $purchase = $this->purchase($member, 'PUR-PKGRES');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900064-20261202', '1.0000');
        $this->ledger($member->member_id, 'working', '1.0000', 'PLVL-9-ST900064-20261202', '40.0000', '41.0000');
        PackagePurchaseReservation::query()->create([
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'wallet' => 'working',
            'reserved_amount' => '10.0000',
            'allocations' => ['working' => '10.0000'],
            'status' => PackagePurchaseReservation::ACTIVE,
            'reservation_reference' => 'PRES-ST900064',
            'idempotency_key' => (string) Str::uuid(),
            'reserved_at' => now(),
        ]);
        $member->forceFill(['working_wallet_amount' => '41.0000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertTrue($day['ok']);
        $this->assertSame('41.0000', $day['wallet_variances_explained'][0]['working_expected']);
        $this->assertSame('0.0000', $day['wallet_variances_explained'][0]['working_residual']);
    }

    public function test_consolidated_member_hold_matches_st100009_style_correction(): void
    {
        config(['deltasupport.wallet_unification.consolidation_authorized' => true]);

        $member = $this->member('ST900065');
        $member->forceFill([
            'working_wallet_amount' => '0.9600',
            'roi_wallet_amount' => '5.0000',
        ])->save();
        $this->ledger($member->member_id, 'working', '0.9600', 'SEED-W-ST900065', '0.0000', '0.9600');
        $this->ledger($member->member_id, 'roi', '5.0000', 'SEED-R-ST900065', '0.0000', '5.0000');
        app(WalletConsolidationService::class)->consolidateMember($member->id, 'test');
        $member->refresh();
        $this->assertSame('5.9600', (string) $member->working_wallet_amount);

        $this->appendLedger(WalletLedgerDirection::CREDIT, $member->member_id, 'working', '10.0000', 'XFER-IN-ST900065', '5.9600', '15.9600');
        $this->appendLedger(WalletLedgerDirection::DEBIT, $member->member_id, 'working', '3.0662', 'PKG-DEBIT-ST900065', '15.9600', '12.8938');
        $this->appendLedger(WalletLedgerDirection::CREDIT, $member->member_id, 'working', '7.0000', 'PLVL-EXTRA-ST900065', '12.8938', '19.8938');
        $this->appendLedger(WalletLedgerDirection::HOLD, $member->member_id, 'working', '17.0000', 'HOLD-WD-ST900065', '17.9246', '17.9246');
        $member->forceFill(['working_wallet_amount' => '19.8938'])->save();

        $purchase = $this->purchase($member, 'PUR-ST100009');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900065-20261202', '0.0100');
        $this->ledger($member->member_id, 'working', '0.0100', 'PLVL-9-ST900065-20261202', '19.8938', '19.9038');
        $member->forceFill(['working_wallet_amount' => '19.9038'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];
        $row = $day['wallet_variances_explained'][0] ?? $day['wallet_variances_unexplained'][0] ?? null;

        $this->assertNotNull($row);
        $this->assertTrue($day['ok']);
        $this->assertSame([], $day['wallet_variances_unexplained']);
        $this->assertSame('19.9038', $row['working_expected']);
        $this->assertSame('0.0000', $row['working_residual']);
        $this->assertContains('wallet_consolidation', $row['explanation']);
        $this->assertSame([], $row['evidence']['ledger_direction_anomalies']);
    }

    public function test_hold_that_changes_balances_is_flagged_not_hidden(): void
    {
        $member = $this->member('ST900066');
        $purchase = $this->purchase($member, 'PUR-BADHOLD');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900066-20261202', '1.0000');
        $this->ledger($member->member_id, 'working', '1.0000', 'PLVL-9-ST900066-20261202', '5.0000', '6.0000');
        $this->appendLedger(WalletLedgerDirection::HOLD, $member->member_id, 'working', '2.0000', 'HOLD-BAD-ST900066', '6.0000', '4.0000');
        $member->forceFill(['working_wallet_amount' => '4.0000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertFalse($day['ok']);
        $this->assertCount(1, $day['wallet_variances_unexplained']);
        $this->assertContains('ledger_direction_anomaly', $day['wallet_variances_unexplained'][0]['explanation']);
        $this->assertSame(
            'hold_release_changed_balance',
            $day['wallet_variances_unexplained'][0]['evidence']['ledger_direction_anomalies'][0]['problem']
        );
        $this->assertSame('4.0000', $day['wallet_variances_unexplained'][0]['working_expected']);
        $this->assertSame('0.0000', $day['wallet_variances_unexplained'][0]['working_residual']);
    }

    public function test_genuine_unexplained_mismatch_still_fails_after_hold_fix(): void
    {
        $member = $this->member('ST900067');
        $purchase = $this->purchase($member, 'PUR-GENUINE');
        $this->levelAccrual($member, $purchase, 'PLVL-9-ST900067-20261202', '0.2000');
        $this->ledger($member->member_id, 'working', '0.2000', 'PLVL-9-ST900067-20261202', '0.0000', '0.2000');
        $this->appendLedger(WalletLedgerDirection::HOLD, $member->member_id, 'working', '1.0000', 'HOLD-OK-ST900067', '0.2000', '0.2000');
        $member->forceFill(['working_wallet_amount' => '9.2000'])->save();

        $day = app(PostedFinancialCycleAudit::class)->inspect(['2026-12-02'])['dates'][0];

        $this->assertFalse($day['ok']);
        $this->assertCount(1, $day['wallet_variances_unexplained']);
        $this->assertSame('9.0000', $day['wallet_variances_unexplained'][0]['working_residual']);
        $this->assertContains('unexplained_residual', $day['wallet_variances_unexplained'][0]['explanation']);
        $this->assertSame([], $day['wallet_variances_unexplained'][0]['evidence']['ledger_direction_anomalies']);
    }

    private function member(string $memberId): Member
    {
        return Member::query()->create([
            'member_id' => $memberId,
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Sponsor',
            'member_name' => 'Member '.$memberId,
            'mobile_no' => substr(preg_replace('/\D/', '', $memberId).'0000000000', 0, 10),
            'email' => strtolower($memberId).'@example.test',
            'status' => 'active',
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
    }

    private function purchase(
        Member $member,
        string $reference,
        string $code = 'DST-ROI-002',
        string $name = 'Gold',
    ): PackagePurchase {
        $package = Package::query()->firstOrCreate(['code' => $code], [
            'package_type' => $code === 'DST-TOUR-003' ? Package::TYPE_TOUR_ROI : Package::TYPE_ROI,
            'name' => $name,
            'price_usd' => $code === 'DST-TOUR-003' ? '200.0000' : '100.0000',
            'denomination' => 'USDT',
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        return PackagePurchase::query()->create([
            'reference' => $reference,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => $package->price_usd,
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => $reference,
            'status' => 'approved',
            'submitted_at' => '2026-10-01 02:00:00',
            'reviewed_at' => '2026-10-01 02:00:00',
        ]);
    }

    private function roiAccrual(
        Member $member,
        PackagePurchase $purchase,
        string $reference,
        string $amount,
        string $creditedWallet,
    ): void {
        PackageRoiAccrual::query()->create([
            'reference' => $reference,
            'idempotency_key' => $reference,
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'member_name' => $member->member_name,
            'package_code' => $purchase->package_code,
            'package_name' => $purchase->package_name,
            'business_date' => '2026-12-02',
            'amount' => $amount,
            'status' => 'accrued',
        ]);
        if (DB::getSchemaBuilder()->hasColumn('package_roi_accruals', 'credited_wallet')) {
            DB::table('package_roi_accruals')->where('reference', $reference)->update([
                'credited_wallet' => $creditedWallet,
            ]);
        }
    }

    private function levelAccrual(
        Member $member,
        PackagePurchase $purchase,
        string $reference,
        string $amount,
    ): void {
        PackageLevelAccrual::query()->create([
            'reference' => $reference,
            'idempotency_key' => $reference.'|'.$member->member_id,
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'member_name' => $member->member_name,
            'from_member_id' => 'ST999999',
            'from_member_name' => 'From',
            'level' => 1,
            'package_code' => $purchase->package_code,
            'package_name' => $purchase->package_name,
            'business_date' => '2026-12-02',
            'pool_amount' => '100.0000',
            'rate_percentage' => '0.2000',
            'amount' => $amount,
            'status' => 'accrued',
        ]);
    }

    private function ledger(
        string $memberId,
        string $wallet,
        string $amount,
        string $reference,
        string $opening,
        string $closing,
    ): WalletLedgerEntry {
        return $this->appendLedger(
            WalletLedgerDirection::CREDIT,
            $memberId,
            $wallet,
            $amount,
            $reference,
            $opening,
            $closing
        );
    }

    private function appendLedger(
        string $direction,
        string $memberId,
        string $wallet,
        string $amount,
        string $reference,
        string $opening,
        string $closing,
    ): WalletLedgerEntry {
        return app(WalletLedgerPoster::class)->append(
            $direction,
            $memberId,
            $wallet,
            $amount,
            $reference,
            $reference.'|'.(string) Str::uuid(),
            'test ledger row',
            null,
            $opening,
            $closing
        );
    }
}
