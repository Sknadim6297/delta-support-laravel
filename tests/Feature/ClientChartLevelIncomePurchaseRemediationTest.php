<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelAccrual;
use App\Models\PackageLevelIncomeEntitlementCorrection;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\ClientChartLevelIncomePurchaseRemediation;
use App\Services\PackageIncomePolicy;
use App\Support\PackageExactReturn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientChartLevelIncomePurchaseRemediationTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_lists_exact_missed_amounts_without_mutating(): void
    {
        [$admin, $sponsor, $buyer, $purchase] = $this->seedBrokenGoldPurchase('2026-11-20 10:00:00');

        $preview = app(ClientChartLevelIncomePurchaseRemediation::class)->preview('2026-12-01');

        $this->assertFalse($preview['mutates']);
        $this->assertSame(1, $preview['affected_count']);
        $this->assertSame((int) $purchase->id, $preview['purchases'][0]['purchase_id']);
        $this->assertSame('0.2400', $preview['purchases'][0]['proposed_commission_pool']);
        $this->assertSame(400, $preview['purchases'][0]['proposed_commission_days']);
        $this->assertGreaterThan(0, $preview['purchases'][0]['missed_day_count']);
        $this->assertNotEmpty($preview['purchases'][0]['missed_days'][0]['beneficiaries']);
        $this->assertSame('0.0600', $preview['purchases'][0]['missed_days'][0]['beneficiaries'][0]['amount']);
        $this->assertSame(0, PackageLevelIncomeEntitlementCorrection::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame('0.0000', $sponsor->fresh()->working_wallet_amount);
        $this->assertSame(10, (int) config('deltasupport.package_income.wait_days'));
        $this->assertSame(9, (int) config('deltasupport.client_chart_plan.wait_days'));
        $this->assertFalse((bool) config('deltasupport.wallet_ledger.enabled'));
        unset($admin, $buyer);
    }

    public function test_entitlement_overlay_is_idempotent_and_preserves_term_roi_history(): void
    {
        config(['deltasupport.client_chart_plan.level_income_entitlement_correction_authorized' => true]);
        [$admin, $sponsor, $buyer, $purchase] = $this->seedBrokenGoldPurchase('2026-11-20 10:00:00');
        $term = PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->firstOrFail();
        $this->assertNull($term->commission_base);
        $roiDaily = bcadd((string) $term->monthly_amount, '0', 4);
        $roiDays = (int) $term->duration_months;
        $wait = (int) $term->wait_days;
        $ledgerBefore = WalletLedgerEntry::query()->count();

        $service = app(ClientChartLevelIncomePurchaseRemediation::class);
        $first = $service->applyEntitlementCorrections(
            $admin,
            ClientChartLevelIncomePurchaseRemediation::ENTITLEMENT_CONFIRM
        );
        $second = $service->applyEntitlementCorrections(
            $admin,
            ClientChartLevelIncomePurchaseRemediation::ENTITLEMENT_CONFIRM
        );

        $this->assertSame([(int) $purchase->id], $first['created']);
        $this->assertSame([(int) $purchase->id], $second['skipped']);
        $this->assertSame(1, PackageLevelIncomeEntitlementCorrection::query()->count());
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', ClientChartLevelIncomePurchaseRemediation::AUDIT_ENTITLEMENT)
            ->count());

        $term->refresh();
        $this->assertNull($term->commission_base);
        $this->assertSame($roiDaily, bcadd((string) $term->monthly_amount, '0', 4));
        $this->assertSame($roiDays, (int) $term->duration_months);
        $this->assertSame($wait, (int) $term->wait_days);
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame('0.0000', $sponsor->fresh()->working_wallet_amount);
        $this->assertSame('0.0000', $buyer->fresh()->working_wallet_amount);

        $def = app(PackageIncomePolicy::class)->definitionForPurchase($purchase->fresh());
        $this->assertSame('0.2400', $def['commission_pool']);
        $this->assertSame(400, $def['commission_days']);
        $this->assertTrue(app(PackageIncomePolicy::class)->levelSourceEligible(
            $purchase->fresh(),
            Package::query()->where('code', 'DST-ROI-002')->first()
        ));
    }

    public function test_missed_posting_credits_unified_wallet_once_and_stays_gated(): void
    {
        config([
            'deltasupport.client_chart_plan.level_income_entitlement_correction_authorized' => true,
            'deltasupport.client_chart_plan.level_income_missed_posting_authorized' => false,
        ]);
        [$admin, $sponsor, $buyer, $purchase] = $this->seedBrokenGoldPurchase('2026-11-20 10:00:00');
        $service = app(ClientChartLevelIncomePurchaseRemediation::class);
        $service->applyEntitlementCorrections($admin, ClientChartLevelIncomePurchaseRemediation::ENTITLEMENT_CONFIRM);

        try {
            $service->postMissedIncome($admin, ClientChartLevelIncomePurchaseRemediation::POSTING_CONFIRM, '2026-12-01');
            $this->fail('Posting must stay gated.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('not authorized', $exception->getMessage());
        }
        $this->assertSame('0.0000', $sponsor->fresh()->working_wallet_amount);

        config(['deltasupport.client_chart_plan.level_income_missed_posting_authorized' => true]);
        $first = $service->postMissedIncome($admin, ClientChartLevelIncomePurchaseRemediation::POSTING_CONFIRM, '2026-12-01');
        $second = $service->postMissedIncome($admin, ClientChartLevelIncomePurchaseRemediation::POSTING_CONFIRM, '2026-12-01');

        $this->assertGreaterThan(0, $first['posted_lines']);
        $this->assertSame(1, bccomp($first['total_credited'], '0', 4));
        $this->assertSame(0, $second['posted_lines']);
        $this->assertSame($first['total_credited'], $sponsor->fresh()->working_wallet_amount);
        $this->assertSame('0.0000', $sponsor->fresh()->roi_wallet_amount);
        $this->assertSame('0.0000', $buyer->fresh()->working_wallet_amount);
        $this->assertSame(
            $first['posted_lines'],
            PackageLevelAccrual::query()->where('package_purchase_id', $purchase->id)->where('status', 'accrued')->count()
        );
        $this->assertSame(10, (int) config('deltasupport.package_income.wait_days'));
        $this->assertFalse((bool) config('deltasupport.wallet_ledger.enabled'));
    }

    public function test_eighteen_affected_purchases_are_identified_without_changing_valid_history(): void
    {
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.level_income_entitlement_correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.level_income_missed_posting_authorized'));

        $admin = User::factory()->create(['is_admin' => true]);
        $this->member('ST666666', 'ST666666');
        $sponsor = $this->member('STSP18', 'ST666666');
        $this->seedPackageAndPurchase($sponsor->member_id, 'DST-ROI-002', '2026-10-01 10:00:00', 'SP18-QUAL', true);

        $affected = [];
        for ($i = 1; $i <= 12; $i++) {
            $buyer = $this->member('STG18'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), $sponsor->member_id);
            $affected[] = $this->seedPackageAndPurchase(
                $buyer->member_id,
                'DST-ROI-002',
                '2026-11-20 10:00:00',
                'G18-'.$i,
                false
            )->id;
        }
        for ($i = 1; $i <= 6; $i++) {
            $buyer = $this->member('STP18'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), $sponsor->member_id);
            $affected[] = $this->seedPackageAndPurchase(
                $buyer->member_id,
                'DST-TOUR-003',
                '2026-11-21 10:00:00',
                'P18-'.$i,
                false
            )->id;
        }
        $this->assertCount(18, $affected);

        // Valid historical Gold entitlement must stay out of remediation.
        $validBuyer = $this->member('STVALID18', $sponsor->member_id);
        $valid = $this->seedPackageAndPurchase(
            $validBuyer->member_id,
            'DST-ROI-002',
            '2026-10-15 10:00:00',
            'VALID-HIST',
            true
        );
        $validTerm = PackageIncomeTerm::query()->where('package_purchase_id', $valid->id)->firstOrFail();
        $this->assertSame('0.2400', bcadd((string) $validTerm->commission_base, '0', 4));
        $this->assertSame(400, (int) $validTerm->commission_days);

        $preview = app(ClientChartLevelIncomePurchaseRemediation::class)->preview('2026-12-01');
        $ids = array_column($preview['purchases'], 'purchase_id');
        sort($ids);
        $expected = $affected;
        sort($expected);

        $this->assertSame(18, $preview['affected_count']);
        $this->assertSame($expected, $ids);
        $this->assertNotContains((int) $valid->id, $ids);

        foreach ($preview['purchases'] as $row) {
            $this->assertTrue($row['wait_days_preserved']);
            $this->assertTrue($row['roi_terms_preserved']);
            $this->assertSame(9, (int) PackageIncomeTerm::query()
                ->where('package_purchase_id', $row['purchase_id'])
                ->value('wait_days'));
            if ($row['package_code'] === 'DST-ROI-002') {
                $this->assertSame('0.2400', $row['proposed_commission_pool']);
            } else {
                $this->assertSame('2.4000', $row['proposed_commission_pool']);
            }
            $this->assertSame(400, $row['proposed_commission_days']);
            $storedFirst = PackageIncomeTerm::query()->where('package_purchase_id', $row['purchase_id'])->value('first_accrual_date');
            $storedFirst = $storedFirst instanceof \DateTimeInterface
                ? $storedFirst->format('Y-m-d')
                : (string) $storedFirst;
            $this->assertSame($storedFirst, $row['first_accrual_date']);
        }

        $this->assertSame(0, PackageLevelIncomeEntitlementCorrection::query()->count());
        $this->assertSame('0.2400', bcadd((string) $validTerm->fresh()->commission_base, '0', 4));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.level_income_entitlement_correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.level_income_missed_posting_authorized'));
        unset($admin);
    }

    public function test_wait_exact_amounts_rollback_duplicate_and_wallet_reconciliation(): void
    {
        config([
            'deltasupport.client_chart_plan.level_income_entitlement_correction_authorized' => true,
            'deltasupport.client_chart_plan.level_income_missed_posting_authorized' => true,
        ]);
        [$admin, $sponsor, $buyer, $purchase] = $this->seedBrokenGoldPurchase('2026-11-20 10:00:00');
        $term = PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->firstOrFail();
        $firstAccrual = $term->first_accrual_date instanceof \DateTimeInterface
            ? $term->first_accrual_date->format('Y-m-d')
            : substr((string) $term->first_accrual_date, 0, 10);
        $this->assertSame('2026-11-29', $firstAccrual);
        $this->assertSame(9, (int) $term->wait_days);

        $preview = app(ClientChartLevelIncomePurchaseRemediation::class)->preview('2026-12-01');
        $row = $preview['purchases'][0];
        $this->assertSame(['2026-11-29', '2026-11-30', '2026-12-01'], $row['missed_dates']);
        $this->assertSame('0.0600', $row['missed_days'][0]['beneficiaries'][0]['amount']);
        $this->assertSame('0.1800', $row['expected_commission_total_if_posted']);

        // Transaction rollback on audit failure leaves no overlay and no wallet change.
        AdminActivityLog::creating(function (): void {
            throw new \RuntimeException('forced entitlement audit failure');
        });
        try {
            app(ClientChartLevelIncomePurchaseRemediation::class)->applyEntitlementCorrections(
                $admin,
                ClientChartLevelIncomePurchaseRemediation::ENTITLEMENT_CONFIRM
            );
            $this->fail('Audit failure must roll back entitlement overlays.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('forced entitlement audit failure', $exception->getMessage());
        }
        AdminActivityLog::flushEventListeners();
        $this->assertSame(0, PackageLevelIncomeEntitlementCorrection::query()->count());
        $this->assertSame('0.0000', $sponsor->fresh()->working_wallet_amount);

        $service = app(ClientChartLevelIncomePurchaseRemediation::class);
        $service->applyEntitlementCorrections($admin, ClientChartLevelIncomePurchaseRemediation::ENTITLEMENT_CONFIRM);
        $posted = $service->postMissedIncome($admin, ClientChartLevelIncomePurchaseRemediation::POSTING_CONFIRM, '2026-12-01');
        $again = $service->postMissedIncome($admin, ClientChartLevelIncomePurchaseRemediation::POSTING_CONFIRM, '2026-12-01');

        $this->assertSame('0.1800', $posted['total_credited']);
        $this->assertSame(3, $posted['posted_lines']);
        $this->assertSame(0, $again['posted_lines']);
        $this->assertSame('0.1800', $sponsor->fresh()->working_wallet_amount);
        $this->assertSame('0.0000', $sponsor->fresh()->roi_wallet_amount);
        $this->assertSame('0.0000', $buyer->fresh()->working_wallet_amount);

        $ledgerCredits = WalletLedgerEntry::query()
            ->where('member_id', $sponsor->member_id)
            ->where('direction', 'credit')
            ->where('wallet', 'working')
            ->sum('amount');
        $this->assertSame('0.1800', bcadd((string) $ledgerCredits, '0', 4));
        $this->assertSame(
            3,
            PackageLevelAccrual::query()->where('package_purchase_id', $purchase->id)->where('status', 'accrued')->count()
        );

        // Gates remain configurable; production defaults stay false when env unset.
        config([
            'deltasupport.client_chart_plan.level_income_entitlement_correction_authorized' => false,
            'deltasupport.client_chart_plan.level_income_missed_posting_authorized' => false,
        ]);
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.level_income_entitlement_correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.level_income_missed_posting_authorized'));
    }

    public function test_silver_and_ineligible_packages_are_not_remediated(): void
    {
        config(['deltasupport.client_chart_plan.level_income_entitlement_correction_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->member('ST666666', 'ST666666');
        $silver = Package::query()->create([
            'code' => 'DST-TOUR-001',
            'name' => 'SILVER',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => false,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'sort_order' => 1,
        ]);
        $plan = PackagePlanVersion::query()->create([
            'package_id' => $silver->id,
            'version_number' => 1,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => '0.1111',
            'roi_days' => 900,
            'commission_pool' => null,
            'commission_days' => null,
            'wait_days' => 9,
            'accrual_authority' => true,
            'level_commission_eligible' => false,
            'published_at' => now(),
        ]);
        $silver->forceFill(['active_plan_version_id' => $plan->id])->save();
        $this->member('STSIL001');
        PackagePurchase::query()->create([
            'reference' => 'PUR-SILVER',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STSIL001',
            'package_id' => $silver->id,
            'package_plan_version_id' => $plan->id,
            'package_code' => 'DST-TOUR-001',
            'package_name' => 'SILVER',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-SILVER',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-20 10:00:00',
            'reviewed_at' => '2026-11-20 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        $preview = app(ClientChartLevelIncomePurchaseRemediation::class)->preview('2026-12-01');
        $this->assertSame(0, $preview['affected_count']);

        try {
            app(ClientChartLevelIncomePurchaseRemediation::class)->applyEntitlementCorrections(
                $admin,
                ClientChartLevelIncomePurchaseRemediation::ENTITLEMENT_CONFIRM
            );
            $this->fail('Silver must not create entitlement overlays.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('No verified missing', $exception->getMessage());
        }
        $this->assertSame(0, PackageLevelIncomeEntitlementCorrection::query()->count());
    }

    /**
     * @return array{0: User, 1: Member, 2: Member, 3: PackagePurchase}
     */
    private function seedBrokenGoldPurchase(string $reviewedAt): array
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->member('ST666666', 'ST666666');
        $sponsor = $this->member('STSPREM01', 'ST666666');
        // Qualifying purchase so Level 1 unlocks for the sponsor.
        $this->seedPackageAndPurchase($sponsor->member_id, 'DST-ROI-002', '2026-10-01 10:00:00', 'SP-QUAL', true);
        $buyer = $this->member('STBUYREM1', $sponsor->member_id);
        $purchase = $this->seedPackageAndPurchase($buyer->member_id, 'DST-ROI-002', $reviewedAt, 'BROKEN-G', false);

        return [$admin, $sponsor, $buyer, $purchase];
    }

    private function seedPackageAndPurchase(
        string $memberId,
        string $code,
        string $reviewedAt,
        string $ref,
        bool $withCommission
    ): PackagePurchase {
        $chart = PackageExactReturn::chartRowForCode($code);
        $package = Package::query()->firstOrCreate(
            ['code' => $code],
            [
                'name' => strtoupper((string) $chart['name']),
                'price_usd' => $chart['price'],
                'denomination' => 'USDT',
                'package_type' => Package::TYPE_TOUR_ROI,
                'roi_eligible' => true,
                'level_commission_eligible' => true,
                'is_active' => true,
                'income_source' => Package::INCOME_SOURCE_DATABASE,
                'sort_order' => 1,
            ]
        );
        $nextVersion = ((int) PackagePlanVersion::query()->where('package_id', $package->id)->max('version_number')) + 1;
        $plan = PackagePlanVersion::query()->create([
            'package_id' => $package->id,
            'version_number' => max(1, $nextVersion),
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'has_daily_roi' => true,
            'roi_daily' => $chart['roi_daily'],
            'roi_days' => $chart['days'],
            'commission_pool' => $withCommission ? $chart['commission_pool'] : null,
            'commission_days' => $withCommission ? $chart['commission_days'] : null,
            'wait_days' => 9,
            'accrual_authority' => true,
            'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
            'published_at' => now(),
        ]);
        $package->forceFill([
            'active_plan_version_id' => $plan->id,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'level_commission_eligible' => true,
        ])->save();

        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-'.$ref,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $memberId,
            'package_id' => $package->id,
            'package_plan_version_id' => $plan->id,
            'package_code' => $code,
            'package_name' => $package->name,
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => $package->price_usd,
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-'.$ref,
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => $reviewedAt,
            'reviewed_at' => $reviewedAt,
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);

        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $purchase->id,
            'package_plan_version_id' => $plan->id,
            'reference' => 'PIT-'.$ref,
            'income_eligible' => true,
            'monthly_amount' => $chart['roi_daily'],
            'duration_months' => $chart['days'],
            'commission_base' => $withCommission ? $chart['commission_pool'] : null,
            'commission_days' => $withCommission ? $chart['commission_days'] : null,
            'wait_days' => 9,
            'first_accrual_date' => date('Y-m-d', strtotime($reviewedAt.' +9 days')),
            'snapshotted_at' => $reviewedAt,
        ]);

        return $purchase->fresh();
    }

    private function member(string $memberId, ?string $sponsorId = 'ST666666'): Member
    {
        return Member::query()->firstOrCreate(
            ['member_id' => $memberId],
            [
                'sponsor_id' => $sponsorId,
                'sponsor_name' => $sponsorId ? 'Sponsor' : null,
                'member_name' => 'Member '.$memberId,
                'mobile_no' => substr(preg_replace('/\D/', '', $memberId).'0000000000', 0, 10),
                'email' => strtolower($memberId).'@liremed.test',
                'status' => 'active',
                'password' => bcrypt('password'),
                'roi_wallet_amount' => '0.0000',
                'working_wallet_amount' => '0.0000',
                'activation_wallet_amount' => '0.0000',
            ]
        );
    }
}
