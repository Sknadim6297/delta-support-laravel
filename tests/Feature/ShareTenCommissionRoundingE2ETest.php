<?php

namespace Tests\Feature;

use App\Models\FinancialControl;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Services\ClientChartPlanActivation;
use App\Services\PackageIncomeAccrual;
use App\Services\PackageIncomePolicy;
use App\Services\PackagePurchaseService;
use App\Services\SevenPackageLevelIncomeActivation;
use App\Services\WalletBalanceReconciliation;
use App\Support\CommissionPoolDailyAllocation;
use App\Support\PackageValidityDisplay;
use App\Support\SevenPackageLevelIncome;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * Targeted DST-RY-007 day-index balanced rounding + Level Income E2E.
 * Does not re-audit the other six packages.
 */
class ShareTenCommissionRoundingE2ETest extends TestCase
{
    use RefreshDatabase;

    private const APPROVAL_AT = '2026-12-01 10:00:00';

    private const TZ = 'Asia/Kolkata';

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_share10_day_index_balanced_matrix_totals(): void
    {
        $matrix = SevenPackageLevelIncome::share10RoundingReconciliation();
        $this->assertSame(CommissionPoolDailyAllocation::POLICY_DAY_INDEX_BALANCED, $matrix['rounding_policy']);
        $this->assertSame('0.0250', $matrix['pool']);
        $this->assertSame('0.0243', $matrix['truncated_daily_sum']);
        $this->assertSame('9.7200', $matrix['truncated_full_duration_sum']);
        $this->assertSame('0.0250', $matrix['daily_sum']);
        $this->assertSame('0.0250', $matrix['sample_day_0_sum']);
        $this->assertSame('0.0250', $matrix['sample_day_1_sum']);
        $this->assertSame(400, $matrix['days_matching_pool']);
        $this->assertSame('10.0000', $matrix['full_duration_sum']);
        $this->assertSame('0.0000', $matrix['duration_shortfall']);
        $this->assertFalse($matrix['exceeds_chart_total']);
        $this->assertTrue($matrix['retry_identical']);
        $this->assertFalse($matrix['activation_blocked']);
        $this->assertNotSame($matrix['sample_day_0'], $matrix['sample_day_1'], 'Day-index schedule must vary across days');

        $expectedDuration = [
            1 => '2.5000',
            2 => '1.2500',
            3 => '0.7500',
            4 => '0.5000',
            5 => '0.2500',
            6 => '0.2500',
            7 => '0.2500',
            8 => '0.2500',
            9 => '0.2500',
            10 => '0.2500',
            11 => '0.2500',
            12 => '0.2500',
            13 => '0.2500',
            14 => '0.2500',
            15 => '0.2500',
            16 => '0.2500',
            17 => '0.2500',
            18 => '0.5000',
            19 => '0.5000',
            20 => '0.7500',
        ];
        foreach ($expectedDuration as $level => $amount) {
            $this->assertSame($amount, $matrix['duration_by_level'][$level], 'duration level '.$level);
            $this->assertSame($amount, $matrix['expected_duration_by_level'][$level], 'expected level '.$level);
        }

        $this->assertSame(
            SevenPackageLevelIncome::share10DailyAllocationForDay(0),
            SevenPackageLevelIncome::share10DailyAllocationForDay(0)
        );
        $this->assertContains(SevenPackageLevelIncome::SHARE_10_CODE, SevenPackageLevelIncome::activatableCodes());
        $this->assertFalse((bool) config('deltasupport.client_chart_plan.seven_package_level_income_authorized'));
        $this->assertFalse((bool) config('deltasupport.associate_commission.posting_enabled'));
    }

    public function test_share10_level_income_sqlite_isolated(): void
    {
        $report = $this->runShare10Scenario();
        $this->assertShare10Scenario($report);
    }

