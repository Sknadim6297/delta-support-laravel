<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageRoiAccrual;
use App\Models\PackageRoiDayAdjustment;
use App\Models\User;
use App\Services\FinancialHistoryQuery;
use App\Services\MemberPreviewGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RoiHistoryDayAdjustmentDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_roi_history_shows_effective_amount_including_posted_day_adjustment(): void
    {
        $this->seedMemberRoiTimeline();

        $member = Member::query()->where('member_id', 'STDISP044')->firstOrFail();
        $query = app(FinancialHistoryQuery::class);

        $this->assertSame('13.3333', $query->roiTotal($member->member_id));

        $rows = collect($query->roi($member->member_id, '', 20)->items())
            ->keyBy(fn ($row) => substr((string) $row->roi_date, 0, 10));

        $this->assertSame('3.3333', bcadd((string) $rows['2026-12-02']->income_amount, '0', 4));
        $this->assertSame('2.5000', bcadd((string) $rows['2026-12-01']->income_amount, '0', 4));
        $this->assertSame('2.5000', bcadd((string) $rows['2026-11-28']->income_amount, '0', 4));
        $this->assertCount(5, $rows);

        // Stored accrual stays 2.5000; only the display query folds the adjustment.
        $this->assertSame('2.5000', (string) PackageRoiAccrual::query()
            ->where('member_id', $member->member_id)
            ->whereDate('business_date', '2026-12-02')
            ->value('amount'));
        $this->assertSame(1, PackageRoiDayAdjustment::query()
            ->where('member_id', $member->member_id)
            ->whereDate('business_date', '2026-12-02')
            ->count());
    }

    public function test_member_login_and_admin_preview_both_show_effective_dec2_amount(): void
    {
        $this->seedMemberRoiTimeline();
        $member = Member::query()->where('member_id', 'STDISP044')->firstOrFail();
        $admin = User::factory()->create(['is_admin' => true]);
        $cookieName = app(MemberPreviewGuard::class)->cookieName();

        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.income.roi'))
            ->assertOk()
            ->assertSeeText('USDT 3.3333')
            ->assertSeeText('USDT 2.5000')
            ->assertSeeText('USDT 13.3333')
            ->assertDontSeeText('USDT 0.8333');

        $start = $this->actingAs($admin)
            ->post(route('admin.members.impersonate', $member))
            ->assertRedirect(route('member.dashboard'));
        $plain = $start->getCookie($cookieName)?->getValue();
        $this->assertNotNull($plain);

        $this->withCookie($cookieName, $plain)
            ->get(route('member.income.roi'))
            ->assertOk()
            ->assertSeeText('Admin Preview Mode')
            ->assertSeeText('USDT 3.3333')
            ->assertSeeText('USDT 13.3333')
            ->assertDontSeeText('USDT 0.8333');
    }

    public function test_authorization_gates_remain_disabled(): void
    {
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized'));
    }

    private function seedMemberRoiTimeline(): void
    {
        $package = Package::query()->create([
            'code' => 'DST-TOUR-003',
            'package_type' => Package::TYPE_TOUR_ROI,
            'name' => 'PREMIUM PACKAGE',
            'price_usd' => '500.0000',
            'denomination' => 'USDT',
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'sort_order' => 1,
            'income_source' => 'legacy_config',
            'auto_roi_enabled' => true,
        ]);

        $member = Member::query()->create([
            'member_id' => 'STDISP044',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Display Fixture Member',
            'mobile_no' => '9000000044',
            'email' => 'stdisp044@example.test',
            'status' => 'active',
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '13.3333',
            'activation_wallet_amount' => '0.0000',
        ]);

        $purchaseId = DB::table('package_purchases')->insertGetId([
            'reference' => 'PUR-DISP-044',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'Premium',
            'package_type' => $package->package_type,
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'PAY-DISP-044',
            'status' => 'approved',
            'submitted_at' => '2026-11-02 12:00:00',
            'reviewed_at' => '2026-11-02 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dates = [
            '2026-11-28' => '2.5000',
            '2026-11-29' => '2.5000',
            '2026-11-30' => '2.5000',
            '2026-12-01' => '2.5000',
            '2026-12-02' => '2.5000',
        ];

        foreach ($dates as $date => $amount) {
            $ymd = str_replace('-', '', $date);
            PackageRoiAccrual::query()->create([
                'reference' => 'PROI-'.$purchaseId.'-'.$ymd,
                'idempotency_key' => $purchaseId.'|'.$date,
                'package_purchase_id' => $purchaseId,
                'member_id' => $member->member_id,
                'member_name' => $member->member_name,
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'Premium',
                'business_date' => $date,
                'amount' => $amount,
                'status' => 'accrued',
            ]);
        }

        PackageRoiDayAdjustment::query()->create([
            'package_purchase_id' => $purchaseId,
            'member_id' => $member->member_id,
            'business_date' => '2026-12-02',
            'base_amount' => '2.5000',
            'adjustment_amount' => '0.8333',
            'effective_total' => '3.3333',
            'reference' => 'PROI-ADJ-'.$purchaseId.'-20261202',
            'idempotency_key' => $purchaseId.'|2026-12-02|dec2-diff',
            'basis' => 'premium_1000_dec2_difference',
            'status' => 'accrued',
            'credited_wallet' => 'working',
            'actor' => 'test',
            'reason' => 'display regression fixture',
        ]);
    }
}
