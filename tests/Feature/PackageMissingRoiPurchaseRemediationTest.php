<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\MemberPaymentBlock;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelIncomeEntitlementCorrection;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PackageRoiEntitlementCorrection;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\PackageIncomeDefinitionResolver;
use App\Services\PackageIncomePolicy;
use App\Services\PackageMissingRoiPurchaseRemediation;
use App\Support\PackageExactReturn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

class PackageMissingRoiPurchaseRemediationTest extends TestCase
{
    use RefreshDatabase;

    public function test_gates_default_false_and_preview_is_read_only(): void
    {
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.roi_entitlement_correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.roi_missed_posting_authorized'));

        $this->seedAffectedCohort();
        $ledgerBefore = WalletLedgerEntry::query()->count();
        $overlayBefore = PackageRoiEntitlementCorrection::query()->count();

        $preview = app(PackageMissingRoiPurchaseRemediation::class)->preview('2026-12-01');

        $this->assertFalse($preview['mutates']);
        $this->assertSame(20, $preview['affected_count']);
        $this->assertCount(20, $preview['purchases']);
        $this->assertCount(4, $preview['excluded_tour_only']);
        $this->assertSame('0.1111', $preview['terms']['silver']['roi_daily']);
        $this->assertSame('0.2500', $preview['terms']['gold']['roi_daily']);
        $this->assertSame('3.3333', $preview['terms']['vip']['roi_daily']);

        $silver = collect($preview['purchases'])->firstWhere('purchase_id', 28);
        $this->assertTrue($silver['found']);
        $this->assertSame('0.1111', $silver['proposal']['roi_daily']);
        $this->assertSame(900, $silver['proposal']['roi_days']);
        $this->assertSame('100.0000', $silver['proposal']['total_return_cap']);
        $this->assertSame('2026-11-29', $silver['first_accrual_date']);
        $this->assertFalse($silver['fail_closed'] ?? false, json_encode($silver));
        $this->assertNotEmpty($silver['missed_dates'], json_encode($silver));
        $this->assertContains('2026-11-29', $silver['missed_dates']);
        $this->assertSame('0.1111', $silver['missed_days'][0]['amount']);
        $this->assertSame(['STROI028'], $silver['beneficiaries']);

        $tour = collect($preview['excluded_tour_only'])->firstWhere('purchase_id', 48);
        $this->assertTrue($tour['must_remain_tour_only']);

        $this->assertSame($ledgerBefore, WalletLedgerEntry::query()->count());
        $this->assertSame($overlayBefore, PackageRoiEntitlementCorrection::query()->count());
        $this->assertSame(0, PackageRoiAccrual::query()->count());
    }

