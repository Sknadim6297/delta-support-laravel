<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Services\PackageSalesAggregation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PackageSalesAggregationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_thousand_price_counts_seven_approved_sales_and_seven_thousand_amount(): void
    {
        $vip = $this->package('DST-TOUR-004', 'VIP PACKAGE', '1000.0000');
        $premium = $this->package('DST-TOUR-003', 'PREMIUM PACKAGE', '500.0000');
        $this->package('DST-TOUR-001', 'SILVER PACKAGE', '50.0000');
        $this->package('DST-RY-006', 'DELTA SHARE', '50.0000');

        $members = [
            'ST100005', 'ST100017', 'ST100044', 'ST100055', 'ST100062', 'ST100058', 'ST100063',
        ];
        // Three historical Premium-coded $1000 rows with VIP package_id drift + four VIP rows.
        foreach (array_slice($members, 0, 3) as $i => $memberId) {
            $this->purchase($memberId, $vip->id, 'DST-TOUR-003', 'Delta Support 3-Year Tour Package', '1000.0000', PackagePurchase::APPROVED, $i);
        }
        foreach (array_slice($members, 3) as $i => $memberId) {
            $this->purchase($memberId, $vip->id, 'DST-TOUR-004', 'VIP PACKAGE', '1000.0000', PackagePurchase::APPROVED, $i + 10);
        }

        $sales = app(PackageSalesAggregation::class)->statsFor($vip->fresh());
        $this->assertSame(7, $sales['approved_quantity']);
        $this->assertSame('7000.0000', $sales['approved_amount']);
        $this->assertSame(7, $sales['total_quantity']);

        // Premium catalog price is 500 — historical $1000 Premium codes are not $500 sales.
        $premiumSales = app(PackageSalesAggregation::class)->statsFor($premium->fresh());
        $this->assertSame(0, $premiumSales['approved_quantity']);
        $this->assertSame('0.0000', $premiumSales['approved_amount']);
    }

    public function test_pending_and_rejected_follow_reporting_rules_and_same_member_repeat_counts(): void
    {
        $vip = $this->package('DST-TOUR-004', 'VIP PACKAGE', '1000.0000');
        $this->purchase('ST100100', $vip->id, $vip->code, $vip->name, '1000.0000', PackagePurchase::APPROVED, 1);
        $this->purchase('ST100100', $vip->id, $vip->code, $vip->name, '1000.0000', PackagePurchase::APPROVED, 2);
        $this->purchase('ST100100', $vip->id, $vip->code, $vip->name, '1000.0000', PackagePurchase::PENDING, 3);
        $this->purchase('ST100200', $vip->id, $vip->code, $vip->name, '1000.0000', PackagePurchase::REJECTED, 4);

        $sales = app(PackageSalesAggregation::class)->statsFor($vip->fresh());
        $this->assertSame(2, $sales['approved_quantity']);
        $this->assertSame('2000.0000', $sales['approved_amount']);
        $this->assertSame(1, $sales['pending_quantity']);
        $this->assertSame(1, $sales['rejected_quantity']);
        $this->assertSame(4, $sales['total_quantity']);
    }

    public function test_shared_catalog_price_uses_identity_not_price_pool(): void
    {
        $silver = $this->package('DST-TOUR-001', 'SILVER PACKAGE', '50.0000');
        $share = $this->package('DST-RY-006', 'DELTA SHARE', '50.0000');
        $this->purchase('ST100100', $silver->id, $silver->code, $silver->name, '50.0000', PackagePurchase::APPROVED, 1);
        $this->purchase('ST100200', $share->id, $share->code, $share->name, '50.0000', PackagePurchase::APPROVED, 2);
        $this->purchase('ST100300', $silver->id, $silver->code, $silver->name, '50.0000', PackagePurchase::APPROVED, 3);

        $silverSales = app(PackageSalesAggregation::class)->statsFor($silver->fresh());
        $shareSales = app(PackageSalesAggregation::class)->statsFor($share->fresh());
        $this->assertSame(2, $silverSales['approved_quantity']);
        $this->assertSame('100.0000', $silverSales['approved_amount']);
        $this->assertSame(1, $shareSales['approved_quantity']);
        $this->assertSame('50.0000', $shareSales['approved_amount']);
    }

    public function test_admin_package_index_shows_aggregated_thousand_sales(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $vip = $this->package('DST-TOUR-004', 'VIP PACKAGE', '1000.0000');
        $this->package('DST-TOUR-003', 'PREMIUM PACKAGE', '500.0000');
        foreach (['ST100005', 'ST100017', 'ST100044'] as $i => $memberId) {
            $this->purchase($memberId, $vip->id, 'DST-TOUR-003', 'Premium legacy', '1000.0000', PackagePurchase::APPROVED, $i);
        }
        foreach (['ST100055', 'ST100058', 'ST100062', 'ST100063'] as $i => $memberId) {
            $this->purchase($memberId, $vip->id, 'DST-TOUR-004', 'VIP PACKAGE', '1000.0000', PackagePurchase::APPROVED, $i + 10);
        }

        $this->actingAs($admin)
            ->get(route('admin.packages.index'))
            ->assertOk()
            ->assertSeeText('VIP PACKAGE')
            ->assertSeeText('7')
            ->assertSeeText('USDT 7000.0000');
    }

    public function test_date_and_package_filters_still_resolve_through_catalog_report_constraint(): void
    {
        $vip = $this->package('DST-TOUR-004', 'VIP PACKAGE', '1000.0000');
        $this->package('DST-TOUR-003', 'PREMIUM PACKAGE', '500.0000');
        $this->purchase('ST100005', $vip->id, 'DST-TOUR-003', 'Legacy', '1000.0000', PackagePurchase::APPROVED, 1, now()->subDays(10));
        $this->purchase('ST100055', $vip->id, 'DST-TOUR-004', 'VIP PACKAGE', '1000.0000', PackagePurchase::APPROVED, 2, now()->subDay());

        $query = PackagePurchase::query()->where('status', PackagePurchase::APPROVED);
        app(PackageSalesAggregation::class)->constrainFilter($query, 'DST-TOUR-004');
        $this->assertSame(2, $query->count());

        $dated = PackagePurchase::query()->where('status', PackagePurchase::APPROVED);
        app(PackageSalesAggregation::class)->constrainFilter($dated, (string) $vip->id);
        $dated->where('submitted_at', '>=', now()->subDays(2));
        $this->assertSame(1, $dated->count());
    }

    private function package(string $code, string $name, string $price): Package
    {
        return Package::query()->create([
            'code' => $code,
            'name' => $name,
            'price_usd' => $price,
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => false,
            'level_commission_eligible' => true,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 1,
        ]);
    }

    private function purchase(
        string $memberId,
        int $packageId,
        string $code,
        string $name,
        string $price,
        string $status,
        int $suffix,
        $submittedAt = null,
    ): PackagePurchase {
        Member::query()->firstOrCreate(
            ['member_id' => $memberId],
            [
                'sponsor_id' => 'ST666666',
                'sponsor_name' => 'Admin',
                'member_name' => 'Member '.$memberId,
                'mobile_no' => '900000'.str_pad((string) $suffix, 4, '0', STR_PAD_LEFT),
                'email' => strtolower($memberId).'@example.test',
                'status' => 'active',
                'roi_wallet_amount' => '0.0000',
                'working_wallet_amount' => '0.0000',
                'activation_wallet_amount' => '0.0000',
            ]
        );

        $submittedAt = $submittedAt ?? now()->subDays(max(1, $suffix));
        $payload = [
            'reference' => 'PUR-SALES-'.$suffix,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $memberId,
            'package_id' => $packageId,
            'package_code' => $code,
            'package_name' => $name,
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => $price,
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-SALES-'.$suffix,
            'status' => $status,
            'submitted_at' => $submittedAt,
            'reviewed_at' => $status === PackagePurchase::APPROVED ? $submittedAt : null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // Historical production drift rows were written before the identity guard.
        // Insert via the query builder so tests can reproduce that legacy state.
        $id = DB::table('package_purchases')->insertGetId($payload);

        return PackagePurchase::query()->findOrFail($id);
    }
}
