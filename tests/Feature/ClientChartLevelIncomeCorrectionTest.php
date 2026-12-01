<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\ClientChartLevelIncomeCorrection;
use App\Services\ClientChartPlanActivation;
use App\Services\CommissionPlan;
use App\Services\PackageIncomeAccrual;
use App\Services\PackageIncomePolicy;
use App\Services\PackageIncomeTermRecorder;
use App\Support\PackageExactReturn;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientChartLevelIncomeCorrectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_chart_payload_and_activation_preserve_approved_gold_premium_pools(): void
    {
        config(['deltasupport.client_chart_plan.activation_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->seedChartPackages();

        app(ClientChartPlanActivation::class)->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);

        $gold = Package::query()->where('code', 'DST-ROI-002')->firstOrFail();
        $premium = Package::query()->where('code', 'DST-TOUR-003')->firstOrFail();
        $this->assertSame('0.2400', bcadd((string) $gold->activePlanVersion->commission_pool, '0', 4));
        $this->assertSame(400, (int) $gold->activePlanVersion->commission_days);
        $this->assertTrue((bool) $gold->activePlanVersion->level_commission_eligible);
        $this->assertSame('2.4000', bcadd((string) $premium->activePlanVersion->commission_pool, '0', 4));
        $this->assertSame(400, (int) $premium->activePlanVersion->commission_days);

        foreach (['DST-TOUR-001', 'DST-TOUR-004', 'DST-TOUR-005'] as $code) {
            $package = Package::query()->where('code', $code)->firstOrFail();
            $this->assertFalse((bool) $package->level_commission_eligible);
            $this->assertFalse((bool) $package->activePlanVersion->level_commission_eligible);
            $this->assertNull($package->activePlanVersion->commission_pool);
            $this->assertNull($package->activePlanVersion->commission_days);
        }
    }

    public function test_new_gold_premium_approvals_snapshot_commission_and_pay_levels_idempotently(): void
    {
        config([
            'deltasupport.client_chart_plan.activation_authorized' => true,
            // Calculation on, wallet posting gates remain off (do not arm automation).
            'deltasupport.controls.daily_financial_cycle_enabled' => true,
            'deltasupport.controls.roi_calculation_enabled' => true,
            'deltasupport.controls.level_calculation_enabled' => true,
            'deltasupport.controls.roi_wallet_crediting_enabled' => false,
            'deltasupport.controls.level_wallet_crediting_enabled' => false,
            'deltasupport.controls.financial_automation_armed' => false,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->seedChartPackages();
        app(ClientChartPlanActivation::class)->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);

        $this->member('ST666666', 'ST666666');
        $chain = [];
        $sponsor = 'ST666666';
        for ($i = 5; $i >= 1; $i--) {
            $id = 'STLI'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $this->member($id, $sponsor);
            // Qualifying upline purchases unlock levels (legacy ladder).
            $this->approveChartPurchase($id, 'DST-ROI-002', '2026-01-01 02:00:00', 'OLD-'.$id);
            $chain[] = $id;
            $sponsor = $id;
        }
        $buyer = 'STLIBUY1';
        $this->member($buyer, 'STLI0001');
        $purchase = $this->approveChartPurchase($buyer, 'DST-ROI-002', '2026-12-01 10:00:00', 'GOLD-NEW');

        $term = PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->firstOrFail();
        $this->assertSame(9, (int) $term->wait_days);
        $this->assertSame('0.2400', bcadd((string) $term->commission_base, '0', 4));
        $this->assertSame(400, (int) $term->commission_days);

        $policy = app(PackageIncomePolicy::class);
        $def = $policy->definitionForPurchase($purchase->fresh());
        $this->assertSame('0.2400', $def['commission_pool']);
        $this->assertSame(400, $def['commission_days']);
        $this->assertTrue($policy->levelSourceEligible(
            $purchase->fresh(),
            Package::query()->where('code', 'DST-ROI-002')->first()
        ));

        // ROI wait 9: approved Dec 1 → first Dec 10 for THIS purchase only.
        $this->assertSame(
            '2026-12-10',
            $policy->firstAccrualDate($purchase->fresh())?->toDateString()
        );

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 00:30:00', 'Asia/Kolkata'));
        $first = app(PackageIncomeAccrual::class)->runControlled('2026-12-10');
        $repeat = app(PackageIncomeAccrual::class)->runControlled('2026-12-10');

        $this->assertGreaterThanOrEqual(1, $first['commission_records']);
        $this->assertSame(0, $repeat['commission_records']);

        $level1 = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->where('member_id', 'STLI0001')
            ->first();
        $this->assertNotNull($level1);
        $this->assertSame('0.0600', bcadd((string) $level1->amount, '0', 4));
        $this->assertSame('0.2400', bcadd((string) $level1->pool_amount, '0', 4));
        $this->assertSame(0, WalletLedgerEntry::query()->where('wallet', 'working')->count());

        // Idempotent: still exactly one Level-1 row for this purchase/date after repeat.
        $this->assertSame(1, PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->where('member_id', 'STLI0001')
            ->whereDate('business_date', '2026-12-10')
            ->count());

        // Premium pool amount check via snapshot definition.
        $premBuyer = 'STLIBUY2';
        $this->member($premBuyer, 'STLI0001');
        $prem = $this->approveChartPurchase($premBuyer, 'DST-TOUR-003', '2026-12-01 11:00:00', 'PREM-NEW');
        $premTerm = PackageIncomeTerm::query()->where('package_purchase_id', $prem->id)->firstOrFail();
        $this->assertSame('2.4000', bcadd((string) $premTerm->commission_base, '0', 4));
        $this->assertSame(400, (int) $premTerm->commission_days);
        $this->assertSame(
            '0.6000',
            $policy->levelAmount('2.4000', 1, CommissionPlan::RATE_BY_LEVEL[1])
        );
    }

    public function test_snapshot_commission_days_and_linked_plan_resolution(): void
    {
        $package = Package::query()->create([
            'code' => 'DST-ROI-002',
            'name' => 'GOLD',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'sort_order' => 1,
        ]);
        $plan = PackagePlanVersion::query()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => '0.2500',
            'roi_days' => 800,
            'commission_pool' => '0.2400',
            'commission_days' => 400,
            'wait_days' => 9,
            'accrual_authority' => true,
            'level_commission_eligible' => true,
            'published_at' => now(),
        ]);
        $package->forceFill(['active_plan_version_id' => $plan->id])->save();
        $this->member('STSNAP01');
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-SNAP-DAYS',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STSNAP01',
            'package_id' => $package->id,
            'package_plan_version_id' => $plan->id,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'GOLD',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-SNAP',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-12-01 10:00:00',
            'reviewed_at' => '2026-12-01 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        // Term has pool snapshot but null commission_days → resolve days from linked plan.
        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $purchase->id,
            'package_plan_version_id' => $plan->id,
            'reference' => 'PIT-PUR-SNAP-DAYS',
            'income_eligible' => true,
            'monthly_amount' => '0.2500',
            'duration_months' => 800,
            'commission_base' => '0.2400',
            'commission_days' => null,
            'wait_days' => 9,
            'snapshotted_at' => now(),
        ]);

        $def = app(PackageIncomePolicy::class)->definitionForPurchase($purchase->fresh());
        $this->assertSame('0.2400', $def['commission_pool']);
        $this->assertSame(400, $def['commission_days']);
        $this->assertTrue(app(PackageIncomePolicy::class)->levelSourceEligible($purchase->fresh(), $package->fresh()));
    }

    public function test_intentionally_disabled_gold_level_income_is_not_auto_filled(): void
    {
        $package = Package::query()->create([
            'code' => 'DST-ROI-002',
            'name' => 'GOLD',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => false,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'sort_order' => 1,
        ]);
        $plan = PackagePlanVersion::query()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => '0.2500',
            'roi_days' => 800,
            'commission_pool' => null,
            'commission_days' => null,
            'wait_days' => 9,
            'accrual_authority' => true,
            'level_commission_eligible' => false,
            'published_at' => now(),
        ]);
        $package->forceFill(['active_plan_version_id' => $plan->id])->save();
        $this->member('STDIS001');
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-DISABLED-LI',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STDIS001',
            'package_id' => $package->id,
            'package_plan_version_id' => $plan->id,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'GOLD',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-DIS',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-12-01 10:00:00',
            'reviewed_at' => '2026-12-01 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        $snapshot = app(\App\Services\PackageIncomeDefinitionResolver::class)->forNewApprovalSnapshot($purchase->fresh());
        $this->assertNotNull($snapshot);
        $this->assertNull($snapshot['commission_pool']);
        $this->assertNull($snapshot['commission_days']);
    }

    public function test_correction_publishes_new_versions_and_remediation_audit_is_read_only(): void
    {
        config([
            'deltasupport.client_chart_plan.activation_authorized' => true,
            'deltasupport.client_chart_plan.level_income_correction_authorized' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->seedChartPackages();

        // Simulate defective activation payload (null pools) then correct.
        foreach (PackageExactReturn::clientChart() as $i => $chart) {
            $package = Package::query()->where('code', $chart['code'])->firstOrFail();
            $broken = PackagePlanVersion::query()->create([
                'package_id' => $package->id,
                'version_number' => 1,
                'status' => PackagePlanVersion::STATUS_PUBLISHED,
                'has_daily_roi' => true,
                'roi_daily' => $chart['roi_daily'],
                'roi_days' => $chart['days'],
                'total_return_cap' => $chart['total_return_cap'],
                'rounding_policy' => $chart['rounding_policy'],
                'final_day_amount' => $chart['final_day_amount'],
                'display_daily' => $chart['display_daily'],
                'display_monthly' => $chart['display_monthly'],
                'wait_days' => 9,
                'commission_pool' => null,
                'commission_days' => null,
                'level_commission_eligible' => in_array($chart['code'], ['DST-ROI-002', 'DST-TOUR-003'], true),
                'accrual_authority' => true,
                'published_at' => now(),
            ]);
            $package->forceFill([
                'income_source' => Package::INCOME_SOURCE_DATABASE,
                'active_plan_version_id' => $broken->id,
                'roi_eligible' => true,
                'level_commission_eligible' => in_array($chart['code'], ['DST-ROI-002', 'DST-TOUR-003'], true),
            ])->save();
        }

        $this->member('STAFF01');
        $brokenPlan = Package::query()->where('code', 'DST-ROI-002')->firstOrFail()->activePlanVersion;
        $brokenPurchase = PackagePurchase::query()->create([
            'reference' => 'PUR-BROKEN-G',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STAFF01',
            'package_id' => $brokenPlan->package_id,
            'package_plan_version_id' => $brokenPlan->id,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'GOLD',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-BROKEN-G',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-12-02 10:00:00',
            'reviewed_at' => '2026-12-02 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
        $brokenTerm = PackageIncomeTerm::query()->create([
            'package_purchase_id' => $brokenPurchase->id,
            'package_plan_version_id' => $brokenPlan->id,
            'reference' => 'PIT-PUR-BROKEN-G',
            'income_eligible' => true,
            'monthly_amount' => '0.2500',
            'duration_months' => 800,
            'commission_base' => null,
            'commission_days' => null,
            'total_return_cap' => '200.0000',
            'rounding_policy' => 'exact_cap_final_day',
            'final_day_amount' => '0.2500',
            'display_daily' => '0.2500',
            'display_monthly' => '7.5000',
            'wait_days' => 9,
            'income_definition_source' => 'purchase_plan_version',
            'snapshotted_at' => '2026-12-02 10:00:00',
        ]);
        $this->assertNull($brokenTerm->commission_base);

        $this->member('STAFF01B');
        $filled = $this->approveAgainstActive('STAFF01B', 'DST-ROI-002', '2026-12-02 11:00:00', 'FILLED-G');
        $filledTerm = PackageIncomeTerm::query()->where('package_purchase_id', $filled->id)->firstOrFail();
        $this->assertSame('0.2400', bcadd((string) $filledTerm->commission_base, '0', 4));
        $this->assertSame(400, (int) $filledTerm->commission_days);
        $this->assertNull($brokenTerm->fresh()->commission_base);

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $auditBefore = app(ClientChartLevelIncomeCorrection::class)->remediationAudit();
        $this->assertGreaterThanOrEqual(1, $auditBefore['affected_count']);
        $this->assertFalse($auditBefore['mutates']);
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());

        $result = app(ClientChartLevelIncomeCorrection::class)
            ->applyFutureOnly($admin, ClientChartLevelIncomeCorrection::CONFIRM);
        $this->assertSame(['DST-ROI-002', 'DST-TOUR-003'], $result['corrected']);

        $gold = Package::query()->where('code', 'DST-ROI-002')->firstOrFail();
        $this->assertSame('0.2400', bcadd((string) $gold->activePlanVersion->commission_pool, '0', 4));
        $this->assertSame(400, (int) $gold->activePlanVersion->commission_days);
        $this->assertSame(9, (int) $gold->activePlanVersion->wait_days);
        $this->assertSame('0.2500', bcadd((string) $gold->activePlanVersion->roi_daily, '0', 4));
        $this->assertSame(800, (int) $gold->activePlanVersion->roi_days);

        // Historical broken snapshot unchanged.
        $this->assertNull($brokenTerm->fresh()->commission_base);
        $this->assertFalse(
            app(PackageIncomePolicy::class)->levelSourceEligible(
                $brokenPurchase->fresh(),
                $gold->fresh()
            )
        );

        // New approval after correction gets pools.
        $this->member('STAFF02');
        $fixed = $this->approveAgainstActive('STAFF02', 'DST-ROI-002', '2026-12-03 10:00:00', 'FIXED-G');
        $fixedTerm = PackageIncomeTerm::query()->where('package_purchase_id', $fixed->id)->firstOrFail();
        $this->assertSame('0.2400', bcadd((string) $fixedTerm->commission_base, '0', 4));
        $this->assertSame(400, (int) $fixedTerm->commission_days);

        foreach (['DST-TOUR-001', 'DST-TOUR-004', 'DST-TOUR-005'] as $code) {
            $package = Package::query()->where('code', $code)->firstOrFail();
            $this->assertFalse((bool) $package->level_commission_eligible);
        }

        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
    }

    public function test_historical_legacy_path_and_gates_remain_safe(): void
    {
        config([
            'deltasupport.client_chart_plan.level_income_correction_authorized' => false,
            'deltasupport.controls.level_wallet_crediting_enabled' => false,
        ]);

        $this->assertFalse((bool) config('deltasupport.controls.level_wallet_crediting_enabled'));
        $this->assertSame('0.2400', config('deltasupport.package_income.packages.DST-ROI-002.commission_pool'));
        $this->assertSame(400, (int) config('deltasupport.package_income.packages.DST-ROI-002.commission_days'));
        $this->assertSame('2.4000', config('deltasupport.package_income.packages.DST-TOUR-003.commission_pool'));
        $this->assertSame(10, (int) config('deltasupport.package_income.wait_days'));
        $this->assertSame(9, (int) config('deltasupport.client_chart_plan.wait_days'));

        $admin = User::factory()->create(['is_admin' => true]);
        $this->seedChartPackages();
        $this->expectException(\RuntimeException::class);
        app(ClientChartLevelIncomeCorrection::class)
            ->applyFutureOnly($admin, ClientChartLevelIncomeCorrection::CONFIRM);
    }

    public function test_correction_audit_is_atomic_and_retry_is_idempotent(): void
    {
        config([
            'deltasupport.client_chart_plan.activation_authorized' => true,
            'deltasupport.client_chart_plan.level_income_correction_authorized' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->seedChartPackages();
        app(ClientChartPlanActivation::class)->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);

        // Simulate defective null Level Income pools after chart activation.
        foreach (ClientChartLevelIncomeCorrection::CORRECTABLE_CODES as $code) {
            $package = Package::query()->where('code', $code)->firstOrFail();
            $active = $package->activePlanVersion;
            $active->forceFill([
                'commission_pool' => null,
                'commission_days' => null,
            ])->save();
        }

        $versionsBefore = PackagePlanVersion::query()->count();
        $walletBefore = Member::query()->sum('working_wallet_amount');
        $roiBefore = Member::query()->sum('roi_wallet_amount');

        AdminActivityLog::creating(function (): void {
            throw new \RuntimeException('forced audit failure');
        });

        try {
            app(ClientChartLevelIncomeCorrection::class)
                ->applyFutureOnly($admin, ClientChartLevelIncomeCorrection::CONFIRM);
            $this->fail('Audit failure must roll back plan publication.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('forced audit failure', $exception->getMessage());
        }

        AdminActivityLog::flushEventListeners();
        $this->assertSame($versionsBefore, PackagePlanVersion::query()->count());
        $this->assertSame(0, AdminActivityLog::query()
            ->where('action', 'client_chart_level_income_plans_corrected_future_only')
            ->count());
        foreach (ClientChartLevelIncomeCorrection::CORRECTABLE_CODES as $code) {
            $active = Package::query()->where('code', $code)->firstOrFail()->activePlanVersion;
            $this->assertNull($active->commission_pool);
            $this->assertNull($active->commission_days);
        }

        $first = app(ClientChartLevelIncomeCorrection::class)
            ->applyFutureOnly($admin, ClientChartLevelIncomeCorrection::CONFIRM);
        $this->assertSame(['DST-ROI-002', 'DST-TOUR-003'], $first['corrected']);
        $versionsAfterFirst = PackagePlanVersion::query()->count();
        $this->assertSame($versionsBefore + 2, $versionsAfterFirst);

        $action = 'client_chart_level_income_plans_corrected_future_only';
        $this->assertSame(53, strlen($action));
        $log = AdminActivityLog::query()->where('action', $action)->firstOrFail();
        $this->assertSame($action, $log->action);
        $this->assertSame(1, AdminActivityLog::query()->where('action', $action)->count());

        $second = app(ClientChartLevelIncomeCorrection::class)
            ->applyFutureOnly($admin, ClientChartLevelIncomeCorrection::CONFIRM);
        $this->assertSame([], $second['corrected']);
        $this->assertSame(['DST-ROI-002', 'DST-TOUR-003'], $second['skipped']);
        $this->assertSame($versionsAfterFirst, PackagePlanVersion::query()->count());
        $this->assertSame(1, AdminActivityLog::query()->where('action', $action)->count());

        $this->assertSame((string) $walletBefore, (string) Member::query()->sum('working_wallet_amount'));
        $this->assertSame((string) $roiBefore, (string) Member::query()->sum('roi_wallet_amount'));
        $this->assertSame(10, (int) config('deltasupport.package_income.wait_days'));
        $this->assertSame(9, (int) config('deltasupport.client_chart_plan.wait_days'));
        $this->assertFalse((bool) config('deltasupport.wallet_ledger.enabled'));
    }

    public function test_missing_audit_recovery_is_idempotent_and_does_not_republish_plans(): void
    {
        config(['deltasupport.client_chart_plan.level_income_correction_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->seedChartPackages();

        // Simulate production: active corrected plans 21/22 already published; audit missing.
        $gold = Package::query()->where('code', 'DST-ROI-002')->firstOrFail();
        $premium = Package::query()->where('code', 'DST-TOUR-003')->firstOrFail();
        foreach ([
            21 => [$gold, '0.2400', '0.2500', 800],
            22 => [$premium, '2.4000', '1.4286', 700],
        ] as $planId => [$package, $pool, $roiDaily, $roiDays]) {
            DB::table('package_plan_versions')->insert([
                'id' => $planId,
                'package_id' => $package->id,
                'version_number' => 1,
                'status' => PackagePlanVersion::STATUS_PUBLISHED,
                'has_daily_roi' => 1,
                'roi_daily' => $roiDaily,
                'roi_days' => $roiDays,
                'commission_pool' => $pool,
                'commission_days' => 400,
                'wait_days' => 9,
                'accrual_authority' => 1,
                'level_commission_eligible' => 1,
                'published_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $package->forceFill([
                'income_source' => Package::INCOME_SOURCE_DATABASE,
                'roi_eligible' => true,
                'level_commission_eligible' => true,
                'active_plan_version_id' => $planId,
            ])->save();
        }

        $this->assertFalse(app(ClientChartLevelIncomeCorrection::class)->correctionAuditExists());
        $versionsBefore = PackagePlanVersion::query()->count();
        $ledgerBefore = WalletLedgerEntry::query()->count();

        $first = app(ClientChartLevelIncomeCorrection::class)
            ->recoverMissingAudit($admin, ClientChartLevelIncomeCorrection::CONFIRM);
        $this->assertTrue($first['recovered']);
        $this->assertFalse($first['already_present']);
        $this->assertSame([21, 22], $first['active_plan_ids']);
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', ClientChartLevelIncomeCorrection::AUDIT_ACTION)
            ->count());

        $second = app(ClientChartLevelIncomeCorrection::class)
            ->recoverMissingAudit($admin, ClientChartLevelIncomeCorrection::CONFIRM);
        $this->assertFalse($second['recovered']);
        $this->assertTrue($second['already_present']);
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', ClientChartLevelIncomeCorrection::AUDIT_ACTION)
            ->count());

        $this->assertSame($versionsBefore, PackagePlanVersion::query()->count());
        $this->assertSame(21, (int) $gold->fresh()->active_plan_version_id);
        $this->assertSame(22, (int) $premium->fresh()->active_plan_version_id);
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame(10, (int) config('deltasupport.package_income.wait_days'));
        $this->assertSame(9, (int) config('deltasupport.client_chart_plan.wait_days'));
    }

    public function test_commission_duration_window_is_400_days(): void
    {
        $policy = app(PackageIncomePolicy::class);
        $first = CarbonImmutable::parse('2026-12-10', 'Asia/Kolkata')->startOfDay();
        $this->assertTrue($policy->withinWindow($first, $first, 400));
        $this->assertTrue($policy->withinWindow($first->addDays(399), $first, 400));
        $this->assertFalse($policy->withinWindow($first->addDays(400), $first, 400));
    }

    private function seedChartPackages(): void
    {
        foreach (PackageExactReturn::clientChart() as $i => $chart) {
            Package::query()->create([
                'code' => $chart['code'],
                'name' => strtoupper($chart['name']),
                'price_usd' => $chart['price'],
                'denomination' => 'USDT',
                'package_type' => Package::TYPE_TOUR_ROI,
                'roi_eligible' => true,
                'auto_roi_enabled' => true,
                'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
                'is_active' => true,
                'income_source' => Package::INCOME_SOURCE_LEGACY,
                'sort_order' => $i + 1,
            ]);
        }
    }

    private function member(string $memberId, ?string $sponsorId = 'ST666666'): Member
    {
        return Member::query()->create([
            'member_id' => $memberId,
            'sponsor_id' => $sponsorId,
            'sponsor_name' => $sponsorId ? 'Sponsor' : null,
            'member_name' => 'Member '.$memberId,
            'mobile_no' => substr(preg_replace('/\D/', '', $memberId).'0000000000', 0, 10),
            'email' => strtolower($memberId).'@licorr.test',
            'status' => 'active',
            'password' => bcrypt('password'),
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
    }

    private function approveChartPurchase(string $memberId, string $code, string $reviewedAt, string $ref): PackagePurchase
    {
        return $this->approveAgainstActive($memberId, $code, $reviewedAt, $ref);
    }

    private function approveAgainstActive(string $memberId, string $code, string $reviewedAt, string $ref): PackagePurchase
    {
        $package = Package::query()->where('code', $code)->firstOrFail();
        $plan = $package->activePlanVersion;
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-'.$ref,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $memberId,
            'package_id' => $package->id,
            'package_plan_version_id' => $plan?->id,
            'package_code' => $code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => $package->price_usd,
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-'.$ref,
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => $reviewedAt,
            'reviewed_at' => $reviewedAt,
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
        app(PackageIncomeTermRecorder::class)->record($purchase->fresh());

        return $purchase->fresh();
    }
}
