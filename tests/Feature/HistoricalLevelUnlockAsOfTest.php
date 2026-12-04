<?php

namespace Tests\Feature;

use App\Models\LevelIncomeRuleVersion;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Services\IndependentLevelUnlockAuditor;
use App\Services\LevelIncomeRuleAdministration;
use App\Services\LevelIncomeRuleResolver;
use App\Services\LevelIncomeUnlockGrandfathering;
use App\Services\PackageIncomeAccrual;
use App\Services\ReferralLevelEligibility;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Historical Level Income unlock must cut qualification at financial:daily schedule_time.
 * Later approvals/registrations must not inflate prior business dates (recovery-preview false positives).
 */
class HistoricalLevelUnlockAsOfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'deltasupport.package_income.timezone' => 'Asia/Kolkata',
            'deltasupport.package_income.schedule_time' => '00:10',
        ]);
    }

    public function test_future_personal_purchase_does_not_unlock_historical_levels(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Kolkata'));

        [$version, $sponsor, $sourcePurchase] = $this->authorizeOptionBSponsor(
            sponsorId: 'HAS001',
            earlyPurchaseAt: '2026-11-20 06:00:00',
            joinAt: '2026-11-21 06:00:00'
        );

        // Second personal purchase approved after Dec 2/3 schedule cuts.
        $this->purchase(
            $sponsor,
            $this->roiPackage('HAS-LATE'),
            PackagePurchase::APPROVED,
            '10.0000',
            '2026-12-04 08:00:00'
        );
        app(LevelIncomeRuleResolver::class)->clearCache();

        $eligibility = app(ReferralLevelEligibility::class);

        // Live dashboard: 1 join + 2 personal purchases → 12 levels.
        $dashboard = $eligibility->forMember($sponsor->member_id);
        $this->assertSame(12, $dashboard['unlocked_levels']);
        $this->assertSame(3, $dashboard['qualifying_direct_count']);

        // Historical accrual (source purchase context): only 1 join + 1 early purchase → 8.
        foreach (['2026-12-02', '2026-12-03'] as $day) {
            $historical = $eligibility->forMember($sponsor->member_id, $sourcePurchase, $day);
            $this->assertSame(8, $historical['unlocked_levels'], "historical unlock for {$day}");
            $this->assertSame(2, $historical['qualifying_direct_count'], "historical metric for {$day}");
            $this->assertArrayHasKey('qualification_as_of', $historical['eligibility_context']);
        }

        $auditor = app(IndependentLevelUnlockAuditor::class);
        $row = $auditor->verifyMember($sponsor->member_id, $version, '2026-12-02');
        $this->assertSame(1, $row['joining']);
        $this->assertSame(1, $row['approved_purchases']);
        $this->assertSame(8, $row['expected_level']);
        $this->assertSame(8, $row['protected_level']);
        $this->assertSame(8, $row['runtime_level']);
        $this->assertSame(12, $row['dashboard_level']);
        $this->assertTrue($row['pass']);

        Carbon::setTestNow();
    }

    public function test_future_direct_registration_does_not_unlock_historical_levels(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Kolkata'));

        [, $sponsor, $sourcePurchase] = $this->authorizeOptionBSponsor(
            sponsorId: 'HAS002',
            earlyPurchaseAt: '2026-11-20 06:00:00',
            joinAt: '2026-11-21 06:00:00'
        );

        // Extra direct registered after historical schedule cuts.
        $late = $this->member('HAS002B', $sponsor->member_id);
        $late->forceFill(['created_at' => '2026-12-03 10:00:00'])->save();
        app(LevelIncomeRuleResolver::class)->clearCache();

        $eligibility = app(ReferralLevelEligibility::class);
        $this->assertSame(12, $eligibility->forMember($sponsor->member_id)['unlocked_levels']);

        $dec2 = $eligibility->forMember($sponsor->member_id, $sourcePurchase, '2026-12-02');
        $this->assertSame(8, $dec2['unlocked_levels']);
        $this->assertSame(1, $dec2['registered_direct_count']);

        // Dec 3 00:10 cut is before 10:00 registration → still 8.
        $dec3 = $eligibility->forMember($sponsor->member_id, $sourcePurchase, '2026-12-03');
        $this->assertSame(8, $dec3['unlocked_levels']);
        $this->assertSame(1, $dec3['registered_direct_count']);

        Carbon::setTestNow();
    }

    public function test_tour_only_personal_purchase_excluded_when_flag_off(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Kolkata'));

        [$version, $sponsor, $tourPurchase] = $this->authorizeOptionBSponsor(
            sponsorId: 'HAS003',
            earlyPurchaseAt: '2026-11-20 06:00:00',
            joinAt: '2026-11-21 06:00:00',
            tourOnlyQualifies: false,
            personalPackageType: Package::TYPE_TOUR,
            skipEarlyRoiPurchase: true
        );
        unset($version);

        $eligibility = app(ReferralLevelEligibility::class);
        $historical = $eligibility->forMember($sponsor->member_id, $tourPurchase, '2026-12-02');
        $this->assertSame(0, $historical['unlocked_levels']);
        $this->assertFalse($historical['personally_activated']);

        Carbon::setTestNow();
    }

    public function test_tour_only_personal_purchase_counts_when_flag_on(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Kolkata'));

        [, $sponsor, $tourPurchase] = $this->authorizeOptionBSponsor(
            sponsorId: 'HAS003T',
            earlyPurchaseAt: '2026-11-20 06:00:00',
            joinAt: '2026-11-21 06:00:00',
            tourOnlyQualifies: true,
            personalPackageType: Package::TYPE_TOUR,
            skipEarlyRoiPurchase: true
        );

        $withTour = app(ReferralLevelEligibility::class)
            ->forMember($sponsor->member_id, $tourPurchase, '2026-12-02');
        // Activated via tour + 1 join + 1 tour purchase → metric 2 → 8.
        $this->assertTrue($withTour['personally_activated']);
        $this->assertSame(8, $withTour['unlocked_levels']);

        Carbon::setTestNow();
    }

    public function test_schedule_cutoff_excludes_same_day_approvals_after_0010(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 18:00:00', 'Asia/Kolkata'));

        [, $sponsor, $sourcePurchase] = $this->authorizeOptionBSponsor(
            sponsorId: 'HAS004',
            earlyPurchaseAt: '2026-11-20 06:00:00',
            joinAt: '2026-11-21 06:00:00'
        );

        // Approved on Dec 3 after 00:10 Asia/Kolkata — must not count for Dec 3 accrual.
        $this->purchase(
            $sponsor,
            $this->roiPackage('HAS-AFTER-CUT'),
            PackagePurchase::APPROVED,
            '10.0000',
            '2026-12-03 01:00:00'
        );
        app(LevelIncomeRuleResolver::class)->clearCache();

        $eligibility = app(ReferralLevelEligibility::class);
        $this->assertSame(12, $eligibility->forMember($sponsor->member_id)['unlocked_levels']);
        $this->assertSame(
            8,
            $eligibility->forMember($sponsor->member_id, $sourcePurchase, '2026-12-03')['unlocked_levels']
        );

        Carbon::setTestNow();
    }

    public function test_grandfather_floor_uses_legacy_as_of_not_live_legacy(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Kolkata'));

        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(LevelIncomeRuleAdministration::class);

        $sponsor = $this->member('HAS005', 'ST666666');
        // Legacy unlock = 4 via one income-eligible direct, before Option B.
        $direct = $this->member('HAS005A', $sponsor->member_id, '2026-11-10 06:00:00');
        $this->purchase($direct, $this->roiPackage('HAS-LEG-D'), PackagePurchase::APPROVED, '100.0000', '2026-11-10 07:00:00');
        $early = $this->purchase(
            $sponsor,
            $this->roiPackage('HAS-LEG-S'),
            PackagePurchase::APPROVED,
            '100.0000',
            '2026-11-10 08:00:00'
        );

        $draft = $service->cloneAsDraft(
            LevelIncomeRuleVersion::query()->where('version_code', 'proposed_activation_unlock_v1')->firstOrFail(),
            $admin
        );
        $draft->forceFill([
            'grandfather_existing_unlock' => true,
            'direct_qualification_basis' => 'combined_joining_and_purchase',
            'combined_joining_enabled' => true,
            'combined_purchase_enabled' => true,
            'combined_purchase_scope' => 'personal_approved_purchases',
            'combined_repeat_purchase_mode' => 'each_approved_purchase',
            'combined_double_credit_policy' => 'allow_sum',
            'tour_only_qualifies_for_unlock' => true,
        ])->save();
        $published = $service->publish($draft, $admin, [
            'applicability' => LevelIncomeRuleVersion::APPLICABILITY_EXISTING_PROSPECTIVE,
            'effective_from' => '2026-11-15',
        ]);
        app(LevelIncomeUnlockGrandfathering::class)->captureBaseline($published->fresh(), $admin, '2026-11-15');
        $service->authorizePosting($published->fresh(), $admin, true, null, true);
        app(LevelIncomeRuleResolver::class)->clearCache();

        // Later second personal purchase (live 12) must not raise historical Dec 2 above as-of proposed/floor.
        $this->purchase(
            $sponsor,
            $this->roiPackage('HAS-LEG-LATE'),
            PackagePurchase::APPROVED,
            '10.0000',
            '2026-12-04 08:00:00'
        );
        app(LevelIncomeRuleResolver::class)->clearCache();

        $eligibility = app(ReferralLevelEligibility::class);
        $this->assertSame(12, $eligibility->forMember($sponsor->member_id)['unlocked_levels']);

        $historical = $eligibility->forMember($sponsor->member_id, $early, '2026-12-02');
        // Proposed as-of: 1 join + 1 personal = 8; grandfather floor min(snapshot, legacy-as-of)=4 → max(8,4)=8.
        $this->assertSame(8, $historical['unlocked_levels']);
        $this->assertSame(8, $historical['raw_authorized_unlocked_levels']);

        Carbon::setTestNow();
    }

    public function test_accrual_preview_does_not_plan_levels_above_historical_unlock(): void
    {
        config(['deltasupport.package_income.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Kolkata'));

        [, $sponsor] = $this->authorizeOptionBSponsor(
            sponsorId: 'HAS006',
            earlyPurchaseAt: '2026-11-01 06:00:00',
            joinAt: '2026-11-02 06:00:00'
        );

        $this->purchase(
            $sponsor,
            $this->roiPackage('HAS-LATE6'),
            PackagePurchase::APPROVED,
            '10.0000',
            '2026-12-04 08:00:00'
        );

        // Single upline chain: buyer under sponsor; use catalog package with income terms.
        $buyer = Member::query()->where('member_id', 'HAS006A')->firstOrFail();
        $coast = Package::query()->firstOrCreate(
            ['code' => 'DEMO-COAST'],
            [
                'package_type' => Package::TYPE_TOUR_ROI,
                'name' => 'Coastal Weekend',
                'price_usd' => '100.0000',
                'denomination' => 'USDT',
                'roi_eligible' => true,
                'level_commission_eligible' => true,
                'is_active' => true,
                'sort_order' => 1,
            ]
        );
        $buyerPurchase = $this->purchase(
            $buyer,
            $coast,
            PackagePurchase::APPROVED,
            '100.0000',
            '2026-11-20 06:00:00'
        );
        app(LevelIncomeRuleResolver::class)->clearCache();

        $eligibility = app(ReferralLevelEligibility::class);
        $this->assertSame(12, $eligibility->forMember($sponsor->member_id)['unlocked_levels']);
        $this->assertSame(
            8,
            $eligibility->forMember($sponsor->member_id, $buyerPurchase, '2026-12-02')['unlocked_levels']
        );

        $preview = app(PackageIncomeAccrual::class)->preview('2026-12-02');
        $sponsorRows = collect($preview['commissions'] ?? [])
            ->filter(fn (array $row): bool => ($row['member_id'] ?? '') === $sponsor->member_id
                && (string) ($row['purchase_id'] ?? '') === (string) $buyerPurchase->id);

        // Single upline before admin root posts only level 1; unlock gate still caps at historical 8.
        $this->assertGreaterThan(0, $sponsorRows->count(), 'genuinely unpaid historical levels must still be planned');
        $maxLevel = (int) $sponsorRows->max(fn (array $row): int => (int) ($row['level'] ?? 0));
        $this->assertLessThanOrEqual(8, $maxLevel);
        $this->assertFalse(
            $sponsorRows->contains(fn (array $row): bool => (int) ($row['level'] ?? 0) > 8),
            'levels unlocked only by future purchase must not appear'
        );

        Carbon::setTestNow();
    }

    /**
     * @return array{0: LevelIncomeRuleVersion, 1: Member, 2: PackagePurchase}
     */
    private function authorizeOptionBSponsor(
        string $sponsorId,
        string $earlyPurchaseAt,
        string $joinAt,
        bool $tourOnlyQualifies = true,
        string $personalPackageType = Package::TYPE_ROI,
        bool $skipEarlyRoiPurchase = false
    ): array {
        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(LevelIncomeRuleAdministration::class);
        $draft = $service->cloneAsDraft(
            LevelIncomeRuleVersion::query()->where('version_code', 'proposed_activation_unlock_v1')->firstOrFail(),
            $admin
        );
        $draft->forceFill([
            'grandfather_existing_unlock' => true,
            'direct_qualification_basis' => 'combined_joining_and_purchase',
            'combined_joining_enabled' => true,
            'combined_purchase_enabled' => true,
            'combined_purchase_scope' => 'personal_approved_purchases',
            'combined_repeat_purchase_mode' => 'each_approved_purchase',
            'combined_double_credit_policy' => 'allow_sum',
            'tour_only_qualifies_for_unlock' => $tourOnlyQualifies,
        ])->save();

        $published = $service->publish($draft, $admin, [
            'applicability' => LevelIncomeRuleVersion::APPLICABILITY_EXISTING_PROSPECTIVE,
            'effective_from' => '2026-11-15',
        ]);
        app(LevelIncomeUnlockGrandfathering::class)->captureBaseline($published->fresh(), $admin, '2026-11-15');
        $service->authorizePosting($published->fresh(), $admin, true, null, true);
        app(LevelIncomeRuleResolver::class)->clearCache();

        $sponsor = $this->member($sponsorId, 'ST666666');
        if ($personalPackageType === Package::TYPE_TOUR) {
            $pkg = Package::query()->create([
                'code' => $sponsorId.'-TOUR',
                'package_type' => Package::TYPE_TOUR,
                'name' => 'Tour Only '.$sponsorId,
                'price_usd' => '50.0000',
                'denomination' => 'USDT',
                'roi_eligible' => false,
                'level_commission_eligible' => false,
                'is_active' => true,
                'sort_order' => 1,
            ]);
            $early = $this->purchase($sponsor, $pkg, PackagePurchase::APPROVED, '50.0000', $earlyPurchaseAt);
        } elseif (! $skipEarlyRoiPurchase) {
            $early = $this->purchase(
                $sponsor,
                $this->roiPackage($sponsorId.'-EARLY'),
                PackagePurchase::APPROVED,
                '100.0000',
                $earlyPurchaseAt
            );
        } else {
            $early = $this->purchase(
                $sponsor,
                $this->roiPackage($sponsorId.'-EARLY'),
                PackagePurchase::APPROVED,
                '100.0000',
                $earlyPurchaseAt
            );
        }
        $this->member($sponsorId.'A', $sponsor->member_id, $joinAt);

        return [$published->fresh(['bands']), $sponsor->fresh(), $early->fresh()];
    }

    private function member(string $memberId, string $sponsorId, ?string $createdAt = null): Member
    {
        $member = Member::query()->create([
            'member_id' => $memberId,
            'sponsor_id' => $sponsorId,
            'sponsor_name' => 'Sponsor',
            'member_name' => 'Member '.$memberId,
            'mobile_no' => substr(preg_replace('/\D/', '', $memberId).'0000000000', 0, 10),
            'email' => strtolower($memberId).'@example.test',
            'status' => 'active',
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
        if ($createdAt !== null) {
            $member->forceFill(['created_at' => $createdAt])->save();
        }

        return $member->fresh();
    }

    private function roiPackage(string $code): Package
    {
        return Package::query()->create([
            'code' => $code,
            'package_type' => Package::TYPE_ROI,
            'name' => 'Test '.$code,
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function purchase(
        Member $member,
        Package $package,
        string $status,
        string $price = '100.0000',
        ?string $reviewedAt = null
    ): PackagePurchase {
        $reviewedAt ??= '2026-11-01 06:00:00';

        return PackagePurchase::query()->create([
            'reference' => 'PUR-'.$member->member_id.'-'.$package->code,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => $price,
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX'.$member->member_id.$package->code,
            'status' => $status,
            'submitted_at' => $reviewedAt,
            'reviewed_at' => $status === PackagePurchase::APPROVED ? $reviewedAt : null,
        ]);
    }
}