    public function test_share10_level_income_mariadb_when_available(): void
    {
        $dbName = 'delta_support_e2e_share10_'.substr(md5((string) microtime(true)), 0, 8);
        try {
            $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (PDOException $exception) {
            $this->markTestSkipped('MariaDB unavailable: '.$exception->getMessage());
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => [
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
            'deltasupport.legacy_financial_actions' => true,
        ]);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');

        try {
            Artisan::call('migrate', ['--force' => true]);
            $report = $this->runShare10Scenario();
            $this->assertShare10Scenario($report);
            $this->assertStringContainsString('delta_support_e2e_share10_', (string) $report['database']);
        } finally {
            try {
                $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
            } catch (PDOException) {
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runShare10Scenario(): array
    {
        $admin = User::factory()->create(['is_admin' => true]);
        PaymentSetting::current()->update([
            'currency_label' => 'USDT',
            'network' => 'test',
            'receiving_address' => 'share10-e2e-address',
            'qr_image_path' => 'payment-qr/e2e.webp',
            'instructions' => PaymentSetting::USDT_INSTRUCTION,
            'is_enabled' => true,
        ]);

        $gold = Package::query()->create([
            'code' => 'DST-ROI-002',
            'name' => 'GOLD PACKAGE',
            'price_usd' => '100.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => false,
            'level_commission_eligible' => true,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 2,
            'duration' => '800 days',
        ]);
        $silver = Package::query()->create([
            'code' => 'DST-TOUR-001',
            'name' => 'SILVER PACKAGE',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR_ROI,
            'roi_eligible' => true,
            'auto_roi_enabled' => false,
            'level_commission_eligible' => true,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 1,
            'duration' => '900 days',
        ]);
        Package::query()->updateOrCreate(['code' => 'DST-RY-007'], [
            'name' => 'Delta Share $10 Package',
            'price_usd' => '10.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR,
            'roi_eligible' => false,
            'auto_roi_enabled' => false,
            'level_commission_eligible' => false,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 7,
            'duration' => '3 years',
            'validity_duration' => 3,
            'validity_unit' => PackageValidityDisplay::UNIT_YEARS,
        ]);
        foreach ([
            ['DST-TOUR-003', '500.0000', 3],
            ['DST-TOUR-004', '1000.0000', 4],
            ['DST-TOUR-005', '5000.0000', 5],
            ['DST-RY-006', '50.0000', 6],
        ] as [$code, $price, $sort]) {
            Package::query()->updateOrCreate(['code' => $code], [
                'name' => $code,
                'price_usd' => $price,
                'denomination' => 'USDT',
                'package_type' => str_starts_with($code, 'DST-RY') ? Package::TYPE_TOUR : Package::TYPE_TOUR_ROI,
                'roi_eligible' => ! str_starts_with($code, 'DST-RY'),
                'auto_roi_enabled' => false,
                'level_commission_eligible' => ! str_starts_with($code, 'DST-RY'),
                'is_active' => true,
                'purchase_available' => true,
                'income_source' => Package::INCOME_SOURCE_LEGACY,
                'sort_order' => $sort,
                'duration' => '3 years',
                'validity_duration' => 3,
                'validity_unit' => PackageValidityDisplay::UNIT_YEARS,
            ]);
        }

        $root = $this->member('ST666666', 'ST666666', 'Root');
        $uplines = [];
        $parent = $root->member_id;
        $purchases = app(PackagePurchaseService::class);
        for ($level = 20; $level >= 1; $level--) {
            $id = 'ST10U'.str_pad((string) $level, 2, '0', STR_PAD_LEFT);
            $upline = $this->member($id, $parent, 'U'.$level);
            $this->approve($purchases, $upline, $gold, $admin, 'U'.$level, '2026-10-15 09:00:00');
            for ($d = 1; $d <= 5; $d++) {
                $direct = $this->member($id.'D'.$d, $upline->member_id, 'D'.$d);
                $this->approve($purchases, $direct, $silver, $admin, 'U'.$level.'D'.$d, '2026-11-01 09:00:00');
            }
            $uplines[$level] = $upline;
            $parent = $upline->member_id;
        }
        $cursor = $root->member_id;
        for ($level = 20; $level >= 1; $level--) {
            Member::query()->where('member_id', $uplines[$level]->member_id)->update(['sponsor_id' => $cursor]);
            $uplines[$level]->refresh();
            $cursor = $uplines[$level]->member_id;
        }
        $buyer = $this->member('ST10BUY1', $uplines[1]->member_id, 'Buyer');

        $fc = FinancialControl::current();
        $fc->financial_automation_armed = true;
        $fc->financial_emergency_stop = false;
        $fc->save();

        config([
            'deltasupport.client_chart_plan.activation_authorized' => true,
            'deltasupport.client_chart_plan.seven_package_level_income_authorized' => true,
            'deltasupport.package_income.enabled' => true,
            'deltasupport.package_income.tour_posting_authorized' => true,
            'deltasupport.associate_commission.posting_enabled' => false,
        ]);
        app(ClientChartPlanActivation::class)->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);
        $activation = app(SevenPackageLevelIncomeActivation::class)->applyFutureOnly(
            $admin,
            SevenPackageLevelIncome::CONFIRM
        );
        config([
            'deltasupport.client_chart_plan.activation_authorized' => false,
            'deltasupport.client_chart_plan.seven_package_level_income_authorized' => false,
        ]);

        $share = Package::query()->where('code', 'DST-RY-007')->firstOrFail();
        $purchase = $this->approve($purchases, $buyer, $share, $admin, 'SHARE10', self::APPROVAL_AT);
        $policy = app(PackageIncomePolicy::class);
        $first = $policy->firstAccrualDate($purchase);
        $this->assertNotNull($first);
        $this->assertSame('2026-12-10', $first->toDateString());

        $accrual = app(PackageIncomeAccrual::class);
        $day1 = $first->toDateString();
        $expectedDay0 = SevenPackageLevelIncome::share10DailyAllocationForDay(0);
        CarbonImmutable::setTestNow(CarbonImmutable::parse($day1.' 00:30:00', self::TZ));
        $accrual->runIsolatedForMember($day1, $buyer->member_id, false);

        $rows = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $day1)
            ->orderBy('level')
            ->get();
        $postedSum = '0.0000';
        foreach ($expectedDay0 as $level => $amount) {
            $row = $rows->firstWhere('level', $level);
            $this->assertNotNull($row, 'missing level '.$level);
            $this->assertSame($amount, bcadd((string) $row->amount, '0', 4));
            $this->assertSame($uplines[$level]->member_id, $row->member_id);
            $postedSum = bcadd($postedSum, $amount, 4);
        }
        $this->assertSame('0.0250', $postedSum);
        $this->assertSame(0, PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count());

        $beforeDup = $rows->count();
        $accrual->runIsolatedForMember($day1, $buyer->member_id, false);
        $afterDup = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $day1)
            ->count();
        $this->assertSame($beforeDup, $afterDup);

        // Day index 1 — different allocation, still 0.0250; calendar index (not success count).
        $day2 = $first->addDay()->toDateString();
        $expectedDay1 = SevenPackageLevelIncome::share10DailyAllocationForDay(1);
        $this->assertNotSame($expectedDay0, $expectedDay1);
        CarbonImmutable::setTestNow(CarbonImmutable::parse($day2.' 00:30:00', self::TZ));
        $accrual->runIsolatedForMember($day2, $buyer->member_id, false);
        $day2Rows = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $day2)
            ->get();
        $day2Sum = '0.0000';
        foreach ($expectedDay1 as $level => $amount) {
            $row = $day2Rows->firstWhere('level', $level);
            $this->assertSame($amount, bcadd((string) $row->amount, '0', 4), 'day2 level '.$level);
            $day2Sum = bcadd($day2Sum, $amount, 4);
        }
        $this->assertSame('0.0250', $day2Sum);

        $day400 = $first->addDays(399)->toDateString();
        $expectedDay399 = SevenPackageLevelIncome::share10DailyAllocationForDay(399);
        CarbonImmutable::setTestNow(CarbonImmutable::parse($day400.' 00:30:00', self::TZ));
        $accrual->runIsolatedForMember($day400, $buyer->member_id, false);
        $day400Rows = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $day400)
            ->get();
        $this->assertCount(20, $day400Rows);
        foreach ($expectedDay399 as $level => $amount) {
            $row = $day400Rows->firstWhere('level', $level);
            $this->assertSame($amount, bcadd((string) $row->amount, '0', 4), 'day400 level '.$level);
        }

