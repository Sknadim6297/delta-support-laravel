<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\AssociateCommissionStructure;
use App\Services\ClientChartPlanActivation;
use App\Services\OriginalTourPlanComparison;
use App\Services\PackageIncomePolicy;
use App\Services\PackagePurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeltaShareTenPackageTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_creates_tour_only_delta_share_10_without_roi_or_associate_mapping(): void
    {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_150000_add_delta_share_10_package.php',
            '--force' => true,
        ]);

        $package = Package::query()->where('code', 'DST-RY-007')->firstOrFail();
        $this->assertSame('Delta Share $10 Package', $package->name);
        $this->assertSame('10.0000', (string) $package->price_usd);
        $this->assertSame(Package::TYPE_TOUR, $package->package_type);
        $this->assertSame('USDT', $package->denomination);
        $this->assertTrue((bool) $package->is_active);
        $this->assertTrue((bool) $package->purchase_available);
        $this->assertFalse((bool) $package->roi_eligible);
        $this->assertFalse((bool) $package->auto_roi_enabled);
        $this->assertFalse((bool) $package->level_commission_eligible);
        $this->assertSame(3, (int) $package->validity_duration);
        $this->assertSame('years', $package->validity_unit);
        $this->assertSame('3 years', $package->duration);
        $this->assertNotNull($package->active_plan_version_id);
        $this->assertFalse((bool) $package->activePlanVersion?->has_daily_roi);
        $this->assertFalse((bool) $package->activePlanVersion?->accrual_authority);

        $this->assertNull(app(PackageIncomePolicy::class)->definition('DST-RY-007'));
        $this->assertNull(app(AssociateCommissionStructure::class)->resolveTierForPackageCode('DST-RY-007'));
        $this->assertContains('DST-RY-007', ClientChartPlanActivation::EXCLUDED_CODES);

        $chart = collect(app(OriginalTourPlanComparison::class)->preview()['packages'])->keyBy('tier');
        $this->assertSame('DST-RY-007', $chart['DELTA_SHARE_10']['proposed_package_code']);
        $this->assertSame('10.0000', $chart['DELTA_SHARE_10']['existing_usdt_price']);
        $this->assertSame('1050', $chart['DELTA_SHARE_10']['original_inr_price']);
        $this->assertFalse($chart['DELTA_SHARE_10']['has_daily_roi']);
        $this->assertFalse($chart['DELTA_SHARE_10']['has_monthly_roi']);
        $this->assertSame('30.0000', config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_total_return_usdt'));
        $this->assertSame('10.0000', config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_associate_commission_total_usdt'));
        $this->assertSame(400, (int) config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_associate_commission_days'));
        $this->assertSame(1110, (int) config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_max_days'));

        $this->assertFalse((bool) config('deltasupport.associate_commission.posting_enabled'));
        $this->assertFalse((bool) config('deltasupport.associate_commission.snapshot_on_approval'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized'));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, PackageRoiAccrual::query()->count());
    }

    public function test_member_can_list_purchase_and_admin_can_approve_without_roi_or_associate_posting(): void
    {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_150000_add_delta_share_10_package.php',
            '--force' => true,
        ]);

        $package = Package::query()->where('code', 'DST-RY-007')->firstOrFail();
        $existingShare = Package::query()->create([
            'code' => 'DST-RY-006',
            'name' => 'DELTA SHARE',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR,
            'roi_eligible' => false,
            'level_commission_eligible' => false,
            'auto_roi_enabled' => false,
            'is_active' => true,
            'sort_order' => 6,
        ]);

        PaymentSetting::current()->update([
            'currency_label' => 'USDT',
            'network' => 'Admin selected network',
            'receiving_address' => 'delta-support-public-address',
            'qr_image_path' => 'payment-qr/example.webp',
            'instructions' => PaymentSetting::USDT_INSTRUCTION,
            'is_enabled' => true,
        ]);

        $member = Member::query()->create([
            'member_id' => 'STSHARE010',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Share Ten Buyer',
            'mobile_no' => '9000000010',
            'email' => 'share10@example.test',
            'status' => 'active',
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.packages.explore'))
            ->assertOk()
            ->assertSeeText('Delta Share $10 Package')
            ->assertSeeText('DST-RY-007')
            ->assertSeeText('USDT 10.0000')
            ->assertSeeText('₹1,050')
            ->assertSeeText('3 years');

        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.packages.show', $package))
            ->assertOk()
            ->assertSeeText('Delta Share $10 Package')
            ->assertSeeText('Purchase')
            ->assertSeeText('₹1,050')
            ->assertDontSeeText('Payment Currently Unavailable');

        $key = (string) Str::uuid();
        $this->withSession(['member_context_id' => $member->member_id])
            ->post(route('member.packages.purchase', $package), [
                'payment_reference' => 'SHARE10TX001',
                'idempotency_key' => $key,
            ])->assertRedirect();

        $this->withSession(['member_context_id' => $member->member_id])
            ->post(route('member.packages.purchase', $package), [
                'payment_reference' => 'SHARE10TX002',
                'idempotency_key' => (string) Str::uuid(),
            ])->assertRedirect();

        $this->assertSame(2, PackagePurchase::query()->where('package_id', $package->id)->count());

        $first = PackagePurchase::query()->where('payment_reference', 'SHARE10TX001')->firstOrFail();
        $this->assertSame(PackagePurchase::PENDING, $first->status);
        $this->assertSame('DST-RY-007', $first->package_code);
        $this->assertSame('10.0000', (string) $first->price_usd);

        app(PackagePurchaseService::class)->approve($first, $admin);

        $first->refresh();
        $this->assertSame(PackagePurchase::APPROVED, $first->status);
        $this->assertSame(1, Invoice::query()->where('package_purchase_id', $first->id)->count());
        $this->assertSame(3, (int) $first->validity_duration);
        $this->assertSame('years', $first->validity_unit);

        $this->assertSame(0, PackageRoiAccrual::query()->count());
        $this->assertNull(app(AssociateCommissionStructure::class)->resolveTierForPackageCode('DST-RY-007'));
        $this->assertFalse((bool) config('deltasupport.associate_commission.posting_enabled'));

        $existingShare->refresh();
        $this->assertSame('50.0000', (string) $existingShare->price_usd);
        $this->assertSame('DELTA SHARE', $existingShare->name);
        $this->assertFalse((bool) $existingShare->roi_eligible);
        $this->assertSame(0, WalletLedgerEntry::query()->where('reference', 'like', 'PROI-%')->count());
    }

    public function test_admin_package_management_keeps_share_10_tour_only(): void
    {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_150000_add_delta_share_10_package.php',
            '--force' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $package = Package::query()->where('code', 'DST-RY-007')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.packages.index'))
            ->assertOk()
            ->assertSeeText('Delta Share $10 Package')
            ->assertSeeText('DST-RY-007');

        $this->actingAs($admin)
            ->get(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertSeeText('Tour Only packages have no Daily ROI')
            ->assertSeeText('Auto ROI is disabled for this package type');

        $this->actingAs($admin)->put(route('admin.packages.update', $package), [
            'code' => 'DST-RY-007',
            'name' => 'Delta Share $10 Package',
            'package_type' => Package::TYPE_TOUR,
            'price_usd' => '10.0000',
            'sort_order' => 7,
            'is_active' => '1',
            'validity_duration' => '3',
            'validity_unit' => 'years',
        ])->assertRedirect(route('admin.packages.edit', $package));

        $fresh = $package->fresh();
        $this->assertFalse((bool) $fresh->roi_eligible);
        $this->assertFalse((bool) $fresh->auto_roi_enabled);
        $this->assertFalse((bool) $fresh->level_commission_eligible);
        $this->assertNull(app(PackageIncomePolicy::class)->definition('DST-RY-007'));
        $this->assertSame(0, WalletLedgerEntry::query()->count());
    }
}
