<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeActivation;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePurchase;
use App\Models\PackagePurchasePackageIdCorrection;
use App\Models\PackageRoiAccrual;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\MemberPaymentControlService;
use App\Services\PackageIncomeAccrual;
use App\Services\PackageIncomePolicy;
use App\Services\PremiumPackageIdMismatchRemediation;
use App\Services\TourPackageIncomeActivation;
use App\Support\PackagePurchaseIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PremiumPackageIdMismatchRemediationTest extends TestCase
{
    use RefreshDatabase;

    public function test_gates_default_false_and_preview_is_read_only(): void
    {
        $this->assertFalse((bool) config('deltasupport.premium_package_id_mismatch.correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.premium_package_id_mismatch.recovery_posting_authorized'));
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);

        $preview = app(PremiumPackageIdMismatchRemediation::class)->previewCorrection();
        $recovery = app(PremiumPackageIdMismatchRemediation::class)->previewMissedLevelIncome('2026-12-02');

        $this->assertFalse($preview['mutates']);
        $this->assertFalse($preview['correction_authorized']);
        $this->assertFalse($preview['recovery_posting_authorized']);
        $this->assertFalse($recovery['credits_wallets']);
        $this->assertFalse($recovery['recovery_posting_authorized']);
        $this->assertFalse($recovery['posting_authorized']);
        $this->assertSame(3, $preview['correctable_count']);
        $this->assertSame(0, PackagePurchasePackageIdCorrection::query()->count());
        $this->assertSame((int) $vip->id, (int) PackagePurchase::query()->find(8)->package_id);
        $this->assertSame('DST-TOUR-003', PackagePurchase::query()->find(8)->package_code);
        unset($admin, $vip, $premium);
    }

    public function test_correction_is_gated_idempotent_and_preserves_fingerprints(): void
    {
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        $this->seedExistingIncome();

        $service = app(PremiumPackageIdMismatchRemediation::class);
        try {
            $service->applyCorrections($admin, PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);
            $this->fail('Correction must stay gated.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not authorized', $e->getMessage());
        }

        config(['deltasupport.premium_package_id_mismatch.correction_authorized' => true]);
        $roiBefore = PackageRoiAccrual::query()->sum('amount');
        $goldBefore = PackageLevelAccrual::query()->where('package_code', 'DST-ROI-002')->count();
        $ledgerBefore = WalletLedgerEntry::query()->count();
        $walletBuyer = Member::query()->where('member_id', 'ST100017')->value('working_wallet_amount');

        $first = $service->applyCorrections($admin, PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);
        $second = $service->applyCorrections($admin, PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);

        $this->assertSame([8, 12, 25], $first['corrected']);
        $this->assertSame([8, 12, 25], $second['already']);
        $this->assertSame(3, PackagePurchasePackageIdCorrection::query()->count());
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', PremiumPackageIdMismatchRemediation::AUDIT_CORRECT)
            ->count());

        foreach ([8, 12, 25] as $id) {
            $purchase = PackagePurchase::query()->findOrFail($id);
            $this->assertSame((int) $premium->id, (int) $purchase->package_id);
            $this->assertSame('DST-TOUR-003', $purchase->package_code);
            $this->assertSame(Package::TYPE_PREMIUM, $purchase->package_type);
            $def = app(PackageIncomePolicy::class)->definitionForPurchase($purchase);
            $this->assertSame('2.5000', $def['roi_daily']);
            $this->assertSame(1000, (int) $def['roi_days']);
            $this->assertSame('2.4000', $def['commission_pool']);
            $this->assertSame(400, (int) $def['commission_days']);
            $this->assertTrue(app(PackageIncomePolicy::class)->levelSourceEligible($purchase, $premium));
        }

        $this->assertSame(bcadd((string) $roiBefore, '0', 4), bcadd((string) PackageRoiAccrual::query()->sum('amount'), '0', 4));
        $this->assertSame($goldBefore, PackageLevelAccrual::query()->where('package_code', 'DST-ROI-002')->count());
        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame(bcadd((string) $walletBuyer, '0', 4), bcadd((string) Member::query()->where('member_id', 'ST100017')->value('working_wallet_amount'), '0', 4));
        $this->assertFalse((bool) $vip->fresh()->level_commission_eligible);
    }

    public function test_missed_level_income_preview_is_date_and_recipient_aware_without_credits(): void
    {
        config([
            'deltasupport.package_income.tour_posting_authorized' => true,
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => ['roi_daily' => '2.5000', 'commission_pool' => '2.4000'],
        ]);

        $preview = app(PremiumPackageIdMismatchRemediation::class)->previewMissedLevelIncome('2026-12-02');

        $this->assertFalse($preview['mutates']);
        $this->assertFalse($preview['credits_wallets']);
        $this->assertFalse($preview['posting_authorized']);
        $this->assertSame('historical_as_of_business_date_legacy_unlock', $preview['eligibility_basis']);
        $this->assertSame([], $preview['fail_closed_purchase_ids']);
        $this->assertSame('2026-11-14', $preview['first_affected_business_date']);
        $this->assertGreaterThan(0, bccomp($preview['expected_commission_total_if_posted'], '0', 4));

        $purchase8 = collect($preview['purchases'])->firstWhere('purchase_id', 8);
        $this->assertTrue($purchase8['blocked_by_wrong_package_id']);
        $this->assertFalse($purchase8['level_source_eligible_joined']);
        $this->assertTrue($purchase8['level_source_eligible_premium']);
        $this->assertSame('2026-11-14', $purchase8['missed_days'][0]['business_date']);
        $this->assertNotEmpty($purchase8['missed_days'][0]['beneficiaries']);
        $this->assertSame('0.6000', $purchase8['missed_days'][0]['beneficiaries'][0]['amount']);
        $this->assertArrayHasKey('unlocked_levels_as_of', $purchase8['missed_days'][0]['beneficiaries'][0]);
        $this->assertSame(0, PackageLevelAccrual::query()->whereIn('package_purchase_id', [8, 12, 25])->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        unset($admin);
    }

    public function test_accrual_uses_package_code_catalog_when_package_id_mismatches(): void
    {
        config([
            'deltasupport.package_income.enabled' => true,
            'deltasupport.package_income.tour_posting_authorized' => true,
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
            'deltasupport.package_income.packages.DST-ROI-002' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
        ]);
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => [],
        ]);
        $plan = app(PackageIncomeAccrual::class)->runControlled('2026-12-02', true);
        $premiumLi = collect($plan['commissions'])->where('package_code', 'DST-TOUR-003');
        $this->assertGreaterThan(0, $premiumLi->count());
        $this->assertTrue(collect($plan['skipped'])->contains(
            fn ($s) => str_contains((string) $s, 'package_id/code mismatch')
        ));
        unset($admin, $premium);
    }

    public function test_model_and_identity_helper_refuse_future_mismatches(): void
    {
        [, $vip, $premium] = $this->seedCatalog();
        $this->member('STSAFE01', 'ST666666');

        try {
            PackagePurchaseIdentity::assertMatches((int) $vip->id, 'DST-TOUR-003');
            $this->fail('Identity helper must refuse VIP id with Premium code.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('package_id', $e->errors());
        }

        try {
            PackagePurchase::query()->create([
                'reference' => 'PUR-SAFE-1',
                'idempotency_key' => (string) Str::uuid(),
                'member_id' => 'STSAFE01',
                'package_id' => $vip->id,
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'PREMIUM',
                'package_type' => Package::TYPE_PREMIUM,
                'price_usd' => '1000.0000',
                'denomination' => 'USDT',
                'payment_reference' => 'SAFE-1',
                'network' => 'Test',
                'status' => PackagePurchase::APPROVED,
                'submitted_at' => now(),
                'reviewed_at' => now(),
            ]);
            $this->fail('Mismatched create must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('package_id', $e->errors());
        }

        $ok = PackagePurchase::query()->create([
            'reference' => 'PUR-SAFE-2',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STSAFE01',
            'package_id' => $premium->id,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'PREMIUM',
            'package_type' => Package::TYPE_PREMIUM,
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'payment_reference' => 'SAFE-2',
            'network' => 'Test',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ]);
        $this->assertSame((int) $premium->id, (int) $ok->package_id);
    }

    public function test_correction_scopes_only_allowlisted_ids_and_rolls_back_on_fingerprint_drift(): void
    {
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        $this->seedExistingIncome();

        $this->member('ST999999', 'ST666666');
        DB::table('package_purchases')->insert([
            'id' => 99,
            'reference' => 'PUR-PREM-99',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'ST999999',
            'package_id' => $vip->id,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'PREMIUM PACKAGE',
            'package_type' => Package::TYPE_PREMIUM,
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'payment_reference' => 'PREM-99',
            'network' => 'Test',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-02 12:00:00',
            'reviewed_at' => '2026-11-02 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        config(['deltasupport.premium_package_id_mismatch.correction_authorized' => true]);
        $service = app(PremiumPackageIdMismatchRemediation::class);
        $result = $service->applyCorrections($admin, PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);

        $this->assertSame([8, 12, 25], $result['corrected']);
        $this->assertSame((int) $vip->id, (int) PackagePurchase::query()->find(99)->package_id);
        foreach ([8, 12, 25] as $id) {
            $this->assertSame((int) $premium->id, (int) PackagePurchase::query()->find($id)->package_id);
        }
        $this->assertFalse((bool) $vip->fresh()->level_commission_eligible);

        // Reset allowlisted rows to mismatched so a fingerprint-drift rollback can be proven.
        DB::table('package_purchases')->whereIn('id', [8, 12, 25])->update(['package_id' => $vip->id]);
        PackagePurchasePackageIdCorrection::query()->delete();
        AdminActivityLog::query()->where('action', PremiumPackageIdMismatchRemediation::AUDIT_CORRECT)->delete();

        PackagePurchasePackageIdCorrection::creating(function (): void {
            Member::query()->where('member_id', 'ST100017')->update(['working_wallet_amount' => '99.0000']);
        });

        try {
            $service->applyCorrections($admin, PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);
            $this->fail('Fingerprint drift must abort.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('fingerprint drift', $e->getMessage());
        } finally {
            PackagePurchasePackageIdCorrection::flushEventListeners();
        }

        foreach ([8, 12, 25] as $id) {
            $this->assertSame((int) $vip->id, (int) PackagePurchase::query()->find($id)->package_id);
        }
        $this->assertSame(0, PackagePurchasePackageIdCorrection::query()->count());
        unset($admin, $premium);
    }

    public function test_correction_lock_blocks_concurrent_runs(): void
    {
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        config(['deltasupport.premium_package_id_mismatch.correction_authorized' => true]);

        $lock = Cache::lock(PremiumPackageIdMismatchRemediation::LOCK, 120);
        $this->assertTrue($lock->get());
        try {
            app(PremiumPackageIdMismatchRemediation::class)
                ->applyCorrections($admin, PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);
            $this->fail('Concurrent correction must refuse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('in progress', $e->getMessage());
        } finally {
            $lock->release();
        }

        $this->assertSame((int) $vip->id, (int) PackagePurchase::query()->find(8)->package_id);
        unset($admin, $premium);
    }

    public function test_recovery_preview_respects_payment_controls_and_existing_accruals(): void
    {
        config([
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
            'deltasupport.member_payment_controls.financial_integration_authorized' => true,
        ]);
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => [],
        ]);

        PackageLevelAccrual::query()->create([
            'reference' => 'PLVL-8-ST100016-20261114',
            'idempotency_key' => '8|ST100016|2026-11-14',
            'package_purchase_id' => 8,
            'member_id' => 'ST100016',
            'member_name' => 'Sponsor',
            'from_member_id' => 'ST100017',
            'from_member_name' => 'Buyer',
            'level' => 1,
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'PREMIUM',
            'business_date' => '2026-11-14',
            'pool_amount' => '2.4000',
            'rate_percentage' => '25.0000',
            'amount' => '0.6000',
            'status' => 'accrued',
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-13 10:00:00', 'Asia/Kolkata'));
        try {
            app(MemberPaymentControlService::class)->apply('ST100004', [
                'master_enabled' => true,
                'roi_preference' => true,
                'level_preference' => false,
                'effective_from' => '2026-11-14',
                'reason' => 'Stop Level Income for recovery preview test',
                'confirm' => true,
            ], $admin);

            $preview = app(PremiumPackageIdMismatchRemediation::class)->previewMissedLevelIncome('2026-11-14');
            $purchase8 = collect($preview['purchases'])->firstWhere('purchase_id', 8);
            $this->assertTrue($purchase8['blocked_by_wrong_package_id']);
            $this->assertFalse((bool) $vip->fresh()->level_commission_eligible);

            $day = collect($purchase8['missed_days'])->firstWhere('business_date', '2026-11-14');
            $this->assertNotNull($day);
            $recipientIds = collect($day['beneficiaries'])->pluck('member_id')->all();
            $this->assertNotContains('ST100016', $recipientIds);
            $this->assertNotContains('ST100004', $recipientIds);
            $this->assertSame(1, PackageLevelAccrual::query()->where('package_purchase_id', 8)->count());
            $this->assertSame(0, WalletLedgerEntry::query()->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
        unset($premium);
    }

    public function test_historical_as_of_unlock_does_not_apply_current_eligibility_retrospectively(): void
    {
        config([
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);
        [, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => [],
        ]);

        // Move ST100016's qualifying purchase to after Nov 14 so current unlock would include them,
        // but historical as-of Nov 14 must exclude them as recipient/L1.
        PackagePurchase::query()
            ->where('member_id', 'ST100016')
            ->where('package_code', 'DST-ROI-002')
            ->update([
                'submitted_at' => '2026-11-20 12:00:00',
                'reviewed_at' => '2026-11-20 12:00:00',
            ]);

        $preview = app(PremiumPackageIdMismatchRemediation::class)->previewMissedLevelIncome('2026-11-14');
        $this->assertSame('historical_as_of_business_date_legacy_unlock', $preview['eligibility_basis']);
        $this->assertSame([], $preview['fail_closed_purchase_ids']);
        $purchase8 = collect($preview['purchases'])->firstWhere('purchase_id', 8);
        $day = collect($purchase8['missed_days'] ?? [])->firstWhere('business_date', '2026-11-14');
        $this->assertNotNull($day);
        $this->assertNotContains('ST100016', collect($day['beneficiaries'])->pluck('member_id')->all());

        $later = app(PremiumPackageIdMismatchRemediation::class)->previewMissedLevelIncome('2026-11-20');
        $day20 = collect(collect($later['purchases'])->firstWhere('purchase_id', 8)['missed_days'] ?? [])
            ->firstWhere('business_date', '2026-11-20');
        $this->assertNotNull($day20);
        $this->assertContains('ST100016', collect($day20['beneficiaries'])->pluck('member_id')->all());
        unset($premium);
    }

    public function test_recovery_posting_is_gated_credits_working_wallet_once_and_rolls_back(): void
    {
        config([
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => [],
        ]);

        $service = app(PremiumPackageIdMismatchRemediation::class);
        try {
            $service->postMissedLevelIncome($admin, PremiumPackageIdMismatchRemediation::POSTING_CONFIRM, '2026-11-14');
            $this->fail('Posting must stay gated.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not authorized', $e->getMessage());
        }
        $this->assertSame(0, PackageLevelAccrual::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());

        config(['deltasupport.premium_package_id_mismatch.recovery_posting_authorized' => true]);
        $walletBefore = bcadd((string) Member::query()->sum('working_wallet_amount'), '0', 4);

        $first = $service->postMissedLevelIncome($admin, PremiumPackageIdMismatchRemediation::POSTING_CONFIRM, '2026-11-14');
        $this->assertGreaterThan(0, $first['posted_lines']);
        $this->assertSame(
            bcadd($walletBefore, $first['total_credited'], 4),
            bcadd((string) Member::query()->sum('working_wallet_amount'), '0', 4)
        );
        $this->assertSame($first['posted_lines'], WalletLedgerEntry::query()->where('wallet', 'working')->count());
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', PremiumPackageIdMismatchRemediation::AUDIT_POSTING)
            ->count());

        $second = $service->postMissedLevelIncome($admin, PremiumPackageIdMismatchRemediation::POSTING_CONFIRM, '2026-11-14');
        $this->assertSame(0, $second['posted_lines']);
        $this->assertSame($first['total_credited'], bcadd(
            bcsub((string) Member::query()->sum('working_wallet_amount'), $walletBefore, 4),
            '0',
            4
        ));

        // Rollback: force fingerprint failure after a credit by mutating wallet mid-create.
        PackageLevelAccrual::query()->delete();
        WalletLedgerEntry::query()->delete();
        AdminActivityLog::query()->where('action', PremiumPackageIdMismatchRemediation::AUDIT_POSTING)->delete();
        Member::query()->update(['working_wallet_amount' => '0.0000']);

        PackageLevelAccrual::creating(function (): void {
            Member::query()->where('member_id', 'ST100016')->update(['working_wallet_amount' => '50.0000']);
        });
        try {
            $service->postMissedLevelIncome($admin, PremiumPackageIdMismatchRemediation::POSTING_CONFIRM, '2026-11-14');
            $this->fail('Fingerprint drift must abort posting.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('fingerprint drift', $e->getMessage());
        } finally {
            PackageLevelAccrual::flushEventListeners();
        }

        $this->assertSame(0, PackageLevelAccrual::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        unset($vip, $premium);
    }

    public function test_preview_survives_package_id_correction_and_scheduler_avoids_duplicates(): void
    {
        config([
            'deltasupport.package_income.enabled' => true,
            'deltasupport.package_income.tour_posting_authorized' => true,
            'deltasupport.premium_package_id_mismatch.correction_authorized' => true,
            'deltasupport.premium_package_id_mismatch.recovery_posting_authorized' => true,
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
            'deltasupport.package_income.packages.DST-ROI-002' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
        ]);
        [$admin, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => [],
        ]);

        $service = app(PremiumPackageIdMismatchRemediation::class);
        $service->applyCorrections($admin, PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);
        foreach ([8, 12, 25] as $id) {
            $this->assertSame((int) $premium->id, (int) PackagePurchase::query()->find($id)->package_id);
        }

        $previewAfter = $service->previewMissedLevelIncome('2026-11-14');
        $this->assertFalse($previewAfter['mutates']);
        $this->assertGreaterThan(0, bccomp($previewAfter['expected_commission_total_if_posted'], '0', 4));
        $purchase8 = collect($previewAfter['purchases'])->firstWhere('purchase_id', 8);
        $this->assertFalse($purchase8['blocked_by_wrong_package_id']);
        $this->assertTrue($purchase8['level_source_eligible_joined']);

        $posted = $service->postMissedLevelIncome($admin, PremiumPackageIdMismatchRemediation::POSTING_CONFIRM, '2026-11-14');
        $this->assertGreaterThan(0, $posted['posted_lines']);

        $previewEmpty = $service->previewMissedLevelIncome('2026-11-14');
        $this->assertSame('0.0000', $previewEmpty['expected_commission_total_if_posted']);

        $plan = app(PackageIncomeAccrual::class)->runControlled('2026-11-14', true);
        $dupes = collect($plan['commissions'])
            ->where('package_code', 'DST-TOUR-003')
            ->filter(fn (array $row): bool => in_array((int) $row['purchase_id'], [8, 12, 25], true));
        $this->assertSame(0, $dupes->count());
        unset($vip);
    }

    public function test_recovery_fails_closed_on_broken_sponsor_chain(): void
    {
        config([
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);
        [, $vip, $premium] = $this->seedCatalog();
        $this->seedMismatchedPurchases($vip, $premium);
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => [],
        ]);

        Member::query()->where('member_id', 'ST100016')->update(['sponsor_id' => 'STMISSING']);

        $preview = app(PremiumPackageIdMismatchRemediation::class)->previewMissedLevelIncome('2026-11-14');
        $this->assertContains(8, $preview['fail_closed_purchase_ids']);
        $this->assertSame('0.0000', $preview['expected_commission_total_if_posted']);
        $purchase8 = collect($preview['purchases'])->firstWhere('purchase_id', 8);
        $this->assertTrue($purchase8['fail_closed']);
        $this->assertStringContainsString('Broken sponsor chain', (string) $purchase8['reason']);

        config(['deltasupport.premium_package_id_mismatch.recovery_posting_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        try {
            app(PremiumPackageIdMismatchRemediation::class)->postMissedLevelIncome(
                $admin,
                PremiumPackageIdMismatchRemediation::POSTING_CONFIRM,
                '2026-11-14'
            );
            $this->fail('Broken chain must fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Historical eligibility cannot be established', $e->getMessage());
        }
        $this->assertSame(0, PackageLevelAccrual::query()->count());
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        unset($premium);
    }

    public function test_fallback_skips_missing_catalog_code_without_processing_wrong_package(): void
    {
        config([
            'deltasupport.package_income.enabled' => true,
            'deltasupport.package_income.tour_posting_authorized' => true,
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
        ]);
        [, $vip, $premium] = $this->seedCatalog();
        $this->member('STAMB01', 'ST666666');
        PackageIncomeActivation::query()->create([
            'package_code' => 'DST-TOUR-003',
            'activation_business_date' => '2026-11-14',
            'activated_at' => now(),
            'activated_by' => 'test',
            'confirm_token' => TourPackageIncomeActivation::CONFIRM,
            'terms_snapshot' => [],
        ]);

        DB::table('package_purchases')->insert([
            'id' => 78,
            'reference' => 'PUR-AMB-78',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STAMB01',
            'package_id' => $vip->id,
            'package_code' => 'DST-MISSING-999',
            'package_name' => 'PREMIUM PACKAGE',
            'package_type' => Package::TYPE_PREMIUM,
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'payment_reference' => 'AMB-78',
            'network' => 'Test',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-02 12:00:00',
            'reviewed_at' => '2026-11-02 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = app(PackageIncomeAccrual::class)->runControlled('2026-12-02', true);
        $this->assertTrue(collect($plan['skipped'])->contains(
            fn ($s) => str_contains((string) $s, 'missing or ambiguous')
        ));
        $this->assertSame(0, collect($plan['commissions'])->where('purchase_id', '78')->count());
        $this->assertSame(0, collect($plan['roi'])->where('purchase_id', '78')->count());
        unset($premium);
    }

    /**
     * @return array{0: User, 1: Package, 2: Package}
     */
    private function seedCatalog(): array
    {
        config([
            'deltasupport.package_income.packages.DST-TOUR-003' => [
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
            ],
            'deltasupport.package_income.packages.DST-ROI-002' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
            'deltasupport.package_income.wait_days' => 10,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->member('ST666666', 'ST666666');

        $vip = Package::query()->create([
            'code' => 'DST-TOUR-004',
            'name' => 'VIP PACKAGE',
            'price_usd' => '1000.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_PREMIUM,
            'roi_eligible' => true,
            'level_commission_eligible' => false,
            'auto_roi_enabled' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'sort_order' => 1,
        ]);
        Package::query()->create([
            'code' => 'DST-ROI-002',
            'name' => 'GOLD',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'auto_roi_enabled' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 2,
        ]);
        $premium = Package::query()->create([
            'code' => 'DST-TOUR-003',
            'name' => 'PREMIUM PACKAGE',
            'price_usd' => '500.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'auto_roi_enabled' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 4,
        ]);

        return [$admin, $vip, $premium];
    }

    private function seedMismatchedPurchases(Package $vip, Package $premium): void
    {
        unset($premium);
        $chain = [
            'ST100000' => 'ST666666',
            'ST100001' => 'ST100000',
            'ST100004' => 'ST100001',
            'ST100016' => 'ST100004',
            'ST100017' => 'ST100016',
            'ST100005' => 'ST100004',
            'ST100019' => 'ST100017',
            'ST100044' => 'ST100019',
        ];
        foreach ($chain as $id => $sponsor) {
            $this->member($id, $sponsor);
        }

        $targets = [
            8 => ['ST100017', '2026-11-02 12:59:03'],
            12 => ['ST100005', '2026-11-02 13:51:32'],
            25 => ['ST100044', '2026-11-18 10:00:00'],
        ];
        foreach ($targets as $id => [$memberId, $reviewed]) {
            DB::table('package_purchases')->insert([
                'id' => $id,
                'reference' => 'PUR-PREM-'.$id,
                'idempotency_key' => (string) Str::uuid(),
                'member_id' => $memberId,
                'package_id' => $vip->id,
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'PREMIUM PACKAGE',
                'package_type' => Package::TYPE_PREMIUM,
                'price_usd' => '1000.0000',
                'denomination' => 'USDT',
                'payment_reference' => 'PREM-'.$id,
                'network' => 'Test',
                'status' => PackagePurchase::APPROVED,
                'submitted_at' => $reviewed,
                'reviewed_at' => $reviewed,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Qualifying purchases so uplines are recipient-eligible (IDs after 25).
        $gold = Package::query()->where('code', 'DST-ROI-002')->firstOrFail();
        foreach (['ST100000', 'ST100001', 'ST100004', 'ST100016', 'ST100017', 'ST100005', 'ST100019', 'ST100044'] as $memberId) {
            PackagePurchase::query()->create([
                'reference' => 'PUR-QUAL-'.$memberId,
                'idempotency_key' => (string) Str::uuid(),
                'member_id' => $memberId,
                'package_id' => $gold->id,
                'package_code' => 'DST-ROI-002',
                'package_name' => 'GOLD',
                'package_type' => Package::TYPE_TOUR_ROI,
                'price_usd' => '100.0000',
                'denomination' => 'USDT',
                'payment_reference' => 'QUAL-'.$memberId,
                'network' => 'Test',
                'status' => PackagePurchase::APPROVED,
                'submitted_at' => CarbonImmutable::parse('2026-10-01', 'Asia/Kolkata'),
                'reviewed_at' => CarbonImmutable::parse('2026-10-01', 'Asia/Kolkata'),
            ]);
        }
    }

    private function seedExistingIncome(): void
    {
        PackageRoiAccrual::query()->create([
            'reference' => 'PROI-8-20261127',
            'idempotency_key' => '8|2026-11-27',
            'package_purchase_id' => 8,
            'member_id' => 'ST100017',
            'member_name' => 'Buyer',
            'package_code' => 'DST-TOUR-003',
            'package_name' => 'PREMIUM',
            'business_date' => '2026-11-27',
            'amount' => '2.5000',
            'status' => 'accrued',
        ]);
        PackageLevelAccrual::query()->create([
            'reference' => 'PLVL-GOLD-TEST',
            'idempotency_key' => '999|ST100001|2026-11-27',
            'package_purchase_id' => PackagePurchase::query()->where('package_code', 'DST-ROI-002')->value('id'),
            'member_id' => 'ST100001',
            'member_name' => 'Sponsor',
            'from_member_id' => 'ST100017',
            'from_member_name' => 'Buyer',
            'level' => 1,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'GOLD',
            'business_date' => '2026-11-27',
            'pool_amount' => '0.2400',
            'rate_percentage' => '25.0000',
            'amount' => '0.0600',
            'status' => 'accrued',
        ]);
    }

    private function member(string $memberId, string $sponsorId): Member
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

        // Historical as-of unlock requires membership to predate the recovery window.
        DB::table('members')->where('id', $member->id)->update([
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        return $member->fresh();
    }
}
