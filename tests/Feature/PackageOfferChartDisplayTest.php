<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Services\PackageIncomePolicy;
use App\Services\PackageIncomeTermRecorder;
use App\Support\PackageExactReturn;
use App\Support\PackageOfferChart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PackageOfferChartDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_and_admin_screens_show_the_chart_and_keep_historical_terms(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = $this->member('STCHART1');
        $packages = [];
        foreach (PackageExactReturn::clientChart() as $index => $chart) {
            $packages[$chart['code']] = $this->chartPackage($chart, $index + 1);
        }

        $historical = PackagePurchase::query()->create([
            'reference' => 'PUR-OLD-PREMIUM',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $packages['DST-TOUR-003']->id,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'PREMIUM',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '500.0000',
            'denomination' => 'USDT',
            'duration' => '1000 days',
            'benefits' => 'Legacy premium text',
            'network' => 'TRC20',
            'payment_reference' => 'TX-OLD',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-01-01 10:00:00',
            'reviewed_at' => '2026-01-02 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $historical->id,
            'reference' => 'PIT-PUR-OLD-PREMIUM',
            'income_eligible' => true,
            'monthly_amount' => '2.5000',
            'duration_months' => 1000,
            'commission_base' => '2.4000',
            'commission_days' => 400,
            'rounding_policy' => PackageExactReturn::POLICY_FIXED_DAILY,
            'income_definition_source' => 'legacy_config',
            'snapshotted_at' => '2026-01-02 10:00:00',
        ]);

        $contract = PackageOfferChart::forPurchase($historical->fresh());
        $this->assertSame('purchased_contract', $contract['kind']);
        $this->assertSame('2.5000', $contract['daily_amount']);
        $this->assertSame(1000, $contract['days']);
        $this->assertSame('2500.0000', $contract['total_amount']);
        $this->assertFalse($contract['matches_client_chart']);

        $offer = PackageOfferChart::forPackage($packages['DST-TOUR-003']->fresh('activePlanVersion'));
        $this->assertSame('1.43', $offer['daily_amount']);
        $this->assertSame('42.85', $offer['monthly_amount']);
        $this->assertSame(700, $offer['days']);
        $this->assertSame('1000', $offer['total_amount']);
        $this->assertSame(9, $offer['wait_days']);
        $this->assertSame('2.4000', $offer['commission_pool']);
        $this->assertSame(400, $offer['commission_days']);

        $expected = [
            ['>USDT 0.11<', '>USDT 3.33<', '>900 days<', '>USDT 100<'],
            ['>USDT 0.25<', '>USDT 7.50<', '>800 days<', '>USDT 200<'],
            ['>USDT 1.43<', '>USDT 42.85<', '>700 days<', '>USDT 1000<'],
            ['>USDT 3.33<', '>USDT 100<', '>600 days<', '>USDT 2000<'],
            ['>USDT 17.54<', '>USDT 526.31<', '>570 days<', '>USDT 10000<'],
        ];

        $explore = $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.packages.explore'))
            ->assertOk();
        $dashboard = $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.dashboard'))
            ->assertOk();
        foreach ($expected as $parts) {
            foreach ($parts as $part) {
                $explore->assertSee($part, false);
                $dashboard->assertSee($part, false);
            }
        }
        $explore->assertSeeText('ROI starts 9 days after approval.');
        $dashboard->assertSeeText('Purchased contract');
        $dashboard->assertSeeText('2.5000');
        $dashboard->assertSeeText('Catalog duration text: 1000 days');

        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.packages.show', $packages['DST-TOUR-001']))
            ->assertOk()
            ->assertSeeText('0.11')
            ->assertSeeText('3.33')
            ->assertSeeText('900 days')
            ->assertSeeText('100')
            ->assertSeeText('0.1111')
            ->assertSeeText('Wallet balance');

        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.packages.mine'))
            ->assertOk()
            ->assertSeeText('Purchased contract')
            ->assertSeeText('2.5000')
            ->assertSeeText('1000 days')
            ->assertSeeText('2500.0000')
            ->assertDontSeeText('1.43');

        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.payments.show', $historical))
            ->assertOk()
            ->assertSeeText('Purchased contract')
            ->assertSeeText('2.5000');

        $this->actingAs($admin)
            ->get(route('admin.packages.index'))
            ->assertOk()
            ->assertSeeText('0.1111 USDT')
            ->assertSeeText('Display 0.11 USDT')
            ->assertSeeText('1.43')
            ->assertSeeText('42.85')
            ->assertSeeText('1000');

        $this->actingAs($admin)
            ->get(route('admin.payments.show', $historical))
            ->assertOk()
            ->assertSeeText('Purchased contract')
            ->assertSeeText('2.5000')
            ->assertDontSeeText('1.43');

        $this->actingAs($admin)
            ->get(route('admin.catalog-reports.members.show', $member->member_id))
            ->assertOk()
            ->assertSeeText('Purchased contract');
    }

    public function test_new_approval_snapshots_chart_terms_wait_and_level_income_without_rewriting_history(): void
    {
        $member = $this->member('STNEW001');
        $gold = null;
        $silver = null;
        foreach (PackageExactReturn::clientChart() as $index => $chart) {
            $package = $this->chartPackage($chart, $index + 1, nullCommission: in_array($chart['code'], ['DST-ROI-002', 'DST-TOUR-003'], true));
            if ($chart['code'] === 'DST-ROI-002') {
                $gold = $package;
            }
            if ($chart['code'] === 'DST-TOUR-001') {
                $silver = $package;
            }
        }

        $goldPurchase = $this->approve($member, $gold, '2026-12-01 10:00:00', 'NEW-G');
        $goldTerm = PackageIncomeTerm::query()->where('package_purchase_id', $goldPurchase->id)->firstOrFail();
        $this->assertSame('0.2500', bcadd((string) $goldTerm->monthly_amount, '0', 4));
        $this->assertSame(800, (int) $goldTerm->duration_months);
        $this->assertSame('200.0000', bcadd((string) $goldTerm->total_return_cap, '0', 4));
        $this->assertSame('0.2500', bcadd((string) $goldTerm->display_daily, '0', 4));
        $this->assertSame('7.5000', bcadd((string) $goldTerm->display_monthly, '0', 4));
        $this->assertSame('0.2400', bcadd((string) $goldTerm->commission_base, '0', 4));
        $this->assertSame(400, (int) $goldTerm->commission_days);
        $this->assertSame(9, (int) $goldTerm->wait_days);
        $policy = app(PackageIncomePolicy::class);
        $this->assertSame(
            $policy->approvalDate($goldPurchase)->addDays(9)->toDateString(),
            $policy->firstAccrualDate($goldPurchase->fresh())->toDateString()
        );
        $this->assertTrue($policy->levelSourceEligible($goldPurchase->fresh(), $gold->fresh()));

        $silverPurchase = $this->approve($member, $silver, '2026-12-01 10:00:00', 'NEW-S');
        $silverTerm = PackageIncomeTerm::query()->where('package_purchase_id', $silverPurchase->id)->firstOrFail();
        $this->assertNull($silverTerm->commission_base);
        $this->assertNull($silverTerm->commission_days);
        $this->assertSame(9, (int) $silverTerm->wait_days);
        $this->assertFalse($policy->levelSourceEligible($silverPurchase->fresh(), $silver->fresh()));

        $this->assertSame('0.2400', bcadd((string) $goldTerm->fresh()->commission_base, '0', 4));
    }

    private function chartPackage(array $chart, int $sort, bool $nullCommission = false): Package
    {
        $package = Package::query()->create([
            'code' => $chart['code'],
            'name' => $chart['name'],
            'price_usd' => $chart['price'],
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'duration' => $chart['code'] === 'DST-TOUR-003' ? '1000 days' : null,
            'sort_order' => $sort,
        ]);
        $plan = PackagePlanVersion::query()->create([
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
            'commission_pool' => $nullCommission ? null : $chart['commission_pool'],
            'commission_days' => $nullCommission ? null : $chart['commission_days'],
            'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
            'accrual_authority' => true,
            'published_at' => now(),
        ]);
        $package->forceFill(['active_plan_version_id' => $plan->id])->save();

        return $package->fresh('activePlanVersion');
    }

    private function approve(Member $member, Package $package, string $reviewedAt, string $ref): PackagePurchase
    {
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-'.$ref,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_plan_version_id' => $package->active_plan_version_id,
            'package_code' => $package->code,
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

    private function member(string $memberId): Member
    {
        return Member::query()->create([
            'member_id' => $memberId,
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Member '.$memberId,
            'mobile_no' => '9000000001',
            'email' => strtolower($memberId).'@example.test',
            'status' => 'active',
            'password' => bcrypt('password'),
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
    }
}
