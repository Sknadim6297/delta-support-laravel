<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\User;
use App\Services\ClientChartPlanActivation;
use App\Services\FinancialActivationGuard;
use App\Services\FinancialBusinessDateLock;
use App\Services\PackageIncomeAccrual;
use App\Services\PackageIncomeDefinitionResolver;
use App\Services\PackageIncomePolicy;
use App\Services\PackageIncomeTermRecorder;
use App\Services\PackageMissingRoiRemediationPreview;
use App\Services\PackagePlanAdministration;
use App\Services\PackagePurchaseRoiEntitlementAudit;
use App\Support\PackageExactReturn;
use App\Support\PackageReturnDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientChartPackageRoiImplementationTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_chart_exact_return_math_for_all_five_packages(): void
    {
        foreach (PackageExactReturn::clientChart() as $row) {
            $this->assertTrue(PackageExactReturn::cumulativeMatchesCap(
                $row['roi_daily'],
                $row['final_day_amount'],
                $row['days'],
                $row['total_return_cap']
            ), $row['name']);
            $this->assertSame(
                $row['final_day_amount'],
                PackageExactReturn::finalDayFromCap($row['total_return_cap'], $row['roi_daily'], $row['days'])
            );
        }
    }

    public function test_final_day_amount_posts_and_skipped_last_day_is_not_restored(): void
    {
        config([
            'deltasupport.controls.daily_financial_cycle_enabled' => true,
            'deltasupport.controls.roi_calculation_enabled' => true,
            'deltasupport.controls.roi_wallet_crediting_enabled' => false,
        ]);

        $this->member('STCHART01');
        $package = Package::query()->create([
            'code' => 'DST-TOUR-001',
            'name' => 'SILVER PACKAGE',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => true,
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
            'roi_daily' => '0.1111',
            'roi_days' => 3,
            'total_return_cap' => '0.3433',
            'rounding_policy' => PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'final_day_amount' => '0.1211',
            'display_daily' => '0.1100',
            'display_monthly' => '3.3300',
            'wait_days' => 0,
            'accrual_authority' => true,
            'published_at' => now(),
        ]);
        $package->forceFill(['active_plan_version_id' => $plan->id])->save();

        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-CHART-SILVER-1',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STCHART01',
            'package_id' => $package->id,
            'package_plan_version_id' => $plan->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-CHART-1',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-01 06:00:00',
            'reviewed_at' => '2026-11-01 06:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $purchase->id,
            'package_plan_version_id' => $plan->id,
            'reference' => 'PIT-PUR-CHART-SILVER-1',
            'income_eligible' => true,
            'income_definition_source' => 'purchase_plan_version',
            'monthly_amount' => '0.1111',
            'duration_months' => 3,
            'total_return_cap' => '0.3433',
            'rounding_policy' => PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'final_day_amount' => '0.1211',
            'display_daily' => '0.1100',
            'snapshotted_at' => now(),
        ]);

        $accrual = app(PackageIncomeAccrual::class);
        $day1 = $accrual->previewReal('2026-11-01');
        $this->assertSame('0.1111', $day1['roi'][0]['amount']);
        PackageRoiAccrual::query()->create([
            'reference' => 'PROI-'.$purchase->id.'-20261101',
            'idempotency_key' => 'roi:'.$purchase->id.':2026-11-01',
            'package_purchase_id' => $purchase->id,
            'member_id' => 'STCHART01',
            'member_name' => 'Member',
            'package_code' => $package->code,
            'package_name' => $package->name,
            'business_date' => '2026-11-01',
            'amount' => '0.1111',
            'status' => 'accrued',
        ]);

        $day2 = $accrual->previewReal('2026-11-02');
        $this->assertSame('0.1111', $day2['roi'][0]['amount']);
        PackageRoiAccrual::query()->create([
            'reference' => 'PROI-'.$purchase->id.'-20261102',
            'idempotency_key' => 'roi:'.$purchase->id.':2026-11-02',
            'package_purchase_id' => $purchase->id,
            'member_id' => 'STCHART01',
            'member_name' => 'Member',
            'package_code' => $package->code,
            'package_name' => $package->name,
            'business_date' => '2026-11-02',
            'amount' => '0.1111',
            'status' => 'accrued',
        ]);

        $final = $accrual->previewReal('2026-11-03');
        $this->assertSame('0.1211', $final['roi'][0]['amount']);

        // After window ends, no restore of a skipped final day on a later date.
        $after = $accrual->previewReal('2026-11-04');
        $this->assertSame([], $after['roi']);
    }

    public function test_admin_can_publish_exact_return_plan_at_any_authorized_catalog_price(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        // Catalog price is Admin-configured — not hardcoded to 500.
        $package = Package::query()->create([
            'code' => 'DST-TOUR-003',
            'name' => 'PREMIUM PACKAGE',
            'price_usd' => '750.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => false,
            'level_commission_eligible' => true,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'sort_order' => 3,
        ]);

        $version = app(PackagePlanAdministration::class)->savePlanVersion($package, [
            'has_daily_roi' => true,
            'roi_daily' => '1.4286',
            'roi_days' => 700,
            'total_return_cap' => '1000.0000',
            'rounding_policy' => PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'final_day_amount' => '1.4086',
            'display_daily' => '1.4300',
            'display_monthly' => '42.8500',
            'wait_days' => 10,
            'level_commission_eligible' => true,
            'change_note' => 'admin configured premium',
            'accrual_authority' => true,
        ], $admin, true);

        $this->assertSame('750.0000', bcadd((string) $package->fresh()->price_usd, '0', 4));
        $this->assertSame('1.4286', bcadd((string) $version->roi_daily, '0', 4));
        $this->assertSame(700, (int) $version->roi_days);
        $this->assertSame('1000.0000', bcadd((string) $version->total_return_cap, '0', 4));
        $this->assertSame('1.4086', bcadd((string) $version->final_day_amount, '0', 4));
        $this->assertSame(PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY, $version->rounding_policy);
    }

    public function test_financial_activation_guard_does_not_hardcode_premium_catalog_price(): void
    {
        config([
            'deltasupport.package_income.packages.DST-ROI-002' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);

        Package::query()->create([
            'code' => 'DST-ROI-002',
            'name' => 'GOLD',
            'price_usd' => '120.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 2,
        ]);
        Package::query()->create([
            'code' => 'DST-TOUR-003',
            'name' => 'PREMIUM',
            'price_usd' => '625.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 3,
        ]);
        DB::table('package_income_activations')->insert([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => 'activate-tour-package-income',
            'terms_snapshot' => json_encode(['roi_daily' => '2.5000', 'roi_days' => 1000]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $joined = implode(' | ', app(FinancialActivationGuard::class)->inactivePlanIssues());
        $this->assertStringNotContainsString('catalog price must be 500', $joined);
        $this->assertStringNotContainsString('price must be 100.0000', $joined);
        $this->assertStringNotContainsString('DST-TOUR-003 catalog price must be', $joined);
    }

    public function test_client_chart_activation_refuses_until_authorized_and_excludes_delta_share(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        foreach (PackageExactReturn::clientChart() as $i => $chart) {
            Package::query()->create([
                'code' => $chart['code'],
                'name' => strtoupper($chart['name']).' PACKAGE',
                'price_usd' => $chart['price'],
                'denomination' => 'USDT',
                'package_type' => Package::TYPE_TOUR_ROI,
                'roi_eligible' => true,
                'level_commission_eligible' => in_array($chart['code'], ['DST-ROI-002', 'DST-TOUR-003'], true),
                'is_active' => true,
                'income_source' => Package::INCOME_SOURCE_LEGACY,
                'sort_order' => $i + 1,
            ]);
        }
        Package::query()->create([
            'code' => 'DST-RY-006',
            'name' => 'DELTA SHARE',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR,
            'roi_eligible' => false,
            'level_commission_eligible' => false,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'sort_order' => 99,
        ]);

        config(['deltasupport.client_chart_plan.activation_authorized' => false]);
        $activation = app(ClientChartPlanActivation::class);
        try {
            $activation->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);
            $this->fail('Expected refusal while activation_authorized=false');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not authorized', $e->getMessage());
        }

        config(['deltasupport.client_chart_plan.activation_authorized' => true]);
        $result = $activation->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);
        $this->assertSame(['DST-TOUR-001', 'DST-ROI-002', 'DST-TOUR-003', 'DST-TOUR-004', 'DST-TOUR-005'], $result['activated']);
        $this->assertContains('DST-RY-006', $result['skipped']);

        $share = Package::query()->where('code', 'DST-RY-006')->first();
        $this->assertFalse((bool) $share->roi_eligible);
        $this->assertFalse(
            PackagePlanVersion::query()
                ->where('package_id', $share->id)
                ->where('has_daily_roi', true)
                ->where('accrual_authority', true)
                ->exists()
        );

        foreach (PackageExactReturn::clientChart() as $chart) {
            $pkg = Package::query()->where('code', $chart['code'])->first();
            $this->assertSame(Package::INCOME_SOURCE_DATABASE, (string) $pkg->income_source);
            $plan = $pkg->activePlanVersion;
            $this->assertNotNull($plan);
            $this->assertTrue((bool) $plan->accrual_authority);
            $this->assertSame($chart['roi_daily'], bcadd((string) $plan->roi_daily, '0', 4));
            $this->assertSame($chart['days'], (int) $plan->roi_days);
            $this->assertSame(9, (int) $plan->wait_days);
            $this->assertSame($chart['total_return_cap'], bcadd((string) $plan->total_return_cap, '0', 4));
            $this->assertSame(
                $chart['display_monthly'],
                PackageReturnDisplay::displayMonthly($plan->display_monthly, $plan->display_daily, $plan->roi_daily)
            );
        }
        config(['deltasupport.client_chart_plan.activation_authorized' => false]);
    }

    public function test_chart_wait_is_nine_days_for_new_purchases_and_legacy_wait_stays_ten(): void
    {
        $this->assertSame(10, (int) config('deltasupport.package_income.wait_days'));
        $this->assertSame(9, (int) config('deltasupport.client_chart_plan.wait_days'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.activation_authorized'));

        $admin = User::factory()->create(['is_admin' => true]);
        $this->member('STWAITNEW');
        $this->member('STWAITHIST');

        $package = Package::query()->create([
            'code' => 'DST-TOUR-001',
            'name' => 'SILVER PACKAGE',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => true,
            'level_commission_eligible' => false,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'sort_order' => 1,
        ]);

        $chartPlan = PackagePlanVersion::query()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => '0.1111',
            'roi_days' => 900,
            'wait_days' => 9,
            'total_return_cap' => '100.0000',
            'rounding_policy' => PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'final_day_amount' => '0.1211',
            'accrual_authority' => true,
            'published_at' => now(),
        ]);
        $package->forceFill(['active_plan_version_id' => $chartPlan->id])->save();

        $newPurchase = PackagePurchase::query()->create([
            'reference' => 'PUR-WAIT-NEW',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STWAITNEW',
            'package_id' => $package->id,
            'package_plan_version_id' => $chartPlan->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-WAIT-NEW',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-12-01 10:00:00',
            'reviewed_at' => '2026-12-01 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        $term = app(PackageIncomeTermRecorder::class)->record($newPurchase->fresh());
        $this->assertSame(9, (int) $term->wait_days);
        $this->assertSame('2026-12-10', optional($term->first_accrual_date)?->toDateString() ?? (string) $term->first_accrual_date);

        $policy = app(PackageIncomePolicy::class);
        $this->assertSame('2026-12-10', $policy->firstAccrualDate($newPurchase->fresh())?->toDateString());

        // Historical purchase without wait snapshot keeps legacy global wait of 10.
        $historical = PackagePurchase::query()->create([
            'reference' => 'PUR-WAIT-HIST',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STWAITHIST',
            'package_id' => $package->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-WAIT-HIST',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-01 10:00:00',
            'reviewed_at' => '2026-11-01 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $historical->id,
            'reference' => 'PIT-PUR-WAIT-HIST',
            'income_eligible' => true,
            'income_definition_source' => 'legacy_config',
            'monthly_amount' => '0.1100',
            'duration_months' => 900,
            'first_accrual_rule' => 'approval_plus_wait_days',
            'snapshotted_at' => now(),
        ]);

        $this->assertSame('2026-11-11', $policy->firstAccrualDate($historical->fresh())?->toDateString());
        $this->assertSame(10, (int) config('deltasupport.package_income.wait_days'));
        $this->assertNull(PackageIncomeTerm::query()->where('package_purchase_id', $historical->id)->value('wait_days'));
    }

    public function test_sixty_three_purchase_cohort_keeps_entitlements_after_chart_cutover(): void
    {
        config([
            'deltasupport.package_income.packages.DST-ROI-002' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
            'deltasupport.client_chart_plan.activation_authorized' => true,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $packages = [];
        foreach ([
            ['DST-TOUR-001', 'SILVER', '50.0000', Package::TYPE_TOUR_ROI, true],
            ['DST-ROI-002', 'GOLD', '100.0000', Package::TYPE_TOUR_ROI, true],
            ['DST-TOUR-003', 'PREMIUM', '500.0000', Package::TYPE_TOUR_ROI, true],
            ['DST-TOUR-004', 'VIP', '1000.0000', Package::TYPE_TOUR_ROI, true],
            ['DST-TOUR-005', 'DIAMOND', '5000.0000', Package::TYPE_TOUR_ROI, true],
            ['DST-RY-006', 'DELTA SHARE', '50.0000', Package::TYPE_TOUR, false],
        ] as $i => [$code, $name, $price, $type, $roi]) {
            $packages[$code] = Package::query()->create([
                'code' => $code,
                'name' => $name,
                'price_usd' => $price,
                'denomination' => 'USDT',
                'package_type' => $type,
                'roi_eligible' => $roi,
                'level_commission_eligible' => $roi && in_array($code, ['DST-ROI-002', 'DST-TOUR-003'], true),
                'is_active' => true,
                'income_source' => in_array($code, ['DST-ROI-002', 'DST-TOUR-003'], true)
                    ? Package::INCOME_SOURCE_LEGACY
                    : Package::INCOME_SOURCE_DATABASE,
                'sort_order' => $i + 1,
            ]);
        }

        // Production-shaped cohort: 39 entitled + 20 null + 4 Delta Share = 63.
        $cohort = [
            'entitled_silver' => array_fill(0, 8, ['DST-TOUR-001', true, '0.1100', 900, '50.0000']),
            'null_silver' => array_fill(0, 8, ['DST-TOUR-001', false, null, null, '50.0000']),
            'entitled_gold' => array_fill(0, 12, ['DST-ROI-002', true, '0.2500', 800, '100.0000']),
            'null_gold' => array_fill(0, 8, ['DST-ROI-002', false, null, null, '100.0000']),
            'premium_legacy' => [
                ['DST-TOUR-003', true, '2.5000', 1000, '1000.0000'],
                ['DST-TOUR-003', true, '2.5000', 1000, '1000.0000'],
                ['DST-TOUR-003', true, '2.5000', 1000, '1000.0000'],
            ],
            'entitled_vip' => array_fill(0, 8, ['DST-TOUR-004', true, '3.3300', 600, '1000.0000']),
            'null_vip' => array_fill(0, 4, ['DST-TOUR-004', false, null, null, '1000.0000']),
            'entitled_diamond' => array_fill(0, 8, ['DST-TOUR-005', true, '17.5400', 570, '5000.0000']),
            'delta_share' => array_fill(0, 4, ['DST-RY-006', false, null, null, '50.0000']),
        ];
        $rows = [];
        foreach ($cohort as $group) {
            foreach ($group as $row) {
                $rows[] = $row;
            }
        }
        $this->assertCount(63, $rows);

        $before = [];
        $audit = app(PackagePurchaseRoiEntitlementAudit::class);
        foreach ($rows as $index => [$code, $entitled, $daily, $days, $price]) {
            $memberId = 'ST63'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT);
            $this->member($memberId);
            $purchase = PackagePurchase::query()->create([
                'reference' => 'PUR-63-'.$index,
                'idempotency_key' => (string) Str::uuid(),
                'member_id' => $memberId,
                'package_id' => $packages[$code]->id,
                'package_code' => $code,
                'package_name' => $packages[$code]->name,
                'package_type' => $packages[$code]->package_type,
                'price_usd' => $price,
                'denomination' => 'USDT',
                'network' => 'TRC20',
                'payment_reference' => 'TX-63-'.$index,
                'status' => PackagePurchase::APPROVED,
                'submitted_at' => now()->subDays(30),
                'reviewed_at' => now()->subDays(30),
                'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
            ]);
            if ($entitled) {
                PackageIncomeTerm::query()->create([
                    'package_purchase_id' => $purchase->id,
                    'reference' => 'PIT-PUR-63-'.$index,
                    'income_eligible' => true,
                    'income_definition_source' => in_array($code, ['DST-ROI-002', 'DST-TOUR-003'], true)
                        ? 'legacy_config'
                        : 'purchase_plan_version',
                    'monthly_amount' => $daily,
                    'duration_months' => $days,
                    'snapshotted_at' => now(),
                ]);
            } elseif ($code !== 'DST-RY-006') {
                PackageIncomeTerm::query()->create([
                    'package_purchase_id' => $purchase->id,
                    'reference' => 'PIT-PUR-63-'.$index,
                    'income_eligible' => false,
                    'income_definition_source' => null,
                    'monthly_amount' => null,
                    'duration_months' => null,
                    'snapshotted_at' => now(),
                ]);
            }
            $before[$purchase->id] = $audit->rowForPurchase($purchase->fresh());
        }

        // Premium IDs 8/12/25 analogues are the three legacy premium rows above (indices of entitled premiums).
        $premiumPurchases = PackagePurchase::query()->where('package_code', 'DST-TOUR-003')->orderBy('id')->get();
        $this->assertCount(3, $premiumPurchases);

        app(ClientChartPlanActivation::class)->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);

        $unchanged = 0;
        foreach ($before as $purchaseId => $beforeRow) {
            $afterRow = $audit->rowForPurchase(PackagePurchase::query()->findOrFail($purchaseId));
            $this->assertSame($beforeRow['roi_daily'], $afterRow['roi_daily'], 'purchase '.$purchaseId);
            $this->assertSame($beforeRow['roi_days'], $afterRow['roi_days'], 'purchase '.$purchaseId);
            $this->assertSame($beforeRow['entitlement_source'], $afterRow['entitlement_source'], 'purchase '.$purchaseId);
            $unchanged++;
        }
        $this->assertSame(63, $unchanged);

        foreach ($premiumPurchases as $premium) {
            $row = $audit->rowForPurchase($premium->fresh());
            $this->assertSame('2.5000', $row['roi_daily']);
            $this->assertSame(1000, $row['roi_days']);
        }

        $termsBeforeRemediation = DB::table('package_income_terms')->count();
        $walletsBeforeRemediation = DB::table('wallet_ledger_entries')->count();
        $preview = app(PackageMissingRoiRemediationPreview::class)->report();
        $this->assertFalse($preview['mutates']);
        $this->assertSame($termsBeforeRemediation, DB::table('package_income_terms')->count());
        $this->assertSame($walletsBeforeRemediation, DB::table('wallet_ledger_entries')->count());
        $this->assertCount(20, $preview['candidates']);
    }

    public function test_package_plan_guard_is_shared_with_financial_daily_lock_sequence(): void
    {
        $lock = app(FinancialBusinessDateLock::class);
        $this->assertSame('package-catalog-plan-cutover', $lock->packagePlanGuardKey());
        $held = $lock->acquirePackagePlanGuard('test hold');
        try {
            $this->expectException(\RuntimeException::class);
            $lock->acquireForExecution('2026-11-30');
        } finally {
            $lock->releaseAll($held);
        }
    }

    public function test_historical_premium_survives_database_cutover_and_remediation_preview_is_read_only(): void
    {
        config([
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);

        $this->member('ST100017');
        $package = Package::query()->create([
            'code' => 'DST-TOUR-003',
            'name' => 'PREMIUM PACKAGE',
            'price_usd' => '500.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 3,
        ]);

        $historical = PackagePurchase::query()->create([
            'reference' => 'PUR-HIST-PREMIUM',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'ST100017',
            'package_id' => $package->id,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'Delta Support 3-Year Tour Package',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-HIST-P',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => now()->subDays(20),
            'reviewed_at' => now()->subDays(20),
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        $futurePlan = PackagePlanVersion::query()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => '1.4286',
            'roi_days' => 700,
            'total_return_cap' => '1000.0000',
            'rounding_policy' => PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'final_day_amount' => '1.4086',
            'accrual_authority' => true,
            'published_at' => now(),
        ]);
        $package->forceFill([
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'active_plan_version_id' => $futurePlan->id,
        ])->save();

        $row = app(PackagePurchaseRoiEntitlementAudit::class)->rowForPurchase($historical->fresh());
        $this->assertSame('2.5000', $row['roi_daily']);
        $this->assertSame(1000, $row['roi_days']);
        $this->assertSame('legacy_config', $row['entitlement_source']);

        $catalog = app(PackageIncomeDefinitionResolver::class)->forPackageCode('DST-TOUR-003');
        $this->assertSame('1.4286', $catalog['roi_daily']);

        $termsBefore = DB::table('package_income_terms')->count();
        $walletsBefore = DB::table('wallet_ledger_entries')->count();
        Artisan::call('financial:preview-missing-roi-remediation', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true);
        $this->assertFalse($payload['mutates']);
        $this->assertSame($termsBefore, DB::table('package_income_terms')->count());
        $this->assertSame($walletsBefore, DB::table('wallet_ledger_entries')->count());
        $this->assertNull(app(PackageMissingRoiRemediationPreview::class)->report()['delta_share'][0]['proposal']);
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
            'password' => bcrypt('password'),
        ]);
    }
}
