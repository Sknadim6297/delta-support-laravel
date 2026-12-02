<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\FinancialControl;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeActivation;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PackageRoiEntitlementCorrection;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\PackageIncomeAccrual;
use App\Services\PackageIncomePolicy;
use App\Services\PremiumThousandRoiProspectiveCorrection;
use App\Support\PackageExactReturn;
use App\Support\WalletLedgerDirection;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PremiumThousandRoiProspectiveCorrectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_gate_defaults_false_and_preview_is_read_only(): void
    {
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized'));
        $this->seedCohort();

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $overlayBefore = PackageRoiEntitlementCorrection::query()->count();
        $preview = app(PremiumThousandRoiProspectiveCorrection::class)->preview('2026-12-02');

        $this->assertFalse($preview['mutates']);
        $this->assertFalse($preview['authorized']);
        $this->assertSame('9.9999', $preview['combined_daily_roi_from_effective']);
        $this->assertFalse($preview['activation_blocked']);
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame($overlayBefore, PackageRoiEntitlementCorrection::query()->count());
    }

    public function test_apply_is_gated_idempotent_and_effective_dated(): void
    {
        $this->seedCohort();
        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(PremiumThousandRoiProspectiveCorrection::class);
        $policy = app(PackageIncomePolicy::class);

        try {
            $service->apply($admin, PremiumThousandRoiProspectiveCorrection::CONFIRM);
            $this->fail('Must stay gated.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not authorized', $e->getMessage());
        }

        config(['deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized' => true]);
        $first = $service->apply($admin, PremiumThousandRoiProspectiveCorrection::CONFIRM);
        $second = $service->apply($admin, PremiumThousandRoiProspectiveCorrection::CONFIRM);

        $this->assertSame([8, 12, 25], $first['created']);
        $this->assertSame([8, 12, 25], $second['skipped']);
        $this->assertSame(3, PackageRoiEntitlementCorrection::query()->where('basis', PremiumThousandRoiProspectiveCorrection::BASIS)->count());
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', PremiumThousandRoiProspectiveCorrection::AUDIT_ACTION)
            ->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());

        foreach ([8, 12, 25] as $id) {
            $purchase = PackagePurchase::query()->findOrFail($id);
            $before = $policy->definitionForPurchase($purchase, '2026-12-02');
            $after = $policy->definitionForPurchase($purchase, '2026-12-03');
            $this->assertSame('2.5000', $before['roi_daily']);
            $this->assertSame('legacy_config', $before['source']);
            $this->assertSame('2.4000', $before['commission_pool']);
            $this->assertSame(400, $before['commission_days']);
            $this->assertSame('3.3333', $after['roi_daily']);
            $this->assertTrue($after['roi_entitlement_corrected']);
            $this->assertSame('2.4000', $after['commission_pool']);
            $this->assertSame(400, $after['commission_days']);
            $this->assertSame(1000, $after['roi_days']);
            $this->assertArrayNotHasKey('total_return_cap', $after);
            $this->assertSame('DST-TOUR-003', $purchase->package_code);
        }
    }

    public function test_december_second_history_stays_and_dec_3_to_5_plan_at_33333(): void
    {
        $this->seedCohort();
        $this->armTourPosting();
        config(['deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        app(PremiumThousandRoiProspectiveCorrection::class)->apply($admin, PremiumThousandRoiProspectiveCorrection::CONFIRM);

        foreach ([8, 12] as $id) {
            $this->assertSame('2.5000', (string) PackageRoiAccrual::query()
                ->where('package_purchase_id', $id)
                ->whereDate('business_date', '2026-12-02')
                ->value('amount'));
        }

        $policy = app(PackageIncomePolicy::class);
        foreach (['2026-12-03', '2026-12-04', '2026-12-05'] as $date) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse($date.' 00:30:00', 'Asia/Kolkata'));
            foreach ([8, 12, 25] as $id) {
                $purchase = PackagePurchase::query()->findOrFail($id);
                $definition = $policy->definitionForPurchase($purchase, $date);
                $this->assertSame('3.3333', $definition['roi_daily'], 'purchase '.$id.' on '.$date);
                $first = app(\App\Services\PackageIncomeActivationGate::class)
                    ->originalFirstAccrualDate($purchase, $policy);
                $amount = PackageExactReturn::amountForBusinessDate(
                    $definition,
                    CarbonImmutable::parse($date, 'Asia/Kolkata')->startOfDay(),
                    $first,
                    '0.0000'
                );
                $this->assertSame('3.3333', $amount);
            }

            $plan = $this->planForDate($date);
            $byPurchase = collect($plan['roi'])
                ->filter(fn ($row) => in_array((int) $row['purchase_id'], [8, 12, 25], true))
                ->values();
            $this->assertCount(3, $byPurchase, json_encode($plan));
            foreach ($byPurchase as $row) {
                $this->assertSame('3.3333', $row['amount']);
            }
        }
        CarbonImmutable::setTestNow();
    }

    public function test_rejects_uncorrected_vip_package_id_mismatch(): void
    {
        $this->seedCohort();
        $vip = Package::query()->where('code', 'DST-TOUR-004')->firstOrFail();
        DB::table('package_purchases')->where('id', 8)->update(['package_id' => $vip->id]);

        $preview = app(PremiumThousandRoiProspectiveCorrection::class)->preview('2026-12-02');
        $row = collect($preview['rows'])->firstWhere('purchase_id', 8);
        $this->assertFalse($row['eligible']);
        $this->assertTrue($preview['activation_blocked']);
    }

    public function test_overlay_persists_after_authorization_gate_disabled(): void
    {
        $this->seedCohort();
        config(['deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized' => true]);
        app(PremiumThousandRoiProspectiveCorrection::class)->apply(
            User::factory()->create(['is_admin' => true]),
            PremiumThousandRoiProspectiveCorrection::CONFIRM
        );
        config(['deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized' => false]);

        $policy = app(PackageIncomePolicy::class);
        $purchase = PackagePurchase::query()->findOrFail(8);
        $this->assertSame('2.5000', $policy->definitionForPurchase($purchase, '2026-12-02')['roi_daily']);
        $this->assertSame('3.3333', $policy->definitionForPurchase($purchase, '2026-12-03')['roi_daily']);
        $this->assertSame('3.3333', $policy->definitionForPurchase($purchase, '2027-06-01')['roi_daily']);
        $this->assertSame(3, PackageRoiEntitlementCorrection::query()->where('basis', PremiumThousandRoiProspectiveCorrection::BASIS)->count());
    }

    public function test_existing_immediate_roi_corrections_still_apply_without_effective_from(): void
    {
        $this->seedCohort();
        $vip = $this->seedVipControlPurchase();
        $policy = app(PackageIncomePolicy::class);

        $this->assertSame('3.3333', $policy->definitionForPurchase($vip, '2026-12-02')['roi_daily']);
        $this->assertSame('3.3333', $policy->definitionForPurchase($vip, '2026-12-03')['roi_daily']);
        $this->assertTrue($policy->definitionForPurchase($vip, '2026-12-02')['roi_entitlement_corrected']);
    }

    public function test_concurrent_apply_lock_blocks_second_owner(): void
    {
        $this->seedCohort();
        config(['deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $lock = \Illuminate\Support\Facades\Cache::lock(PremiumThousandRoiProspectiveCorrection::LOCK_KEY, 30);
        $this->assertTrue($lock->get());
        try {
            app(PremiumThousandRoiProspectiveCorrection::class)->apply($admin, PremiumThousandRoiProspectiveCorrection::CONFIRM);
            $this->fail('Second owner must be blocked.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('lock is held', $e->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertSame(0, PackageRoiEntitlementCorrection::query()->where('basis', PremiumThousandRoiProspectiveCorrection::BASIS)->count());
    }

    public function test_other_purchases_and_duplicate_accrual_guards_remain(): void
    {
        $this->seedCohort();
        $this->armTourPosting();
        $vip = $this->seedVipControlPurchase();
        $gold = $this->seedGoldControlPurchase();

        config(['deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized' => true]);
        app(PremiumThousandRoiProspectiveCorrection::class)->apply(
            User::factory()->create(['is_admin' => true]),
            PremiumThousandRoiProspectiveCorrection::CONFIRM
        );

        $policy = app(PackageIncomePolicy::class);
        $this->assertSame('3.3333', $policy->definitionForPurchase($vip, '2026-12-03')['roi_daily']);
        $this->assertSame('0.2500', $policy->definitionForPurchase($gold, '2026-12-03')['roi_daily']);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 00:30:00', 'Asia/Kolkata'));
        $accrual = app(PackageIncomeAccrual::class);
        $first = $accrual->runControlled('2026-12-03', false);
        $second = $accrual->runControlled('2026-12-03', false);
        $this->assertGreaterThanOrEqual(3, (int) ($first['roi_records'] ?? 0));
        $this->assertSame(0, (int) ($second['roi_records'] ?? -1));

        foreach ([8, 12, 25] as $id) {
            $this->assertSame(1, PackageRoiAccrual::query()
                ->where('package_purchase_id', $id)
                ->whereDate('business_date', '2026-12-03')
                ->count());
            $this->assertSame('3.3333', (string) PackageRoiAccrual::query()
                ->where('package_purchase_id', $id)
                ->whereDate('business_date', '2026-12-03')
                ->value('amount'));
            $ref = 'PROI-'.$id.'-20261203';
            $this->assertSame(1, WalletLedgerEntry::query()->where('reference', $ref)->count());
            $this->assertSame('working', WalletLedgerEntry::query()->where('reference', $ref)->value('wallet'));
        }
        CarbonImmutable::setTestNow();
    }

    /**
     * @return array{roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}
     */
    private function planForDate(string $date): array
    {
        $accrual = app(PackageIncomeAccrual::class);
        $method = new \ReflectionMethod(PackageIncomeAccrual::class, 'plan');
        $method->setAccessible(true);

        return $method->invoke(
            $accrual,
            CarbonImmutable::parse($date, 'Asia/Kolkata')->startOfDay(),
            function ($query): void {
                $query->whereIn('id', [8, 12, 25]);
            }
        );
    }

    private function armTourPosting(): void
    {
        config([
            'deltasupport.package_income.enabled' => true,
            'deltasupport.package_income.tour_posting_authorized' => true,
        ]);
        $row = FinancialControl::current();
        $row->financial_automation_armed = true;
        $row->financial_emergency_stop = false;
        $row->save();
        PackageIncomeActivation::query()->updateOrCreate(
            ['package_code' => 'DST-TOUR-003'],
            [
                'activation_business_date' => '2026-11-14',
                'activated_at' => now(),
                'activated_by' => 1,
                'confirm_token' => 'test-activation',
            ]
        );
    }

    private function seedCohort(): void
    {
        $vipPkg = Package::query()->create([
            'code' => 'DST-TOUR-004',
            'package_type' => Package::TYPE_TOUR_ROI,
            'name' => 'VIP PACKAGE',
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'roi_eligible' => true,
            'level_commission_eligible' => false,
            'is_active' => true,
            'sort_order' => 1,
            'income_source' => 'database',
            'auto_roi_enabled' => true,
        ]);
        $premium = Package::query()->create([
            'code' => 'DST-TOUR-003',
            'package_type' => Package::TYPE_TOUR_ROI,
            'name' => 'PREMIUM PACKAGE',
            'price_usd' => '500.0000',
            'denomination' => 'USDT',
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'sort_order' => 2,
            'income_source' => 'legacy_config',
            'auto_roi_enabled' => true,
        ]);

        $members = [
            8 => ['ST100017', 'DELTA FORCE', '2026-11-02 12:59:03'],
            12 => ['ST100005', 'Subhash Das', '2026-11-02 13:51:32'],
            25 => ['ST100044', 'BABY PANDA BERA', '2026-11-18 05:39:46'],
        ];
        // Production-corrected identity: package_id → DST-TOUR-003 (not the old VIP mismatch).
        foreach ($members as $purchaseId => [$memberId, $name, $reviewedAt]) {
            $this->member($memberId, $name);
            DB::table('package_purchases')->insert([
                'id' => $purchaseId,
                'reference' => 'PUR-TEST-'.$purchaseId,
                'idempotency_key' => (string) Str::uuid(),
                'member_id' => $memberId,
                'package_id' => $premium->id,
                'package_code' => $premium->code,
                'package_name' => 'Delta Support 3-Year Tour Package',
                'package_type' => $premium->package_type,
                'price_usd' => '1000.0000',
                'denomination' => 'USDT',
                'network' => 'TRC20',
                'payment_reference' => 'PAY-'.$purchaseId,
                'status' => 'approved',
                'submitted_at' => $reviewedAt,
                'reviewed_at' => $reviewedAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ([8, 12] as $id) {
            PackageRoiAccrual::query()->create([
                'reference' => 'PROI-'.$id.'-20261202',
                'idempotency_key' => $id.'|2026-12-02',
                'package_purchase_id' => $id,
                'member_id' => self::EXPECTED_MEMBER($id),
                'member_name' => 'n',
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'Premium',
                'business_date' => '2026-12-02',
                'amount' => '2.5000',
                'status' => 'accrued',
            ]);
        }
    }

    private static function EXPECTED_MEMBER(int $id): string
    {
        return PremiumThousandRoiProspectiveCorrection::EXPECTED_MEMBERS[$id];
    }

    private function seedVipControlPurchase(): PackagePurchase
    {
        $member = $this->member('ST100055', 'PAPIYA PANDA');
        $package = Package::query()->where('code', 'DST-TOUR-004')->firstOrFail();
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-VIP-CTRL',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'VIP-CTRL',
            'status' => 'approved',
            'submitted_at' => '2026-11-22 18:09:29',
            'reviewed_at' => '2026-11-22 18:09:29',
        ]);
        PackageRoiEntitlementCorrection::query()->create([
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'package_code' => 'DST-TOUR-004',
            'roi_daily' => '3.3333',
            'roi_days' => 600,
            'total_return_cap' => '2000.0000',
            'final_day_amount' => '3.3533',
            'rounding_policy' => PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'display_daily' => '3.3300',
            'display_monthly' => '100.0000',
            'basis' => 'missing_roi_control',
            'idempotency_key' => 'vip-control:'.$purchase->id,
            'actor' => 'test',
            'reason' => 'Control VIP overlay',
            'effective_from' => null,
            'preserve_uncapped' => false,
        ]);

        return $purchase;
    }

    private function seedGoldControlPurchase(): PackagePurchase
    {
        $member = $this->member('ST100099', 'Gold Control');
        $package = Package::query()->firstOrCreate(['code' => 'DST-ROI-002'], [
            'package_type' => Package::TYPE_ROI,
            'name' => 'GOLD',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'sort_order' => 3,
            'income_source' => 'legacy_config',
            'auto_roi_enabled' => true,
        ]);

        return PackagePurchase::query()->create([
            'reference' => 'PUR-GOLD-CTRL',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'GOLD-CTRL',
            'status' => 'approved',
            'submitted_at' => '2026-10-01 02:00:00',
            'reviewed_at' => '2026-10-01 02:00:00',
        ]);
    }

    private function member(string $memberId, string $name): Member
    {
        return Member::query()->firstOrCreate(['member_id' => $memberId], [
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => $name,
            'mobile_no' => substr(preg_replace('/\D/', '', $memberId).'0000000000', 0, 10),
            'email' => strtolower($memberId).'@example.test',
            'status' => 'active',
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
    }
}
