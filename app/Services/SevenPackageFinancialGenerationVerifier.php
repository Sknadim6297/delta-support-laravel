<?php

namespace App\Services;

use App\Models\FinancialControl;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeActivation;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Support\PackageExactReturn;
use App\Support\PackageValidityDisplay;
use App\Support\SevenPackageLevelIncome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Isolated end-to-end verifier for all seven catalog packages.
 * Intended for disposable SQLite / non-production DBs only.
 * Does not change production gates permanently; callers may override config for the run.
 */
class SevenPackageFinancialGenerationVerifier
{
    public const APPROVAL_AT = '2026-12-01 10:00:00';

    public const TZ = 'Asia/Kolkata';

    public const UPLINE_DEPTH = 20;

    /** @var callable(string): void */
    private $progress;

    private string $buyerMemberId = '';

    public function __construct(
        private readonly ClientChartPlanActivation $chartActivation,
        private readonly SevenPackageLevelIncomeActivation $sevenPackageActivation,
        private readonly PackagePurchaseService $purchases,
        private readonly PackageIncomePolicy $policy,
        private readonly PackageIncomeAccrual $accrual,
        private readonly FinancialHistoryQuery $history,
        private readonly WalletBalanceReconciliation $reconcile,
        private readonly AssociateCommissionStructure $associate,
        private readonly AssociateCommissionCalculator $associateCalc,
        private readonly ReferralLevelEligibility $eligibility,
        private readonly ProductionDatabaseTarget $targets,
    ) {
        $this->progress = static function (string $line): void {};
    }

    /**
     * @param  callable(string): void  $progress
     * @return array<string, mixed>
     */
    public function run(callable $progress): array
    {
        $this->progress = $progress;
        $this->assertIsolatedDatabase();

        $this->log('Phase 1 — isolated schema ready; seeding seven-package cohort');
        $admin = $this->admin();
        $this->enablePayments();
        $this->seedPackages($admin);
        $hierarchy = $this->seedHierarchy($admin);
        $buyer = $hierarchy['buyer'];
        $uplines = $hierarchy['uplines'];
        $this->buyerMemberId = $buyer->member_id;

        $this->armIsolatedFinancialControls();
        $this->authorizeTourFloorForIsolatedRun();

        config([
            'deltasupport.client_chart_plan.activation_authorized' => true,
            'deltasupport.client_chart_plan.seven_package_level_income_authorized' => true,
            'deltasupport.package_income.enabled' => true,
            'deltasupport.package_income.tour_posting_authorized' => true,
            'deltasupport.associate_commission.posting_enabled' => false,
            'deltasupport.associate_commission.snapshot_on_approval' => false,
        ]);
        $activation = $this->chartActivation->activateFutureOnly($admin, ClientChartPlanActivation::CONFIRM);
        $this->log('Client chart activated for: '.implode(', ', $activation['activated'] ?? []));
        $this->log('Client chart skipped: '.implode(', ', $activation['skipped'] ?? []));

        $seven = $this->sevenPackageActivation->applyFutureOnly($admin, SevenPackageLevelIncome::CONFIRM);
        $this->log('Seven-package LI activated: '.implode(', ', $seven['activated'] ?? []));
        $this->log('Seven-package LI blocked: '.implode(', ', $seven['blocked'] ?? []));

        // Restore production-default gate values in config after using test-only overrides for activation.
        // Runtime posting for this isolated DB still uses FinancialControl arm + tour floor created above.
        config([
            'deltasupport.client_chart_plan.activation_authorized' => false,
            'deltasupport.client_chart_plan.seven_package_level_income_authorized' => false,
        ]);

        $purchased = $this->purchaseAndApproveAll($buyer, $admin);
        $this->log('Approved purchases: '.count($purchased));

        $unlockLadder = $this->verifyUnlockLadder($admin, $hierarchy['root']);

        $rows = [];
        foreach ($purchased as $code => $purchase) {
            $rows[$code] = $this->verifyPackage($code, $purchase, $uplines, $buyer);
        }

        $assocPreview = $this->associatePreviewOnly($purchased['DST-RY-007'] ?? null);
        $gates = $this->gateSnapshot();
        $share10Rounding = SevenPackageLevelIncome::share10RoundingReconciliation();

        $this->log('Phase 5 — building package-wise report');

        return [
            'database' => (string) DB::connection()->getDatabaseName(),
            'connection' => (string) DB::getDefaultConnection(),
            'mutates_production' => false,
            'approval_at' => self::APPROVAL_AT,
            'chart_wait_days' => (int) config('deltasupport.client_chart_plan.wait_days', 9),
            'legacy_wait_days' => (int) config('deltasupport.package_income.wait_days', 10),
            'upline_depth' => self::UPLINE_DEPTH,
            'scheduler' => [
                'command' => 'financial:daily',
                'time' => (string) config('deltasupport.scheduler.financial_time', '00:10'),
                'timezone' => (string) config('deltasupport.package_income.timezone', self::TZ),
                'unchanged' => true,
            ],
            'seven_package_activation' => [
                'activated' => $seven['activated'] ?? [],
                'blocked' => $seven['blocked'] ?? [],
            ],
            'packages' => $rows,
            'unlock_ladder' => $unlockLadder,
            'share_10_rounding' => $share10Rounding,
            'associate_share_10_preview' => $assocPreview,
            'gates_after_run' => $gates,
            'unresolved' => $this->unresolvedRules($rows, $assocPreview, $share10Rounding),
        ];
    }