    public function test_entitlement_overlay_is_gated_idempotent_and_preserves_terms(): void
    {
        $this->seedAffectedCohort();
        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(PackageMissingRoiPurchaseRemediation::class);
        $term = PackageIncomeTerm::query()->where('package_purchase_id', 28)->firstOrFail();
        $this->assertNull($term->monthly_amount);

        try {
            $service->applyEntitlementCorrections($admin, PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM);
            $this->fail('Entitlement must stay gated.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('not authorized', $exception->getMessage());
        }

        config(['deltasupport.client_chart_plan.roi_entitlement_correction_authorized' => true]);
        $first = $service->applyEntitlementCorrections($admin, PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM);
        $second = $service->applyEntitlementCorrections($admin, PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM);

        $this->assertCount(20, $first['created']);
        $this->assertContains(28, $first['created']);
        $this->assertContains(29, $first['created']);
        $this->assertContains(39, $first['created']);
        $this->assertNotContains(48, $first['created']);
        $this->assertCount(20, $second['skipped']);
        $this->assertSame(20, PackageRoiEntitlementCorrection::query()->count());
        $this->assertSame(1, AdminActivityLog::query()
            ->where('action', PackageMissingRoiPurchaseRemediation::AUDIT_ENTITLEMENT)
            ->count());

        $term->refresh();
        $this->assertNull($term->monthly_amount);
        $this->assertNull($term->duration_months);
        $this->assertSame(9, (int) $term->wait_days);
        $this->assertSame(0, WalletLedgerEntry::query()->count());

        $def = app(PackageIncomePolicy::class)->definitionForPurchase(PackagePurchase::query()->findOrFail(28));
        $this->assertSame('0.1111', $def['roi_daily']);
        $this->assertSame(900, $def['roi_days']);
        $this->assertSame('100.0000', $def['total_return_cap']);
        $this->assertSame(PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY, $def['rounding_policy']);
        $this->assertTrue($def['roi_entitlement_corrected']);
        $this->assertSame(PackageIncomeDefinitionResolver::SOURCE_ROI_ENTITLEMENT_CORRECTION, $def['source']);
    }

    public function test_missed_posting_credits_unified_wallet_once_and_reconciles(): void
    {
        $this->seedAffectedCohort();
        $admin = User::factory()->create(['is_admin' => true]);
        config([
            'deltasupport.client_chart_plan.roi_entitlement_correction_authorized' => true,
            'deltasupport.client_chart_plan.roi_missed_posting_authorized' => false,
        ]);
        $service = app(PackageMissingRoiPurchaseRemediation::class);
        $service->applyEntitlementCorrections($admin, PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM);

        try {
            $service->postMissedRoi($admin, PackageMissingRoiPurchaseRemediation::POSTING_CONFIRM, '2026-12-01');
            $this->fail('Posting must stay gated.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('not authorized', $exception->getMessage());
        }

        config(['deltasupport.client_chart_plan.roi_missed_posting_authorized' => true]);
        $first = $service->postMissedRoi($admin, PackageMissingRoiPurchaseRemediation::POSTING_CONFIRM, '2026-12-01');
        $second = $service->postMissedRoi($admin, PackageMissingRoiPurchaseRemediation::POSTING_CONFIRM, '2026-12-01');

        $this->assertGreaterThan(0, $first['posted_lines']);
        $this->assertSame(1, bccomp($first['total_credited'], '0', 4));
        $this->assertSame(0, $second['posted_lines']);
        $this->assertSame($first['total_credited'], bcadd((string) Member::query()->sum('working_wallet_amount'), '0', 4));
        $this->assertSame('0.0000', bcadd((string) Member::query()->sum('roi_wallet_amount'), '0', 4));

        $buyer = Member::query()->where('member_id', 'STROI028')->firstOrFail();
        $this->assertSame(1, bccomp((string) $buyer->working_wallet_amount, '0', 4));
        $this->assertSame('0.0000', (string) $buyer->roi_wallet_amount);
        $this->assertTrue(
            PackageRoiAccrual::query()->where('package_purchase_id', 28)->where('status', 'accrued')->exists()
        );
        if (Schema::hasColumn('package_roi_accruals', 'credited_wallet')) {
            $this->assertSame(
                'working',
                PackageRoiAccrual::query()->where('package_purchase_id', 28)->value('credited_wallet')
            );
        }
    }

    public function test_level_income_overlay_coexists_with_roi_overlay_on_gold(): void
    {
        $this->seedAffectedCohort();
        PackageLevelIncomeEntitlementCorrection::query()->create([
            'package_purchase_id' => 29,
            'member_id' => 'STROI029',
            'package_code' => 'DST-ROI-002',
            'commission_pool' => '0.2400',
            'commission_days' => 400,
            'original_term_commission_base' => null,
            'original_term_commission_days' => null,
            'original_plan_version_id' => null,
            'idempotency_key' => 'li-entitlement:29',
            'actor' => 'admin:test',
            'reason' => 'Pre-existing Level Income overlay for coexistence check.',
        ]);
        Member::query()->where('member_id', 'STROI029')->update([
            'working_wallet_amount' => '1.2000',
            'roi_wallet_amount' => '0.5000',
        ]);
        $liBefore = PackageLevelIncomeEntitlementCorrection::query()->where('package_purchase_id', 29)->firstOrFail();

        config(['deltasupport.client_chart_plan.roi_entitlement_correction_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        app(PackageMissingRoiPurchaseRemediation::class)->applyEntitlementCorrections(
            $admin,
            PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM
        );

        $def = app(PackageIncomePolicy::class)->definitionForPurchase(PackagePurchase::query()->findOrFail(29));
        $this->assertSame('0.2500', $def['roi_daily']);
        $this->assertSame(800, $def['roi_days']);
        $this->assertSame('200.0000', $def['total_return_cap']);
        $this->assertTrue($def['roi_entitlement_corrected']);
        $this->assertSame('0.2400', $def['commission_pool']);
        $this->assertSame(400, $def['commission_days']);
        $this->assertTrue($def['level_income_corrected']);
        $this->assertSame(PackageIncomeDefinitionResolver::SOURCE_ROI_ENTITLEMENT_CORRECTION, $def['source']);

        $term = PackageIncomeTerm::query()->where('package_purchase_id', 29)->firstOrFail();
        $this->assertNull($term->monthly_amount);
        $this->assertNull($term->commission_base);
        $liAfter = PackageLevelIncomeEntitlementCorrection::query()->where('package_purchase_id', 29)->firstOrFail();
        $this->assertSame((string) $liBefore->commission_pool, (string) $liAfter->commission_pool);
        $this->assertSame((int) $liBefore->commission_days, (int) $liAfter->commission_days);
        $member = Member::query()->where('member_id', 'STROI029')->firstOrFail();
        $this->assertSame('1.2000', (string) $member->working_wallet_amount);
        $this->assertSame('0.5000', (string) $member->roi_wallet_amount);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.roi_missed_posting_authorized'));
    }

    public function test_valid_entitlements_and_tour_only_are_untouched_and_rollback_works(): void
    {
        $this->seedAffectedCohort();
        $valid = $this->seedValidGoldPurchase(100);
        $admin = User::factory()->create(['is_admin' => true]);
        config(['deltasupport.client_chart_plan.roi_entitlement_correction_authorized' => true]);

        AdminActivityLog::creating(function (): void {
            throw new \RuntimeException('forced roi entitlement audit failure');
        });
        try {
            app(PackageMissingRoiPurchaseRemediation::class)->applyEntitlementCorrections(
                $admin,
                PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM
            );
            $this->fail('Audit failure must roll back overlays.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('forced roi entitlement audit failure', $exception->getMessage());
        }
        AdminActivityLog::flushEventListeners();
        $this->assertSame(0, PackageRoiEntitlementCorrection::query()->count());

        $result = app(PackageMissingRoiPurchaseRemediation::class)->applyEntitlementCorrections(
            $admin,
            PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM
        );
        $this->assertCount(20, $result['created']);
        $this->assertFalse(
            PackageRoiEntitlementCorrection::query()->where('package_purchase_id', $valid->id)->exists()
        );
        $this->assertFalse(
            PackageRoiEntitlementCorrection::query()->where('package_purchase_id', 48)->exists()
        );

        $validDef = app(PackageIncomePolicy::class)->definitionForPurchase($valid->fresh());
        $this->assertSame('0.2500', $validDef['roi_daily']);
        $this->assertSame(800, $validDef['roi_days']);
        $this->assertEmpty($validDef['roi_entitlement_corrected'] ?? null);
    }

    public function test_fail_closed_without_first_accrual_date_and_exact_final_day_math(): void
    {
        $this->seedAffectedCohort();
        // Terms are immutable; delete via query builder and clear approval so first accrual cannot be inferred.
        DB::table('package_income_terms')->where('package_purchase_id', 28)->delete();
        DB::table('package_purchases')->where('id', 28)->update([
            'package_plan_version_id' => null,
            'reviewed_at' => null,
        ]);
        $purchase = PackagePurchase::query()->findOrFail(28);
        $this->assertNull(app(PackageIncomePolicy::class)->firstAccrualDate($purchase));

        $preview = app(PackageMissingRoiPurchaseRemediation::class)->preview('2026-12-01');
        $row = collect($preview['purchases'])->firstWhere('purchase_id', 28);
        $this->assertTrue($row['fail_closed'], json_encode($row));
        $this->assertStringContainsString('first accrual', strtolower((string) $row['reason']));
        $this->assertContains(28, $preview['fail_closed_purchase_ids']);

        $chart = PackageExactReturn::chartRowForCode('DST-TOUR-001');
        $first = \Carbon\CarbonImmutable::parse('2026-01-01');
        $last = $first->addDays(899);
        $almost = PackageExactReturn::amountForBusinessDate([
            'roi_daily' => $chart['roi_daily'],
            'roi_days' => $chart['days'],
            'total_return_cap' => $chart['total_return_cap'],
            'final_day_amount' => $chart['final_day_amount'],
            'rounding_policy' => $chart['rounding_policy'],
        ], $last, $first, bcmul('0.1111', '899', 4));
        $this->assertSame('0.1211', $almost);
    }

    public function test_twenty_affected_preserve_forty_four_valid_waiting_and_payment_controls(): void
    {
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.roi_entitlement_correction_authorized'));
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.roi_missed_posting_authorized'));

        $this->seedAffectedCohort();
        $validIds = [];
        for ($i = 1; $i <= 44; $i++) {
            $validIds[] = $this->seedValidGoldPurchase(200 + $i)->id;
        }
        $this->assertCount(44, $validIds);

        // Existing credit on a valid purchase must remain untouched.
        PackageRoiAccrual::query()->create([
            'reference' => 'PROI-VALID-PRE',
            'idempotency_key' => $validIds[0].'|2026-10-10',
            'package_purchase_id' => $validIds[0],
            'member_id' => 'STVALID'.(200 + 1),
            'member_name' => 'Valid',
            'package_code' => 'DST-ROI-002',
            'package_name' => 'GOLD',
            'business_date' => '2026-10-10',
            'amount' => '0.2500',
            'status' => 'accrued',
        ]);
        Member::query()->where('member_id', 'STVALID'.(200 + 1))->update([
            'working_wallet_amount' => '0.2500',
        ]);

        config(['deltasupport.member_payment_controls.financial_integration_authorized' => true]);
        MemberPaymentBlock::query()->create([
            'member_id' => 'STROI028',
            'income_type' => MemberPaymentBlock::TYPE_ROI,
            'start_date' => '2026-11-29',
            'end_date' => '2026-11-30',
        ]);

        $preview = app(PackageMissingRoiPurchaseRemediation::class)->preview('2026-12-01');
        $this->assertSame(20, $preview['affected_count']);
        $silver = collect($preview['purchases'])->firstWhere('purchase_id', 28);
        $this->assertSame(9, (int) PackageIncomeTerm::query()->where('package_purchase_id', 28)->value('wait_days'));
        $this->assertTrue($silver['wait_days_preserved']);
        $this->assertSame('2026-11-29', $silver['first_accrual_date']);
        $this->assertNotContains('2026-11-29', $silver['missed_dates']);
        $this->assertContains('2026-11-30', $silver['missed_dates']);
        $this->assertContains('2026-12-01', $silver['missed_dates']);
        $this->assertSame('0.2222', $silver['expected_roi_total_if_posted']);

        config(['deltasupport.client_chart_plan.roi_entitlement_correction_authorized' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $created = app(PackageMissingRoiPurchaseRemediation::class)->applyEntitlementCorrections(
            $admin,
            PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM
        );
        $this->assertCount(20, $created['created']);
        foreach ($validIds as $validId) {
            $this->assertFalse(
                PackageRoiEntitlementCorrection::query()->where('package_purchase_id', $validId)->exists()
            );
            $def = app(PackageIncomePolicy::class)->definitionForPurchase(PackagePurchase::query()->findOrFail($validId));
            $this->assertSame('0.2500', $def['roi_daily']);
            $this->assertEmpty($def['roi_entitlement_corrected'] ?? null);
        }
        $this->assertSame(
            '0.2500',
            bcadd((string) PackageRoiAccrual::query()->where('package_purchase_id', $validIds[0])->sum('amount'), '0', 4)
        );
        $this->assertSame(
            '0.2500',
            (string) Member::query()->where('member_id', 'STVALID'.(200 + 1))->value('working_wallet_amount')
        );
        $this->assertSame(0, PackageRoiAccrual::query()->whereIn('package_purchase_id', PackageMissingRoiPurchaseRemediation::AFFECTED_IDS)->count());
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.roi_missed_posting_authorized'));
    }

    public function test_concurrent_remediation_lock_blocks_second_owner(): void
    {
        if (! Schema::hasTable('cache_locks')) {
            $this->markTestSkipped('cache_locks table missing');
        }

        $this->seedAffectedCohort();
        config([
            'cache.default' => 'database',
            'deltasupport.client_chart_plan.roi_entitlement_correction_authorized' => true,
        ]);
        Cache::forgetDriver('database');
        Cache::forgetDriver('array');

        $admin = User::factory()->create(['is_admin' => true]);
        $holder = Cache::lock(PackageMissingRoiPurchaseRemediation::LOCK_KEY, 60);
        $this->assertTrue($holder->get());

        try {
            $contender = Cache::lock(PackageMissingRoiPurchaseRemediation::LOCK_KEY, 60);
            $this->assertFalse($contender->get(), 'Second scheduler owner must not steal remediation lock');

            try {
                app(PackageMissingRoiPurchaseRemediation::class)->applyEntitlementCorrections(
                    $admin,
                    PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM
                );
                $this->fail('Held remediation lock must refuse entitlement apply.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('lock is held', $exception->getMessage());
            }
            $this->assertSame(0, PackageRoiEntitlementCorrection::query()->count());
        } finally {
            $holder->release();
            config(['cache.default' => 'array']);
            Cache::forgetDriver('database');
            Cache::forgetDriver('array');
        }
    }

    public function test_mariadb_migration_creates_roi_correction_table_and_indexes(): void
    {
        $dbName = 'delta_support_roi_mig_tmp';
        try {
            $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\Throwable $exception) {
            $this->markTestSkipped('MariaDB unavailable: '.$exception->getMessage());
        }

        $this->assertNotSame('delta_support_server', $dbName);
        $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
        $pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        try {
            config([
                'database.connections.roi_mig_tmp' => [
                    'driver' => 'mysql',
                    'host' => '127.0.0.1',
                    'port' => '3306',
                    'database' => $dbName,
                    'username' => 'root',
                    'password' => '',
                    'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_unicode_ci',
                    'prefix' => '',
                    'strict' => true,
                    'engine' => null,
                ],
            ]);
            DB::purge('roi_mig_tmp');
            $schema = Schema::connection('roi_mig_tmp');
            $schema->create('members', function ($table): void {
                $table->string('member_id')->primary();
            });
            $schema->create('package_purchases', function ($table): void {
                $table->id();
            });

            $migration = require database_path('migrations/2026_12_01_160000_create_package_roi_entitlement_corrections_table.php');
            $previous = DB::getDefaultConnection();
            DB::setDefaultConnection('roi_mig_tmp');
            try {
                $migration->up();
            } finally {
                DB::setDefaultConnection($previous);
            }

            $this->assertTrue($schema->hasTable('package_roi_entitlement_corrections'));
            $indexes = collect(DB::connection('roi_mig_tmp')->select('SHOW INDEX FROM package_roi_entitlement_corrections'))
                ->pluck('Key_name')
                ->unique()
                ->values()
                ->all();
            foreach (['proi_ent_corr_purchase_uidx', 'proi_ent_corr_idem_uidx', 'proi_ent_corr_code_created_idx'] as $name) {
                $this->assertContains($name, $indexes);
                $this->assertLessThanOrEqual(64, strlen($name));
            }
            $fks = collect(DB::connection('roi_mig_tmp')->select(
                "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'package_roi_entitlement_corrections' AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
                [$dbName]
            ))->pluck('CONSTRAINT_NAME')->all();
            $this->assertContains('proi_ent_corr_purchase_fk', $fks);
            $this->assertContains('proi_ent_corr_member_fk', $fks);

            DB::connection('roi_mig_tmp')->table('members')->insert(['member_id' => 'STMIG001']);
            DB::connection('roi_mig_tmp')->table('package_purchases')->insert(['id' => 1]);
            DB::connection('roi_mig_tmp')->table('package_roi_entitlement_corrections')->insert([
                'package_purchase_id' => 1,
                'member_id' => 'STMIG001',
                'package_code' => 'DST-TOUR-001',
                'roi_daily' => '0.1111',
                'roi_days' => 900,
                'total_return_cap' => '100.0000',
                'final_day_amount' => '0.1211',
                'rounding_policy' => 'exact_cap_final_day',
                'display_daily' => '0.1100',
                'display_monthly' => '3.3300',
                'basis' => 'mariadb_migration_proof',
                'idempotency_key' => 'roi-entitlement:1',
                'actor' => 'test',
                'reason' => 'MariaDB migration proof insert',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertSame(1, (int) DB::connection('roi_mig_tmp')->table('package_roi_entitlement_corrections')->count());
        } finally {
            DB::purge('roi_mig_tmp');
            $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
        }
    }

    public function test_empty_term_still_locks_legacy_until_roi_overlay(): void
    {
        config([
            'deltasupport.package_income.packages.DST-ROI-002' => [
                'roi_daily' => '0.2500',
                'roi_days' => 800,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
            ],
        ]);
        $this->member('STLOCKG1');
        $package = Package::query()->create([
            'code' => 'DST-ROI-002',
            'name' => 'GOLD',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'level_commission_eligible' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 2,
        ]);
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-LOCK-G',
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => 'STLOCKG1',
            'package_id' => $package->id,
            'package_code' => 'DST-ROI-002',
            'package_name' => 'GOLD',
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-LOCK-G',
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-20 10:00:00',
            'reviewed_at' => '2026-11-20 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $purchase->id,
            'reference' => 'PIT-LOCK-G',
            'income_eligible' => false,
            'monthly_amount' => null,
            'duration_months' => null,
            'wait_days' => 9,
            'first_accrual_date' => '2026-11-29',
            'snapshotted_at' => '2026-11-20 10:00:00',
        ]);

        $this->assertNull(app(PackageIncomeDefinitionResolver::class)->forPurchase($purchase));

        PackageRoiEntitlementCorrection::query()->create([
            'package_purchase_id' => $purchase->id,
            'member_id' => 'STLOCKG1',
            'package_code' => 'DST-ROI-002',
            'roi_daily' => '0.2500',
            'roi_days' => 800,
            'total_return_cap' => '200.0000',
            'final_day_amount' => '0.2500',
            'rounding_policy' => PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'display_daily' => '0.2500',
            'display_monthly' => '7.5000',
            'basis' => 'test',
            'idempotency_key' => 'roi-entitlement:'.$purchase->id,
            'actor' => 'admin:test',
            'reason' => 'test unlock',
        ]);

        $unlocked = app(PackageIncomeDefinitionResolver::class)->forPurchase($purchase->fresh());
        $this->assertSame('0.2500', $unlocked['roi_daily']);
        $this->assertTrue($unlocked['roi_entitlement_corrected']);
    }

    private function seedAffectedCohort(): void
    {
        $this->member('ST666666', 'ST666666');

        foreach ([28, 33, 34, 35, 36, 38, 40, 41] as $id) {
            $this->seedBrokenPurchase($id, 'DST-TOUR-001', 'STROI'.str_pad((string) $id, 3, '0', STR_PAD_LEFT));
        }
        foreach ([29, 30, 31, 32, 37, 43, 45, 47] as $id) {
            $this->seedBrokenPurchase($id, 'DST-ROI-002', 'STROI'.str_pad((string) $id, 3, '0', STR_PAD_LEFT));
        }
        foreach ([39, 42, 44, 46] as $id) {
            $this->seedBrokenPurchase($id, 'DST-TOUR-004', 'STROI'.str_pad((string) $id, 3, '0', STR_PAD_LEFT));
        }
        foreach ([48, 49, 50, 51] as $id) {
            $this->seedTourOnlyPurchase($id, 'STROI'.str_pad((string) $id, 3, '0', STR_PAD_LEFT));
        }
    }

    private function seedBrokenPurchase(int $id, string $code, string $memberId): PackagePurchase
    {
        $chart = PackageExactReturn::chartRowForCode($code);
        $this->member($memberId);
        $package = Package::query()->firstOrCreate(
            ['code' => $code],
            [
                'name' => strtoupper((string) $chart['name']),
                'price_usd' => $chart['price'],
                'denomination' => 'USDT',
                'package_type' => Package::TYPE_TOUR_ROI,
                'roi_eligible' => true,
                'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
                'is_active' => true,
                'income_source' => Package::INCOME_SOURCE_DATABASE,
                'sort_order' => 1,
            ]
        );
        $plan = PackagePlanVersion::query()->firstOrCreate(
            ['package_id' => $package->id, 'version_number' => 1],
            [
                'status' => PackagePlanVersion::STATUS_PUBLISHED,
                'has_daily_roi' => true,
                'roi_daily' => $chart['roi_daily'],
                'roi_days' => $chart['days'],
                'commission_pool' => $chart['commission_pool'],
                'commission_days' => $chart['commission_days'],
                'wait_days' => 9,
                'accrual_authority' => true,
                'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
                'published_at' => now(),
            ]
        );
        // Catalog migrations may leave Silver/VIP roi_eligible=false; remediation needs true.
        $package->forceFill([
            'name' => strtoupper((string) $chart['name']),
            'price_usd' => $chart['price'],
            'package_type' => Package::TYPE_TOUR_ROI,
            'active_plan_version_id' => $plan->id,
            'income_source' => Package::INCOME_SOURCE_DATABASE,
            'roi_eligible' => true,
            'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
            'is_active' => true,
        ])->save();

        DB::table('package_purchases')->insert([
            'id' => $id,
            'reference' => 'PUR-ROI-'.$id,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $memberId,
            'package_id' => $package->id,
            'package_plan_version_id' => null,
            'package_code' => $code,
            'package_name' => $package->name,
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => $chart['price'],
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-ROI-'.$id,
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-20 10:00:00',
            'reviewed_at' => '2026-11-20 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $id,
            'package_plan_version_id' => null,
            'reference' => 'PIT-ROI-'.$id,
            'income_eligible' => false,
            'monthly_amount' => null,
            'duration_months' => null,
            'commission_base' => null,
            'commission_days' => null,
            'wait_days' => 9,
            'first_accrual_date' => '2026-11-29',
            'snapshotted_at' => '2026-11-20 10:00:00',
        ]);

        return PackagePurchase::query()->findOrFail($id);
    }

    private function seedTourOnlyPurchase(int $id, string $memberId): void
    {
        $this->member($memberId);
        $package = Package::query()->firstOrCreate(
            ['code' => 'DST-RY-006'],
            [
                'name' => 'DELTA SHARE',
                'price_usd' => '50.0000',
                'denomination' => 'USDT',
                'package_type' => Package::TYPE_TOUR,
                'roi_eligible' => false,
                'level_commission_eligible' => false,
                'is_active' => true,
                'income_source' => Package::INCOME_SOURCE_LEGACY,
                'sort_order' => 6,
            ]
        );

        DB::table('package_purchases')->insert([
            'id' => $id,
            'reference' => 'PUR-TOUR-'.$id,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $memberId,
            'package_id' => $package->id,
            'package_plan_version_id' => null,
            'package_code' => 'DST-RY-006',
            'package_name' => $package->name,
            'package_type' => Package::TYPE_TOUR,
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-TOUR-'.$id,
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-11-20 10:00:00',
            'reviewed_at' => '2026-11-20 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedValidGoldPurchase(int $id): PackagePurchase
    {
        $chart = PackageExactReturn::chartRowForCode('DST-ROI-002');
        $memberId = 'STVALID'.$id;
        $this->member($memberId);
        $package = Package::query()->where('code', 'DST-ROI-002')->firstOrFail();
        $plan = PackagePlanVersion::query()->where('package_id', $package->id)->firstOrFail();

        DB::table('package_purchases')->insert([
            'id' => $id,
            'reference' => 'PUR-VALID-'.$id,
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $memberId,
            'package_id' => $package->id,
            'package_plan_version_id' => $plan->id,
            'package_code' => 'DST-ROI-002',
            'package_name' => $package->name,
            'package_type' => Package::TYPE_TOUR_ROI,
            'price_usd' => $chart['price'],
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-VALID-'.$id,
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-10-01 10:00:00',
            'reviewed_at' => '2026-10-01 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $id,
            'package_plan_version_id' => $plan->id,
            'reference' => 'PIT-VALID-'.$id,
            'income_eligible' => true,
            'monthly_amount' => $chart['roi_daily'],
            'duration_months' => $chart['days'],
            'commission_base' => $chart['commission_pool'],
            'commission_days' => $chart['commission_days'],
            'wait_days' => 9,
            'first_accrual_date' => '2026-10-10',
            'snapshotted_at' => '2026-10-01 10:00:00',
        ]);

        return PackagePurchase::query()->findOrFail($id);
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
                'email' => strtolower($memberId).'@roiremed.test',
                'status' => 'active',
                'password' => bcrypt('password'),
                'roi_wallet_amount' => '0.0000',
                'working_wallet_amount' => '0.0000',
                'activation_wallet_amount' => '0.0000',
            ]
        );
    }
}
