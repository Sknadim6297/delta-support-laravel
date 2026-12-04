<?php

namespace Tests\Integration;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageLevelAccrual;
use App\Models\PackageLevelIncomeEntitlementCorrection;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\WalletLedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class GlobalLevelIncomeRecoveryMigrationTest extends BaseTestCase
{
    use RefreshDatabase;

    public function createApplication(): Application
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->detectEnvironment(static fn (): string => 'testing');

        $config = $app->make('config');
        $config->set('app.env', 'testing');
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
        $config->set('deltasupport.legacy_financial_actions', true);
        $this->configureIsolatedMariaDb($app, $config);

        return $app;
    }

    private function configureIsolatedMariaDb(Application $app, $config): void
    {
        $mysql = $config->get('database.connections.mysql', []);
        $mysql['driver'] = 'mysql';
        $mysql['url'] = null;
        $mysql['host'] = env('DB_HOST', '127.0.0.1');
        $mysql['port'] = env('DB_PORT', '3306');
        $mysql['database'] = 'global_level_recovery_mariadb_test';
        $mysql['username'] = env('DB_USERNAME', 'root');
        $mysql['password'] = env('DB_PASSWORD', '');

        foreach (array_keys($config->get('database.connections', [])) as $connection) {
            $app->make('db')->purge($connection);
        }

        $config->set('database.default', 'mysql');
        $config->set('database.connections.mysql', $mysql);
    }

    public function test_migration_retries_partial_ddl_and_preserves_unique_base_and_recovery_rows(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('global_level_recovery_mariadb_test', DB::connection()->getDatabaseName());

        [$package, $member, $purchase] = $this->fixtures();
        $base = $this->accrual($purchase, $member, 'PLVL-'.$purchase->id.'-'.$member->member_id.'-20261010', 'base');
        $correction = PackageLevelIncomeEntitlementCorrection::query()->create([
            'package_purchase_id' => $purchase->id,
            'member_id' => $purchase->member_id,
            'package_code' => $purchase->package_code,
            'commission_pool' => '0.1200',
            'commission_days' => 400,
            'idempotency_key' => (string) Str::uuid(),
            'actor' => 'migration-fixture',
            'reason' => 'preserve existing correction',
        ]);
        PackageRoiAccrual::query()->create([
            'reference' => 'PROI-'.$purchase->id.'-20260911',
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'member_name' => $member->member_name,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'business_date' => '2026-09-11',
            'amount' => '0.5000',
            'status' => 'accrued',
        ]);
        WalletLedgerEntry::query()->create([
            'wallet' => 'working',
            'direction' => 'credit',
            'amount' => '0.0100',
            'opening_balance' => '0.0000',
            'closing_balance' => '0.0100',
            'denomination' => 'USDT',
            'member_id' => $member->member_id,
            'reference' => $base->reference,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'actor' => 'migration-fixture',
            'reason' => 'preserve wallet history',
        ]);

        $migration = require database_path('migrations/2026_12_04_120000_extend_level_income_recovery_corrections.php');

        Schema::table('package_level_accruals', function (Blueprint $table): void {
            $table->index('package_purchase_id', 'migration_test_purchase_fk_support_idx');
            $table->dropUnique('package_level_purchase_member_date_type_unique');
            $table->unique(
                ['package_purchase_id', 'member_id', 'business_date'],
                'package_level_purchase_member_date_unique'
            );
        });
        $migration->up();
        $this->assertTrue(Schema::hasIndex('package_level_accruals', 'package_level_purchase_member_date_type_unique', 'unique'));
        $this->assertFalse(Schema::hasIndex('package_level_accruals', 'package_level_purchase_member_date_unique', 'unique'));

        Schema::table('package_level_accruals', function (Blueprint $table): void {
            $table->unique(
                ['package_purchase_id', 'member_id', 'business_date'],
                'package_level_purchase_member_date_unique'
            );
        });
        $migration->up();
        $this->assertFalse(Schema::hasIndex('package_level_accruals', 'package_level_purchase_member_date_unique', 'unique'));

        $adjustment = $this->accrual(
            $purchase,
            $member,
            'PLVL-REM-'.$purchase->id.'-'.$member->member_id.'-20261010',
            'recovery_adjustment'
        );
        $premiumPurchase = $this->purchase($member, $package);
        $premiumAdjustment = $this->accrual(
            $premiumPurchase,
            $member,
            'PLVL-PREM-'.$premiumPurchase->id.'-'.$member->member_id.'-20261010',
            'recovery_adjustment'
        );
        $this->assertSame(2, PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->where('member_id', $member->member_id)
            ->whereDate('business_date', '2026-10-10')
            ->count());

        $migration->up();
        $this->assertSame('base', $base->fresh()->accrual_type);
        $this->assertSame('recovery_adjustment', $adjustment->fresh()->accrual_type);
        $this->assertSame('0.1200', $correction->fresh()->commission_pool);
        $this->assertSame(1, PackageRoiAccrual::query()->count());
        $this->assertSame('0.5000', PackageRoiAccrual::query()->firstOrFail()->amount);
        $this->assertSame(1, WalletLedgerEntry::query()->count());
        $this->assertSame('0.0100', WalletLedgerEntry::query()->firstOrFail()->amount);
        $this->assertTrue(Schema::hasIndex('package_level_accruals', 'package_level_accruals_reference_unique', 'unique'));
        $this->assertTrue(Schema::hasIndex('package_level_accruals', 'package_level_accruals_idempotency_key_unique', 'unique'));
        $this->assertTrue(DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'package_level_accruals')
            ->where('COLUMN_NAME', 'package_purchase_id')
            ->where('REFERENCED_TABLE_NAME', 'package_purchases')
            ->exists());

        $this->assertDuplicateRejected($this->accrualAttributes($purchase, $member, 'duplicate-base', 'base'));
        $this->assertDuplicateRejected($this->accrualAttributes($purchase, $member, 'duplicate-adjustment', 'recovery_adjustment'));

        Schema::table('package_level_accruals', function (Blueprint $table): void {
            $table->dropUnique('package_level_purchase_member_date_type_unique');
            $table->dropColumn('accrual_type');
            $table->index(
                ['package_purchase_id', 'member_id', 'business_date'],
                'package_level_purchase_member_date_idx'
            );
        });
        $migration->up();
        $this->assertSame('base', $base->fresh()->accrual_type);
        $this->assertSame('recovery_adjustment', $adjustment->fresh()->accrual_type);
        $this->assertSame('recovery_adjustment', $premiumAdjustment->fresh()->accrual_type);
        $this->assertTrue(Schema::hasIndex('package_level_accruals', 'package_level_purchase_member_date_type_unique', 'unique'));
        $this->assertFalse(Schema::hasIndex('package_level_accruals', 'package_level_purchase_member_date_idx'));
        $this->assertSame(3, PackageLevelAccrual::query()->count());
    }

    private function fixtures(): array
    {
        $member = Member::query()->create([
            'member_id' => 'MIGREC001',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin Root',
            'member_name' => 'Migration Recipient',
            'mobile_no' => '9900000011',
            'email' => 'migration-recipient@example.test',
            'status' => 'active',
            'password' => bcrypt('password'),
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
        $package = Package::query()->create([
            'code' => 'MIG-LEVEL-50',
            'package_type' => Package::TYPE_TOUR_ROI,
            'name' => 'Migration Test Package',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'roi_eligible' => false,
            'auto_roi_enabled' => false,
            'level_commission_eligible' => true,
            'is_active' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
        ]);
        $purchase = $this->purchase($member, $package);

        return [$package, $member, $purchase];
    }

    private function purchase(Member $member, Package $package): PackagePurchase
    {
        return PackagePurchase::query()->create([
            'reference' => 'PUR-'.Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_code' => $package->code,
            'package_name' => $package->name,
            'package_type' => $package->package_type,
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-'.Str::uuid(),
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => '2026-10-01 10:00:00',
            'reviewed_at' => '2026-10-01 10:00:00',
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
        ]);
    }

    private function accrual(
        PackagePurchase $purchase,
        Member $member,
        string $reference,
        string $accrualType
    ): PackageLevelAccrual {
        return PackageLevelAccrual::query()->create($this->accrualAttributes(
            $purchase,
            $member,
            $reference,
            $accrualType
        ));
    }

    private function accrualAttributes(
        PackagePurchase $purchase,
        Member $member,
        string $reference,
        string $accrualType
    ): array {
        return [
            'reference' => $reference,
            'idempotency_key' => (string) Str::uuid(),
            'accrual_type' => $accrualType,
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'member_name' => $member->member_name,
            'from_member_id' => $purchase->member_id,
            'from_member_name' => $member->member_name,
            'level' => 1,
            'package_code' => $purchase->package_code,
            'package_name' => $purchase->package_name,
            'business_date' => '2026-10-10',
            'pool_amount' => '0.1200',
            'rate_percentage' => '25.0000',
            'amount' => '0.0100',
            'status' => 'accrued',
        ];
    }

    private function assertDuplicateRejected(array $attributes): void
    {
        try {
            PackageLevelAccrual::query()->create($attributes);
            $this->fail('A duplicate classified accrual was accepted.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }
}
