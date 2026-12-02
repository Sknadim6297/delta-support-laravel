<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PackageRoiDayAdjustment;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\PackageIncomePolicy;
use App\Services\PremiumThousandRoiDec2DifferenceAdjustment;
use App\Services\PremiumThousandRoiProspectiveCorrection;
use App\Services\WalletBalanceReconciliation;
use App\Services\WalletLedgerPoster;
use App\Support\WalletLedgerDirection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PremiumThousandRoiDec2DifferenceAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_gate_defaults_false_and_preview_requires_base_credit(): void
    {
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized'));
        $this->seedPurchases(withBase: false);

        $preview = app(PremiumThousandRoiDec2DifferenceAdjustment::class)->preview();
        $this->assertFalse($preview['mutates']);
        $this->assertTrue($preview['activation_blocked']);
        $this->assertSame(0, PackageRoiDayAdjustment::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference', 'like', 'PROI-ADJ-%')->count());
    }

    public function test_posts_08333_difference_idempotently_into_working_wallet(): void
    {
        $this->seedPurchases(withBase: true);
        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(PremiumThousandRoiDec2DifferenceAdjustment::class);

        try {
            $service->apply($admin, PremiumThousandRoiDec2DifferenceAdjustment::CONFIRM);
            $this->fail('Must stay gated.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not authorized', $e->getMessage());
        }

        config(['deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized' => true]);
        $first = $service->apply($admin, PremiumThousandRoiDec2DifferenceAdjustment::CONFIRM);
        $second = $service->apply($admin, PremiumThousandRoiDec2DifferenceAdjustment::CONFIRM);

        $this->assertSame([8, 12, 25], $first['posted']);
        $this->assertSame('2.4999', $first['total_credited']);
        $this->assertSame([8, 12, 25], $second['skipped']);
        $this->assertSame('0.0000', $second['total_credited']);
        $this->assertSame(3, PackageRoiDayAdjustment::query()->count());
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', PremiumThousandRoiDec2DifferenceAdjustment::AUDIT_ACTION)
            ->count());

        foreach ([8, 12, 25] as $id) {
            $this->assertSame('2.5000', (string) PackageRoiAccrual::query()
                ->where('package_purchase_id', $id)
                ->whereDate('business_date', '2026-12-02')
                ->value('amount'));
            $this->assertSame(1, PackageRoiAccrual::query()
                ->where('package_purchase_id', $id)
                ->whereDate('business_date', '2026-12-02')
                ->count());
            $this->assertSame('0.8333', (string) PackageRoiDayAdjustment::query()
                ->where('package_purchase_id', $id)
                ->value('adjustment_amount'));
            $this->assertSame('3.3333', (string) PackageRoiDayAdjustment::query()
                ->where('package_purchase_id', $id)
                ->value('effective_total'));

            $baseRef = 'PROI-'.$id.'-20261202';
            $adjRef = 'PROI-ADJ-'.$id.'-20261202';
            $this->assertSame('2.5000', (string) WalletLedgerEntry::query()->where('reference', $baseRef)->value('amount'));
            $this->assertSame('0.8333', (string) WalletLedgerEntry::query()->where('reference', $adjRef)->value('amount'));
            $this->assertSame('working', WalletLedgerEntry::query()->where('reference', $adjRef)->value('wallet'));
            $this->assertSame(1, WalletLedgerEntry::query()->where('reference', $adjRef)->count());
        }

        $member = Member::query()->where('member_id', 'ST100017')->firstOrFail();
        $this->assertSame('3.3333', (string) $member->working_wallet_amount);
        $report = app(WalletBalanceReconciliation::class)->inspect($member);
        $this->assertSame('0.0000', $report['working']['variance']);
    }

    public function test_prospective_dec3_overlay_remains_independent(): void
    {
        $this->seedPurchases(withBase: true);
        config([
            'deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized' => true,
            'deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        app(PremiumThousandRoiDec2DifferenceAdjustment::class)->apply(
            $admin,
            PremiumThousandRoiDec2DifferenceAdjustment::CONFIRM
        );
        app(PremiumThousandRoiProspectiveCorrection::class)->apply(
            $admin,
            PremiumThousandRoiProspectiveCorrection::CONFIRM
        );

        $policy = app(PackageIncomePolicy::class);
        $purchase = PackagePurchase::query()->findOrFail(8);
        $this->assertSame('2.5000', $policy->definitionForPurchase($purchase, '2026-12-02')['roi_daily']);
        $this->assertSame('3.3333', $policy->definitionForPurchase($purchase, '2026-12-03')['roi_daily']);
        $this->assertSame('0.8333', (string) PackageRoiDayAdjustment::query()->where('package_purchase_id', 8)->value('adjustment_amount'));
    }

    public function test_concurrent_lock_blocks_second_apply(): void
    {
        $this->seedPurchases(withBase: true);
        config(['deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized' => true]);
        $lock = Cache::lock(PremiumThousandRoiDec2DifferenceAdjustment::LOCK_KEY, 30);
        $this->assertTrue($lock->get());
        try {
            app(PremiumThousandRoiDec2DifferenceAdjustment::class)->apply(
                User::factory()->create(['is_admin' => true]),
                PremiumThousandRoiDec2DifferenceAdjustment::CONFIRM
            );
            $this->fail('Lock must block.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('lock is held', $e->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertSame(0, PackageRoiDayAdjustment::query()->count());
    }

    private function seedPurchases(bool $withBase): void
    {
        Package::query()->create([
            'code' => 'DST-TOUR-004',
            'package_type' => Package::TYPE_TOUR_ROI,
            'name' => 'VIP PACKAGE',
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'roi_eligible' => true,
            'level_commission_eligible' => false,
            'is_active' => true,
            'sort_order' => 1,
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

        $rows = [
            8 => ['ST100017', 'DELTA FORCE'],
            12 => ['ST100005', 'Subhash Das'],
            25 => ['ST100044', 'BABY PANDA BERA'],
        ];
        foreach ($rows as $id => [$memberId, $name]) {
            $this->member($memberId, $name);
            DB::table('package_purchases')->insert([
                'id' => $id,
                'reference' => 'PUR-'.$id,
                'idempotency_key' => (string) Str::uuid(),
                'member_id' => $memberId,
                'package_id' => $premium->id,
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'Premium',
                'package_type' => $premium->package_type,
                'price_usd' => '1000.0000',
                'denomination' => 'USDT',
                'network' => 'TRC20',
                'payment_reference' => 'PAY-'.$id,
                'status' => 'approved',
                'submitted_at' => '2026-11-02 12:00:00',
                'reviewed_at' => '2026-11-02 12:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (! $withBase) {
                continue;
            }

            PackageRoiAccrual::query()->create([
                'reference' => 'PROI-'.$id.'-20261202',
                'idempotency_key' => $id.'|2026-12-02',
                'package_purchase_id' => $id,
                'member_id' => $memberId,
                'member_name' => $name,
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'Premium',
                'business_date' => '2026-12-02',
                'amount' => '2.5000',
                'status' => 'accrued',
            ]);
            if (DB::getSchemaBuilder()->hasColumn('package_roi_accruals', 'credited_wallet')) {
                DB::table('package_roi_accruals')->where('reference', 'PROI-'.$id.'-20261202')->update([
                    'credited_wallet' => 'working',
                ]);
            }
            $member = Member::query()->where('member_id', $memberId)->firstOrFail();
            $member->working_wallet_amount = '2.5000';
            $member->save();
            app(WalletLedgerPoster::class)->append(
                WalletLedgerDirection::CREDIT,
                $memberId,
                'working',
                '2.5000',
                'PROI-'.$id.'-20261202',
                'PROI-'.$id.'-20261202',
                'base roi',
                $id,
                '0.0000',
                '2.5000'
            );
        }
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