    private function assertIsolatedDatabase(): void
    {
        $name = strtolower(trim((string) DB::connection()->getDatabaseName()));
        if ($name === '' || $name === ':memory:') {
            $this->log('Using disposable in-memory SQLite (schema from migrations).');

            return;
        }
        if ($this->targets->isProtected($name)) {
            throw new RuntimeException('Refused. Database '.$name.' is protected. No verification purchases were created.');
        }
        if (in_array($name, ['delta_support_server', 'delta_support_db', 'delta_support_production'], true)) {
            throw new RuntimeException('Refused. Database '.$name.' looks like production. Nothing was written.');
        }
        $this->log('Using isolated database: '.$name);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'name' => 'E2E Verifier Admin']);
    }

    private function enablePayments(): void
    {
        PaymentSetting::current()->update([
            'currency_label' => 'USDT',
            'network' => 'Admin selected network',
            'receiving_address' => 'e2e-isolated-public-address',
            'qr_image_path' => 'payment-qr/e2e.webp',
            'instructions' => PaymentSetting::USDT_INSTRUCTION,
            'is_enabled' => true,
        ]);
    }

    private function seedPackages(User $admin): void
    {
        foreach (PackageExactReturn::clientChart() as $i => $chart) {
            Package::query()->create([
                'code' => $chart['code'],
                'name' => strtoupper($chart['name']).' PACKAGE',
                'price_usd' => $chart['price'],
                'denomination' => 'USDT',
                'package_type' => Package::TYPE_TOUR_ROI,
                'roi_eligible' => true,
                'auto_roi_enabled' => true,
                'level_commission_eligible' => (bool) $chart['level_commission_eligible'],
                'is_active' => true,
                'purchase_available' => true,
                'income_source' => Package::INCOME_SOURCE_LEGACY,
                'sort_order' => $i + 1,
                'duration' => $chart['days'].' days',
            ]);
        }

        Package::query()->create([
            'code' => 'DST-RY-006',
            'name' => 'DELTA SHARE',
            'price_usd' => '50.0000',
            'denomination' => 'USDT',
            'package_type' => Package::TYPE_TOUR,
            'roi_eligible' => false,
            'auto_roi_enabled' => false,
            'level_commission_eligible' => false,
            'is_active' => true,
            'purchase_available' => true,
            'income_source' => Package::INCOME_SOURCE_LEGACY,
            'sort_order' => 6,
            'duration' => '3 years',
            'validity_duration' => 3,
            'validity_unit' => PackageValidityDisplay::UNIT_YEARS,
        ]);

        // Prefer migration identity if present; otherwise create catalog row for isolated DB.
        if (! Package::query()->where('code', 'DST-RY-007')->exists()) {
            Package::query()->create([
                'code' => 'DST-RY-007',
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
                'benefits' => 'Display ₹1,050 · Chart return 30 USDT (₹3,000)',
                'validity_duration' => 3,
                'validity_unit' => PackageValidityDisplay::UNIT_YEARS,
            ]);
        }

        $this->log('Catalog seeded: '.Package::query()->orderBy('sort_order')->pluck('code')->implode(', '));
    }

    /**
     * 20-deep upline: root ← U20 ← … ← U1 ← buyer.
     * Each Ui is recipient-eligible (Gold) with 5 qualifying Silver directs → unlock 20.
     *
     * @return array{root: Member, buyer: Member, uplines: array<int, Member>, directs: list<Member>}
     */
    private function seedHierarchy(User $admin): array
    {
        $root = $this->member('ST666666', 'ST666666', 'Admin Root');
        $gold = Package::query()->where('code', 'DST-ROI-002')->firstOrFail();
        $silver = Package::query()->where('code', 'DST-TOUR-001')->firstOrFail();

        /** @var array<int, Member> $uplines level => member */
        $uplines = [];
        $directs = [];
        $parentId = $root->member_id;

        // Seed deepest first so sponsor_id chain is ready: U20 under root, then U19 under U20, …
        for ($level = self::UPLINE_DEPTH; $level >= 1; $level--) {
            $id = 'STE2EU'.str_pad((string) $level, 2, '0', STR_PAD_LEFT);
            $upline = $this->member($id, $parentId, 'Upline L'.$level);
            $this->submitAndApprove($upline, $gold, $admin, 'U'.$level.'ACT', '2026-10-15 09:00:00');
            for ($d = 1; $d <= 5; $d++) {
                $direct = $this->member(
                    'STE2EU'.str_pad((string) $level, 2, '0', STR_PAD_LEFT).'D'.$d,
                    $upline->member_id,
                    'U'.$level.' Direct '.$d
                );
                $directs[] = $direct;
                $this->submitAndApprove($direct, $silver, $admin, 'U'.$level.'D'.$d, '2026-11-01 09:00:00');
            }
            $uplines[$level] = $upline;
            $parentId = $upline->member_id;
        }

        // Re-link chain correctly: after loop parentId is U1; but U20's sponsor is root, U19's should be U20…
        // Rebuild sponsor links from U20→root down to U1→U2.
        $cursorSponsor = $root->member_id;
        for ($level = self::UPLINE_DEPTH; $level >= 1; $level--) {
            Member::query()->where('member_id', $uplines[$level]->member_id)->update(['sponsor_id' => $cursorSponsor]);
            $uplines[$level]->refresh();
            $cursorSponsor = $uplines[$level]->member_id;
        }

        $buyer = $this->member('STE2EBUY1', $uplines[1]->member_id, 'E2E Buyer');
        $this->log('Hierarchy: root → U20…U1 (each unlock=20) → buyer STE2EBUY1');

        return [
            'root' => $root,
            'buyer' => $buyer,
            'uplines' => $uplines,
            'directs' => $directs,
            'sponsor' => $uplines[1],
        ];
    }

    /**
     * @return array<string, PackagePurchase>
     */
    private function purchaseAndApproveAll(Member $buyer, User $admin): array
    {
        $codes = [
            'DST-TOUR-001',
            'DST-ROI-002',
            'DST-TOUR-003',
            'DST-TOUR-004',
            'DST-TOUR-005',
            'DST-RY-006',
            'DST-RY-007',
        ];
        $out = [];
        foreach ($codes as $i => $code) {
            $package = Package::query()->where('code', $code)->firstOrFail();
            $purchase = $this->submitAndApprove(
                $buyer,
                $package,
                $admin,
                'BUY'.$code,
                self::APPROVAL_AT
            );
            $this->log(sprintf(
                'Approved %s id=%d price=%s plan=%s wait=%s first=%s',
                $code,
                $purchase->id,
                $purchase->price_usd,
                $purchase->package_plan_version_id ?: 'none',
                (string) ($purchase->incomeTerm?->wait_days ?? 'n/a'),
                optional($this->policy->firstAccrualDate($purchase))?->toDateString() ?? 'n/a'
            ));
            $out[$code] = $purchase->fresh(['incomeTerm']);
        }

        return $out;
    }

    /**
     * @param  array<int, Member>  $uplines
     * @return array<string, mixed>
     */
    private function verifyPackage(string $code, PackagePurchase $purchase, array $uplines, Member $buyer): array
    {
        $this->log("Phase 2/4 — verifying {$code}");
        $chart = collect(PackageExactReturn::clientChart())->firstWhere('code', $code);
        $seven = SevenPackageLevelIncome::packages()[$code] ?? null;
        $isShare = in_array($code, ['DST-RY-006', 'DST-RY-007'], true);
        $expectedDaily = $isShare ? null : (string) $chart['roi_daily'];
        $expectedDays = $isShare ? null : (int) $chart['days'];
        $expectedCap = $isShare ? null : (string) $chart['total_return_cap'];
        $expectedLi = $seven !== null && $seven['level_commission_eligible']
            ? ['pool' => (string) $seven['commission_pool'], 'days' => (int) $seven['commission_days'], 'blocked' => (bool) $seven['activation_blocked']]
            : null;

        $first = $this->policy->firstAccrualDate($purchase);
        $definition = $this->policy->definitionForPurchase($purchase);
        $runtimeDaily = $definition['roi_daily'] ?? null;
        $runtimeDays = isset($definition['roi_days']) ? (int) $definition['roi_days'] : null;

        $row = [
            'package_code' => $code,
            'package_name' => (string) $purchase->package_name,
            'price_usdt' => bcadd((string) $purchase->price_usd, '0', 4),
            'purchase_id' => (int) $purchase->id,
            'approval_at' => optional($purchase->reviewed_at)?->timezone(self::TZ)->toDateTimeString(),
            'first_eligible_date' => $first?->toDateString(),
            'expected_daily_roi' => $expectedDaily,
            'actual_definition_daily_roi' => $runtimeDaily === null ? null : bcadd((string) $runtimeDaily, '0', 4),
            'expected_roi_days' => $expectedDays,
            'actual_roi_days' => $runtimeDays,
            'expected_total_return' => $expectedCap,
            'expected_level_income' => $expectedLi,
            'status' => 'PASS',
            'notes' => [],
            'scheduler' => [],
            'wallet' => [],
            'duplicate_prevention' => null,
            'level_income' => null,
        ];

        if ($isShare) {
            return $this->verifySharePackage($row, $purchase, $code, $uplines, $expectedLi, $first);
        }

        if ($expectedDaily === null || $first === null) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Missing chart expectation or first eligible date.';

            return $row;
        }

        if ($runtimeDaily === null || bccomp(bcadd((string) $runtimeDaily, '0', 4), $expectedDaily, 4) !== 0) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Runtime ROI daily mismatch vs client chart.';
        }
        if ($runtimeDays !== $expectedDays) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Runtime ROI days mismatch vs client chart.';
        }

        $wait = (int) ($purchase->incomeTerm?->wait_days ?? config('deltasupport.client_chart_plan.wait_days', 9));
        if ($wait !== 9) {
            $row['status'] = 'FAIL';
            $row['notes'][] = "Expected chart wait_days=9, got {$wait}.";
        }

        // Before first day — no ROI for this purchase on that business date.
        $before = $first->subDay()->toDateString();
        $this->runDaily($before);
        $beforeCount = PackageRoiAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $before)
            ->count();
        if ($beforeCount !== 0) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'ROI posted before first eligible day.';
        }

        $generated = [];
        for ($i = 0; $i < 3; $i++) {
            $day = $first->addDays($i)->toDateString();
            $result = $this->runDaily($day);
            $accrual = PackageRoiAccrual::query()
                ->where('package_purchase_id', $purchase->id)
                ->whereDate('business_date', $day)
                ->first();
            $amount = $accrual ? bcadd((string) $accrual->amount, '0', 4) : null;
            $generated[$day] = $amount;
            $row['scheduler'][$day] = [
                'roi_records' => $result['roi_records'],
                'amount' => $amount,
            ];
            if ($amount === null || bccomp($amount, $expectedDaily, 4) !== 0) {
                // Final-day amount only applies on last day; first three should be fixed daily.
                $row['status'] = 'FAIL';
                $row['notes'][] = "Day {$day} generated {$amount}, expected {$expectedDaily}.";
            }
        }

        // Duplicate same day.
        $dupDay = $first->toDateString();
        $beforeDup = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->whereDate('business_date', $dupDay)->count();
        $dup = $this->runDaily($dupDay);
        $afterDup = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->whereDate('business_date', $dupDay)->count();
        $row['duplicate_prevention'] = $beforeDup === 1 && $afterDup === 1 && ($dup['roi_records'] === 0 || $afterDup === $beforeDup)
            ? 'PASS'
            : 'FAIL';
        if ($row['duplicate_prevention'] === 'FAIL') {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Duplicate business date posted again.';
        }

        // Final eligible day (exact-cap final day amount).
        $finalDay = $first->addDays($expectedDays - 1)->toDateString();
        $finalExpected = bcadd((string) $chart['final_day_amount'], '0', 4);
        $this->runDaily($finalDay);
        $finalAccrual = PackageRoiAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $finalDay)
            ->first();
        $finalActual = $finalAccrual ? bcadd((string) $finalAccrual->amount, '0', 4) : null;
        $row['final_day'] = ['date' => $finalDay, 'expected' => $finalExpected, 'actual' => $finalActual];
        if ($finalActual === null || bccomp($finalActual, $finalExpected, 4) !== 0) {
            $row['status'] = 'FAIL';
            $row['notes'][] = "Final day {$finalDay} generated {$finalActual}, expected {$finalExpected}.";
        }

        // Expiry day after final — no new ROI for this purchase.
        $expired = $first->addDays($expectedDays)->toDateString();
        $countBeforeExpiry = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        $this->runDaily($expired);
        $countAfterExpiry = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        $row['expiry_day'] = ['date' => $expired, 'new_rows' => $countAfterExpiry - $countBeforeExpiry];
        if ($countAfterExpiry !== $countBeforeExpiry) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'ROI posted after schedule expiry.';
        }

        // Wallet / history / reconcile for buyer (ROI only portion for this purchase).
        $buyer->refresh();
        $roiSum = (string) PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->sum('amount');
        $historyTotal = $this->history->roiTotal($buyer->member_id);
        $recon = $this->reconcile->inspect($buyer);
        $row['wallet'] = [
            'working_wallet' => bcadd((string) $buyer->working_wallet_amount, '0', 4),
            'purchase_roi_sum' => bcadd($roiSum, '0', 4),
            'member_roi_history_total' => $historyTotal,
            'working_variance' => $recon['working']['variance'] ?? null,
        ];
        if (($recon['working']['variance'] ?? null) !== null && bccomp((string) $recon['working']['variance'], '0', 4) !== 0) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Working wallet reconcile variance '.$recon['working']['variance'];
        }

        // Level Income L1–L20 + day 400/401 window
        $row['level_income'] = $this->verifyLevelIncome($code, $purchase, $uplines, $expectedLi, $first);

        if (($row['level_income']['status'] ?? null) === 'FAIL') {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Level Income: '.($row['level_income']['reason'] ?? 'failed');
        } elseif (($row['level_income']['status'] ?? null) === 'BLOCKED') {
            $row['notes'][] = 'Level Income blocked: '.($row['level_income']['reason'] ?? 'blocked');
        }

        $row['actual_generated_roi_sample'] = $generated;
        $row['notes'][] = 'ROI sample days: '.implode(', ', array_keys($generated));

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, Member>  $uplines
     * @param  array{pool: string, days: int, blocked?: bool}|null  $expectedLi
     * @return array<string, mixed>
     */
    private function verifySharePackage(
        array $row,
        PackagePurchase $purchase,
        string $code,
        array $uplines,
        ?array $expectedLi,
        ?CarbonImmutable $first
    ): array {
        $row['first_eligible_date'] = $first?->toDateString();
        $probe = $first?->toDateString() ?? CarbonImmutable::parse(self::APPROVAL_AT, self::TZ)->addDays(9)->toDateString();
        $before = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        $this->runDaily($probe);
        $after = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count();

        $row['actual_definition_daily_roi'] = null;
        $row['scheduler'][$probe] = ['roi_records' => 0, 'amount' => null];
        $row['duplicate_prevention'] = 'N/A';

        $def = $this->policy->definitionForPurchase($purchase);
        if ($def !== null && ! empty($def['roi_daily'])) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Share package unexpectedly resolved ROI definition.';
        }
        if ($after !== $before) {
            $row['status'] = 'FAIL';
            $row['notes'][] = 'Share package posted ROI.';
        }

        // Share packages — commission without ROI after seven-package activation.
        $row['level_income'] = $this->verifyLevelIncome($code, $purchase, $uplines, $expectedLi, $first);
        if (($row['level_income']['status'] ?? null) === 'FAIL') {
            $row['status'] = 'FAIL';
            $row['notes'][] = $code.' Level Income: '.($row['level_income']['reason'] ?? 'failed');
        }
        if ($code === 'DST-RY-007') {
            $row['maturity'] = [
                'status' => 'NOT AUTHORIZED',
                'chart_total_return_usdt' => config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_total_return_usdt'),
                'chart_associate_total_usdt' => config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_associate_commission_total_usdt'),
                'missing' => [
                    'USDT maturity credit date rule',
                    'Funding / wallet source',
                    'Ledger reference scheme',
                    'INR display FX for ₹3,000',
                ],
                'note' => 'Do not credit Share maturity (30 USDT). Associate posting remains disabled.',
            ];
            $row['level_income']['rounding'] = SevenPackageLevelIncome::share10RoundingReconciliation();
            $row['notes'][] = 'Share $10: largest-remainder 4dp allocation; no ROI; maturity NOT AUTHORIZED.';
        } else {
            $row['notes'][] = 'Delta Share $50: no daily ROI; Level Income via PackageIncomeAccrual only.';
        }

        return $row;
    }

    /**
     * @param  array<int, Member>  $uplines
     * @param  array{pool: string, days: int, blocked?: bool}|null  $expectedLi
     * @return array<string, mixed>
     */
    private function verifyLevelIncome(
        string $code,
        PackagePurchase $purchase,
        array $uplines,
        ?array $expectedLi,
        ?CarbonImmutable $first
    ): array {
        if ($expectedLi === null) {
            return [
                'status' => 'PASS',
                'generates' => false,
                'reason' => 'No Level Income expectation for '.$code.'.',
            ];
        }

        if (! empty($expectedLi['blocked'])) {
            return [
                'status' => 'BLOCKED',
                'generates' => false,
                'reason' => 'Activation blocked for '.$code.'.',
                'preview_matrix' => SevenPackageLevelIncome::share10RoundingReconciliation(),
            ];
        }

        if ($first === null) {
            return ['status' => 'FAIL', 'generates' => true, 'reason' => 'Missing first accrual date for LI.'];
        }

        $sponsor = $uplines[1] ?? null;
        if ($sponsor === null) {
            return ['status' => 'FAIL', 'generates' => true, 'reason' => 'Missing level-1 upline.'];
        }

        $elig = $this->eligibility->forMember($sponsor->member_id, $purchase, $first->toDateString());
        $unlocked = (int) ($elig['unlocked_levels'] ?? 0);
        $this->runDaily($first->toDateString());
        $liRows = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $first->toDateString())
            ->orderBy('level')
            ->get();

        $pool = bcadd($expectedLi['pool'], '0', 4);
        $expectedByLevel = SevenPackageLevelIncome::levelAmountsForPool($pool, $code);
        $levelResults = [];
        $ok = $unlocked >= self::UPLINE_DEPTH && $liRows->count() === self::UPLINE_DEPTH;

        foreach ($expectedByLevel as $level => $expectedAmount) {
            $row = $liRows->firstWhere('level', $level);
            $actual = $row ? bcadd((string) $row->amount, '0', 4) : null;
            $memberId = $row?->member_id;
            $expectedMember = $uplines[$level]->member_id ?? null;
            $match = $actual !== null
                && bccomp($actual, $expectedAmount, 4) === 0
                && $memberId === $expectedMember;
            if (! $match) {
                $ok = false;
            }
            $levelResults[$level] = [
                'expected' => $expectedAmount,
                'actual' => $actual,
                'member_id' => $memberId,
                'expected_member_id' => $expectedMember,
                'pass' => $match,
            ];
        }

        // Day 400 inclusive / day 401 none (commission window).
        $day400 = $first->addDays(((int) $expectedLi['days']) - 1)->toDateString();
        $day401 = $first->addDays((int) $expectedLi['days'])->toDateString();
        $before400 = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $day400)
            ->count();
        $this->runDaily($day400);
        $after400 = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $day400)
            ->count();
        $before401 = PackageLevelAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        $this->runDaily($day401);
        $after401 = PackageLevelAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        $windowOk = $after400 >= self::UPLINE_DEPTH && $after401 === $before401;
        if (! $windowOk) {
            $ok = false;
        }

        // Duplicate LI same day.
        $dupBefore = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $first->toDateString())
            ->when(
                Schema::hasColumn('package_level_accruals', 'accrual_type'),
                fn ($query) => $query->where('accrual_type', 'base')
            )
            ->count();
        $this->runDaily($first->toDateString());
        $dupAfter = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', $first->toDateString())
            ->when(
                Schema::hasColumn('package_level_accruals', 'accrual_type'),
                fn ($query) => $query->where('accrual_type', 'base')
            )
            ->count();
        $dupOk = $dupBefore === $dupAfter;
        if (! $dupOk) {
            $ok = false;
        }

        $runtimePool = isset($this->policy->definitionForPurchase($purchase)['commission_pool'])
            ? bcadd((string) $this->policy->definitionForPurchase($purchase)['commission_pool'], '0', 4)
            : null;

        return [
            'status' => $ok ? 'PASS' : 'FAIL',
            'generates' => true,
            'expected_pool' => $pool,
            'expected_days' => $expectedLi['days'],
            'unlocked_levels_sponsor' => $unlocked,
            'levels_posted_count' => $liRows->count(),
            'levels_1_to_20' => $levelResults,
            'day_400' => ['date' => $day400, 'rows' => $after400, 'had_before' => $before400],
            'day_401' => ['date' => $day401, 'new_rows' => $after401 - $before401],
            'duplicate_prevention' => $dupOk ? 'PASS' : 'FAIL',
            'reason' => $ok
                ? 'L1–L20 credited with exact BCMath amounts; day 400 posts, day 401 none.'
                : 'Level Income 20-deep assertion failed (amount, member, window, or duplicate).',
            'client_chart_vs_runtime' => [
                'chart_pool' => $pool,
                'runtime_pool' => $runtimePool,
            ],
        ];
    }

    /**
     * Unlock thresholds 0/1/2/3/4/5+ under legacy ladder.
     *
     * @return array<string, mixed>
     */
    private function verifyUnlockLadder(User $admin, Member $root): array
    {
        $this->log('Phase 1b — unlock ladder 0/1/2/3/4/5+');
        $gold = Package::query()->where('code', 'DST-ROI-002')->firstOrFail();
        $expected = [0 => 0, 1 => 4, 2 => 8, 3 => 12, 4 => 16, 5 => 20];
        $results = [];
        $ok = true;
        foreach ($expected as $directs => $levels) {
            $anchor = $this->member('STE2UL'.str_pad((string) $directs, 2, '0', STR_PAD_LEFT), $root->member_id, 'Unlock '.$directs);
            $this->submitAndApprove($anchor, $gold, $admin, 'UL'.$directs, '2026-09-01 09:00:00');
            for ($i = 1; $i <= $directs; $i++) {
                $d = $this->member(
                    'STE2UL'.str_pad((string) $directs, 2, '0', STR_PAD_LEFT).'D'.$i,
                    $anchor->member_id,
                    'Unlock '.$directs.' D'.$i
                );
                $this->submitAndApprove($d, $gold, $admin, 'UL'.$directs.'D'.$i, '2026-09-15 09:00:00');
            }
            $unlocked = (int) ($this->eligibility->forMember($anchor->member_id)['unlocked_levels'] ?? 0);
            $pass = $unlocked === $levels;
            if (! $pass) {
                $ok = false;
            }
            $results[$directs] = ['expected' => $levels, 'actual' => $unlocked, 'pass' => $pass];
        }

        return ['status' => $ok ? 'PASS' : 'FAIL', 'thresholds' => $results];
    }

    /**
     * @return array<string, mixed>
     */
    private function associatePreviewOnly(?PackagePurchase $share10): array
    {
        $this->log('Phase 3 — Associate Commission preview only (Share $10); posting stays disabled');
        $base = [
            'posting_enabled' => (bool) config('deltasupport.associate_commission.posting_enabled'),
            'snapshot_on_approval' => (bool) config('deltasupport.associate_commission.snapshot_on_approval'),
            'mapped_tier' => $this->associate->resolveTierForPackageCode('DST-RY-007'),
            'status' => 'NOT AUTHORIZED',
        ];
        if ($share10 === null) {
            $base['reason'] = 'Share $10 purchase missing.';

            return $base;
        }
        $preview = $this->associateCalc->previewForPurchase(
            $share10,
            CarbonImmutable::parse(self::APPROVAL_AT, self::TZ)->addDays(9)
        );
        $base['preview_block_reason'] = $preview['block_reason'] ?? null;
        $base['preview_mutates'] = (bool) ($preview['mutates'] ?? false);
        $base['chart_stated_total'] = config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_associate_commission_total_usdt');
        $base['chart_stated_days'] = config('deltasupport.original_tour_plan.packages.DELTA_SHARE_10.chart_associate_commission_days');
        $base['discrepancy'] = 'Chart states 10 USDT / 400 days but package is unmapped to associate_v1; per-rank rates/rounding unresolved.';

        return $base;
    }

    /**
     * Member-scoped accrual (same PackageIncomeAccrual engine as financial:daily).
     * Avoids re-processing the 20×5 hierarchy activation purchases on every probe date.
     *
     * @return array{roi_records: int, commission_records: int}
     */
    private function runDaily(string $businessDate): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($businessDate.' 00:30:00', self::TZ));
        $result = $this->accrual->runIsolatedForMember($businessDate, $this->buyerMemberId, false);

        return [
            'roi_records' => (int) ($result['roi_records'] ?? 0),
            'commission_records' => (int) ($result['commission_records'] ?? 0),
        ];
    }

    private function armIsolatedFinancialControls(): void
    {
        $row = FinancialControl::current();
        $row->financial_automation_armed = true;
        $row->financial_emergency_stop = false;
        $row->save();
        $this->log('Isolated FinancialControl armed (test DB only).');
    }

    private function authorizeTourFloorForIsolatedRun(): void
    {
        if (! Schema::hasTable('package_income_activations')) {
            return;
        }
        PackageIncomeActivation::query()->updateOrCreate(
            ['package_code' => 'DST-TOUR-003'],
            [
                'activation_business_date' => '2026-11-01',
                'activated_at' => now(),
                'activated_by' => 'e2e-isolated',
                'confirm_token' => 'activate-tour-package-income',
                'terms_snapshot' => json_encode(['source' => 'e2e-isolated']),
            ]
        );
    }

    private function submitAndApprove(
        Member $member,
        Package $package,
        User $admin,
        string $refSuffix,
        string $reviewedAt
    ): PackagePurchase {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($reviewedAt, self::TZ));
        $purchase = $this->purchases->submit(
            $member,
            $package,
            'E2E'.$refSuffix.Str::upper(Str::random(4)),
            (string) Str::uuid()
        );
        $this->purchases->approve($purchase, $admin);

        return $purchase->fresh(['incomeTerm']);
    }

    private function member(string $memberId, string $sponsorId, string $name): Member
    {
        return Member::query()->firstOrCreate(['member_id' => $memberId], [
            'sponsor_id' => $sponsorId,
            'sponsor_name' => 'Sponsor',
            'member_name' => $name,
            'mobile_no' => substr(preg_replace('/\D/', '', $memberId).'0000000000', 0, 10),
            'email' => strtolower($memberId).'@e2e.isolated.test',
            'status' => 'active',
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
    }

    /**
     * @return array<string, bool>
     */
    private function gateSnapshot(): array
    {
        return [
            'associate_posting_enabled' => (bool) config('deltasupport.associate_commission.posting_enabled'),
            'associate_snapshot_on_approval' => (bool) config('deltasupport.associate_commission.snapshot_on_approval'),
            'client_chart_activation_authorized' => (bool) config('deltasupport.client_chart_plan.activation_authorized'),
            'seven_package_level_income_authorized' => (bool) config('deltasupport.client_chart_plan.seven_package_level_income_authorized', false),
            'premium_1000_roi_prospective_correction_authorized' => (bool) config('deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized'),
            'premium_1000_roi_dec2_difference_authorized' => (bool) config('deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized'),
            'scheduler_allow_financial' => (bool) config('deltasupport.scheduler.allow_financial'),
        ];
    }

    /**
     * @param  array<string, mixed>  $rows
     * @param  array<string, mixed>  $assoc
     * @param  array<string, mixed>  $share10Rounding
     * @return list<string>
     */
    private function unresolvedRules(array $rows, array $assoc, array $share10Rounding): array
    {
        return [
            'Delta Share $10 Level Income uses day-index balanced 4dp (daily '.$share10Rounding['daily_sum'].', 400d '.$share10Rounding['full_duration_sum'].').',
            'Delta Share $10 maturity/return settlement (30 USDT / ₹3,000) is chart-only — NOT AUTHORIZED.',
            'Delta Share $50 maturity (250 USDT) settlement poster missing — NOT AUTHORIZED.',
            'Delta Share $10 Associate Commission posting remains disabled / unmapped — NOT AUTHORIZED.',
            'Associate posting_enabled remains false: '.(($assoc['posting_enabled'] ?? false) ? 'TRUE' : 'FALSE'),
            'Production client_chart + seven_package_level_income gates restored false after isolated activation.',
        ];
    }

    private function log(string $message): void
    {
        ($this->progress)($message);
    }
}
