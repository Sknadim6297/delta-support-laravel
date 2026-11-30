<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Services\PackageIncomeDefinitionResolver;
use App\Services\PackagePurchaseRoiEntitlementAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PackagePurchaseRoiEntitlementAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_is_read_only_and_reports_null_entitlement_reason(): void
    {
        $this->member('ST100099');

        $package = Package::query()->create([
            'code' => 'DST-ROI-002',
            'name' => 'GOLD PACKAGE',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 2,
        ]);

        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-TEST-NULL-GOLD',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'ST100099',
            'package_id' => $package->id,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'GOLD PACKAGE',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-NULL-GOLD',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $purchase->id,
            'reference' => 'PIT-'.$purchase->reference,
            'income_eligible' => false,
            'income_definition_source' => null,
            'monthly_amount' => null,
            'duration_months' => null,
            'commission_base' => null,
            'first_accrual_rule' => 'approval_plus_wait_days',
            'snapshotted_at' => now(),
        ]);

        $walletBefore = DB::table('wallet_ledger_entries')->count();
        $termBefore = DB::table('package_income_terms')->count();
        $accrualBefore = DB::table('package_roi_accruals')->count();
        $packageBefore = (string) $package->fresh()->income_source;

        $exit = Artisan::call('financial:audit-purchase-roi-entitlements', [
            '--json' => true,
            '--null-only' => true,
        ]);
        $this->assertSame(0, $exit);

        $payload = json_decode(Artisan::output(), true);
        $this->assertIsArray($payload);
        $this->assertFalse($payload['mutates']);
        $this->assertSame(1, $payload['totals']['null_entitlement']);
        $this->assertSame('income_term_without_roi_fields', $payload['null_entitlements'][0]['null_reason']);
        $this->assertSame($purchase->id, $payload['null_entitlements'][0]['purchase_id']);

        $this->assertSame($walletBefore, DB::table('wallet_ledger_entries')->count());
        $this->assertSame($termBefore, DB::table('package_income_terms')->count());
        $this->assertSame($accrualBefore, DB::table('package_roi_accruals')->count());
        $this->assertSame($packageBefore, (string) $package->fresh()->income_source);
        $this->assertDatabaseHas('package_income_terms', [
            'package_purchase_id' => $purchase->id,
            'monthly_amount' => null,
        ]);
    }

    public function test_historical_premium_keeps_legacy_after_income_source_switches_to_database(): void
    {
        $this->member('ST100017');
        $this->member('ST100018');

        config([
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);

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
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 3,
        ]);

        $historical = PackagePurchase::query()->create([
            'reference' => 'PUR-TEST-PREMIUM-HIST',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'ST100017',
            'package_id' => $package->id,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'Delta Support 3-Year Tour Package',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-PREMIUM-HIST',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => now()->subDays(20),
            'reviewed_at' => now()->subDays(20),
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        $audit = app(PackagePurchaseRoiEntitlementAudit::class);
        $resolver = app(PackageIncomeDefinitionResolver::class);

        $before = $audit->rowForPurchase($historical);
        $this->assertTrue($before['entitled']);
        $this->assertSame('2.5000', $before['roi_daily']);
        $this->assertSame(1000, $before['roi_days']);
        $this->assertSame('legacy_config', $before['entitlement_source']);

        $futurePlan = PackagePlanVersion::query()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => '1.4286',
            'roi_days' => 700,
            'wait_days' => 10,
            'roi_start_rule' => 'approval_plus_wait_days',
            'roi_end_rule' => 'first_accrual_plus_duration_minus_one',
            'commission_pool' => null,
            'commission_days' => null,
            'level_commission_eligible' => true,
            'accrual_authority' => true,
            'label' => 'future exact-return premium',
            'published_at' => now(),
        ]);

        $package->forceFill([
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'active_plan_version_id' => $futurePlan->id,
        ])->save();

        $after = $audit->rowForPurchase($historical->fresh());
        $this->assertTrue($after['entitled']);
        $this->assertSame('2.5000', $after['roi_daily']);
        $this->assertSame(1000, $after['roi_days']);
        $this->assertSame('legacy_config', $after['entitlement_source']);
        $this->assertSame('2500.0000', $after['entitled_max_liability']);

        $catalog = $resolver->forPackageCode('DST-TOUR-003');
        $this->assertNotNull($catalog);
        $this->assertSame('1.4286', $catalog['roi_daily']);
        $this->assertSame(700, $catalog['roi_days']);
        $this->assertSame(PackageIncomeDefinitionResolver::SOURCE_DATABASE, $catalog['source']);

        $futurePurchase = PackagePurchase::query()->create([
            'reference' => 'PUR-TEST-PREMIUM-FUTURE',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'ST100018',
            'package_id' => $package->id,
            'package_plan_version_id' => $futurePlan->id,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'PREMIUM PACKAGE',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '500.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-PREMIUM-FUTURE',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $futurePurchase->id,
            'package_plan_version_id' => $futurePlan->id,
            'reference' => 'PIT-'.$futurePurchase->reference,
            'income_eligible' => true,
            'income_definition_source' => 'purchase_plan_version',
            'monthly_amount' => '1.4286',
            'duration_months' => 700,
            'commission_base' => null,
            'first_accrual_rule' => 'approval_plus_wait_days',
            'snapshotted_at' => now(),
        ]);

        $futureRow = $audit->rowForPurchase($futurePurchase->fresh());
        $this->assertTrue($futureRow['entitled']);
        $this->assertSame('1.4286', $futureRow['roi_daily']);
        $this->assertSame(700, $futureRow['roi_days']);
        $this->assertNotSame('legacy_config', $futureRow['entitlement_source']);

        // Rollback compatibility: restoring catalog to legacy must not rewrite either snapshot path.
        $package->forceFill([
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'active_plan_version_id' => $futurePlan->id,
        ])->save();

        $histAfterRollback = $audit->rowForPurchase($historical->fresh());
        $futureAfterRollback = $audit->rowForPurchase($futurePurchase->fresh());
        $this->assertSame('2.5000', $histAfterRollback['roi_daily']);
        $this->assertSame(1000, $histAfterRollback['roi_days']);
        $this->assertSame('1.4286', $futureAfterRollback['roi_daily']);
        $this->assertSame(700, $futureAfterRollback['roi_days']);
    }

    public function test_future_only_cutover_preserves_mixed_historical_entitlements(): void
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

        $silver = $this->package('DST-TOUR-001', 'SILVER PACKAGE', '50.0000', Package::INCOME_SOURCE_DATABASE, 1);
        $gold = $this->package('DST-ROI-002', 'GOLD PACKAGE', '100.0000', Package::INCOME_SOURCE_LEGACY, 2);
        $premium = $this->package('DST-TOUR-003', 'PREMIUM PACKAGE', '500.0000', Package::INCOME_SOURCE_LEGACY, 3);
        $vip = $this->package('DST-TOUR-004', 'VIP PACKAGE', '1000.0000', Package::INCOME_SOURCE_DATABASE, 4);

        $silverPlan = $this->publishedPlan($silver, '0.1100', 900, 1);
        $vipPlan = $this->publishedPlan($vip, '3.3300', 600, 1);
        $silver->forceFill(['active_plan_version_id' => $silverPlan->id])->save();
        $vip->forceFill(['active_plan_version_id' => $vipPlan->id])->save();

        $this->member('STCUT001');
        $this->member('STCUT002');
        $this->member('STCUT003');
        $this->member('STCUT004');
        $this->member('STCUT005');
        $this->member('STCUT006');

        $rows = [
            $this->approvedPurchase('STCUT001', $silver, '50.0000', null, null, null),
            $this->approvedPurchase('STCUT002', $silver, '50.0000', $silverPlan->id, '0.1100', 900),
            $this->approvedPurchase('STCUT003', $gold, '100.0000', null, null, null), // empty term lock
            $this->approvedPurchase('STCUT004', $gold, '100.0000', null, '0.2500', 800),
            $this->approvedPurchase('STCUT005', $premium, '1000.0000', null, false, false), // no term → legacy
            $this->approvedPurchase('STCUT006', $vip, '1000.0000', null, null, null),
        ];

        $audit = app(PackagePurchaseRoiEntitlementAudit::class);
        $before = [];
        foreach ($rows as $purchase) {
            $before[$purchase->id] = $this->fingerprint($audit->rowForPurchase($purchase));
        }

        $this->assertFalse($before[$rows[0]->id]['entitled']);
        $this->assertTrue($before[$rows[1]->id]['entitled']);
        $this->assertSame('0.1100', $before[$rows[1]->id]['roi_daily']);
        $this->assertFalse($before[$rows[2]->id]['entitled']);
        $this->assertTrue($before[$rows[3]->id]['entitled']);
        $this->assertSame('0.2500', $before[$rows[3]->id]['roi_daily']);
        $this->assertTrue($before[$rows[4]->id]['entitled']);
        $this->assertSame('2.5000', $before[$rows[4]->id]['roi_daily']);
        $this->assertSame(1000, $before[$rows[4]->id]['roi_days']);
        $this->assertFalse($before[$rows[5]->id]['entitled']);

        $newSilver = $this->publishedPlan($silver, '0.1111', 900, 2);
        $newGold = $this->publishedPlan($gold, '0.2500', 800, 1);
        $newPremium = $this->publishedPlan($premium, '1.4286', 700, 1);
        $newVip = $this->publishedPlan($vip, '3.3333', 600, 2);

        $silver->forceFill([
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'active_plan_version_id' => $newSilver->id,
        ])->save();
        $gold->forceFill([
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'active_plan_version_id' => $newGold->id,
        ])->save();
        $premium->forceFill([
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'active_plan_version_id' => $newPremium->id,
        ])->save();
        $vip->forceFill([
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'active_plan_version_id' => $newVip->id,
        ])->save();

        foreach ($rows as $purchase) {
            $after = $this->fingerprint($audit->rowForPurchase($purchase->fresh()));
            $this->assertSame(
                $before[$purchase->id],
                $after,
                'Purchase '.$purchase->reference.' entitlement changed during future-only cutover'
            );
        }
    }

    public function test_exact_return_and_final_day_amounts_for_five_packages(): void
    {
        $chart = [
            ['Silver', '100.0000', 900, '0.1111', '0.1211'],
            ['Gold', '200.0000', 800, '0.2500', '0.2500'],
            ['Premium', '1000.0000', 700, '1.4286', '1.4086'],
            ['VIP', '2000.0000', 600, '3.3333', '3.3533'],
            ['Diamond', '10000.0000', 570, '17.5439', '17.5209'],
        ];

        foreach ($chart as [$name, $cap, $days, $daily, $final]) {
            $n1 = $days - 1;
            $sumN1 = bcmul($daily, (string) $n1, 4);
            $computedFinal = bcsub($cap, $sumN1, 4);
            $total = bcadd($sumN1, $final, 4);

            $this->assertSame($final, $computedFinal, $name.' final-day mismatch');
            $this->assertSame($cap, $total, $name.' cumulative mismatch');
            $this->assertSame(0, bccomp(bcadd(bcmul($daily, (string) $days, 8), '0', 4), bcmul($daily, (string) $days, 4), 4));
        }
    }

    /**
     * @return array{entitled: bool, roi_daily: ?string, roi_days: ?int, entitlement_source: ?string, entitled_max_liability: ?string, null_reason: ?string}
     */
    private function fingerprint(array $row): array
    {
        return [
            'entitled' => (bool) $row['entitled'],
            'roi_daily' => $row['roi_daily'],
            'roi_days' => $row['roi_days'],
            'entitlement_source' => $row['entitlement_source'],
            'entitled_max_liability' => $row['entitled_max_liability'],
            'null_reason' => $row['null_reason'],
        ];
    }

    private function package(string $code, string $name, string $price, string $incomeSource, int $sort): Package
    {
        return Package::query()->create([
            'code' => $code,
            'name' => $name,
            'price_usd' => $price,
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => $incomeSource,
            'sort_order' => $sort,
        ]);
    }

    private function publishedPlan(Package $package, string $daily, int $days, int $versionNumber): PackagePlanVersion
    {
        return PackagePlanVersion::query()->create([
            'package_id' => $package->id,
            'version_number' => $versionNumber,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => $daily,
            'roi_days' => $days,
            'wait_days' => 10,
            'roi_start_rule' => 'approval_plus_wait_days',
            'roi_end_rule' => 'first_accrual_plus_duration_minus_one',
            'level_commission_eligible' => true,
            'accrual_authority' => true,
            'label' => $package->code.' v'.$versionNumber,
            'published_at' => now(),
        ]);
    }

    private function approvedPurchase(
        string $memberId,
        Package $package,
        string $price,
        ?int $planVersionId,
        string|false|null $termDaily,
        int|false|null $termDays,
    ): PackagePurchase {
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-'.$memberId.'-'.Str::upper(Str::random(4)),
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $memberId,
            'package_id' => $package->id,
            'package_plan_version_id' => $planVersionId,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => $price,
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-'.$memberId.'-'.Str::upper(Str::random(3)),
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => now()->subDays(15),
            'reviewed_at' => now()->subDays(15),
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        if ($termDaily !== false) {
            PackageIncomeTerm::query()->create([
                'package_purchase_id' => $purchase->id,
                'package_plan_version_id' => $planVersionId,
                'reference' => 'PIT-'.$purchase->reference,
                'income_eligible' => $termDaily !== null,
                'income_definition_source' => $termDaily === null ? null : 'purchase_plan_version',
                'monthly_amount' => $termDaily,
                'duration_months' => $termDays,
                'snapshotted_at' => now()->subDays(15),
            ]);
        }

        return $purchase;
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