        $day401 = $first->addDays(400)->toDateString();
        $before401 = PackageLevelAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        CarbonImmutable::setTestNow(CarbonImmutable::parse($day401.' 00:30:00', self::TZ));
        $accrual->runIsolatedForMember($day401, $buyer->member_id, false);
        $after401 = PackageLevelAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        $this->assertSame($before401, $after401);

        $upline1 = $uplines[1]->fresh();
        $uplineRecon = app(WalletBalanceReconciliation::class)->inspect($upline1);

        return [
            'database' => (string) DB::connection()->getDatabaseName(),
            'activation' => $activation,
            'first_day' => $day1,
            'day_400' => $day400,
            'posted_daily_sum' => $postedSum,
            'day2_sum' => $day2Sum,
            'roi_rows' => PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count(),
            'duplicate_ok' => $beforeDup === $afterDup,
            'day_401_new' => $after401 - $before401,
            'upline1_working_variance' => $uplineRecon['working']['variance'] ?? null,
            'gates' => [
                'seven_package' => (bool) config('deltasupport.client_chart_plan.seven_package_level_income_authorized'),
                'associate' => (bool) config('deltasupport.associate_commission.posting_enabled'),
            ],
            'definition' => $policy->definitionForPurchase($purchase->fresh(['incomeTerm'])),
            'duration' => SevenPackageLevelIncome::share10DurationEntitlements(),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function assertShare10Scenario(array $report): void
    {
        $this->assertContains('DST-RY-007', $report['activation']['activated']);
        $this->assertSame('0.0250', $report['posted_daily_sum']);
        $this->assertSame('0.0250', $report['day2_sum']);
        $this->assertSame(0, $report['roi_rows']);
        $this->assertTrue($report['duplicate_ok']);
        $this->assertSame(0, $report['day_401_new']);
        $this->assertSame('0.0000', bcadd((string) $report['upline1_working_variance'], '0', 4));
        $this->assertFalse($report['gates']['seven_package']);
        $this->assertFalse($report['gates']['associate']);
        $this->assertTrue(! empty($report['definition']['commission_only']));
        $this->assertSame('0.0250', bcadd((string) $report['definition']['commission_pool'], '0', 4));
        $this->assertNull($report['definition']['roi_daily'] ?? null);
        $this->assertSame('2.5000', $report['duration'][1]);
        $this->assertSame('1.2500', $report['duration'][2]);
        $this->assertSame('0.7500', $report['duration'][20]);
    }

    private function approve(
        PackagePurchaseService $purchases,
        Member $member,
        Package $package,
        User $admin,
        string $suffix,
        string $at
    ): PackagePurchase {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($at, self::TZ));
        $purchase = $purchases->submit($member, $package, 'S10'.$suffix.Str::upper(Str::random(3)), (string) Str::uuid());
        $purchases->approve($purchase, $admin);

        return $purchase->fresh(['incomeTerm']);
    }

    private function member(string $memberId, string $sponsorId, string $name): Member
    {
        return Member::query()->firstOrCreate(['member_id' => $memberId], [
            'sponsor_id' => $sponsorId,
            'sponsor_name' => 'Sponsor',
            'member_name' => $name,
            'mobile_no' => substr(preg_replace('/\D/', '', $memberId).'0000000000', 0, 10),
            'email' => strtolower($memberId).'@share10.isolated.test',
            'status' => 'active',
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
    }
}
