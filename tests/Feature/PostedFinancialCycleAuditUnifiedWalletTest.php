<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePurchase;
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
        return app(WalletLedgerPoster::class)->append(
            WalletLedgerDirection::CREDIT,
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
