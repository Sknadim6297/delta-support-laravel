<?php

namespace App\Services;

use App\Models\CommissionPlanLevel;
use App\Models\Package;
use App\Services\CommissionPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class FinancialActivationGuard
{
    public const MARKER = 'delta-support-production-initialized';

    /**
     * @var list<string>
     */
    private const BUSINESS_TABLES = [
        'members',
        'package_purchases',
        'package_roi_accruals',
        'package_level_accruals',
        'roi_transactions',
        'level_commission_transactions',
        'wallet_ledger_entries',
        'withdrawal_requests',
        'member_transfers',
    ];

    public function recordInitialization(string $connection): void
    {
        $identity = $this->identity($connection);
        if ($identity === null) {
            throw new RuntimeException('Refused. The database identity is uncertain. No initialization marker was written and no posting was armed.');
        }

        DB::connection($connection)->table('production_initializations')->updateOrInsert(
            ['marker' => self::MARKER],
            [
                'driver' => $identity['driver'],
                'host' => $identity['host'],
                'port' => $identity['port'],
                'database_name' => $identity['database'],
                'initialized_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function refusal(string $requested, bool $allowExistingBusiness = false): ?string
    {
        try {
            return $this->assess($requested, $allowExistingBusiness);
        } catch (Throwable) {
            return 'Refused. The production initialization state is uncertain. No posting was armed.';
        }
    }

    private function assess(string $requested, bool $allowExistingBusiness = false): ?string
    {
        $requested = trim($requested);
        if ($requested === '') {
            return 'Refused. The database was not named. No posting was armed.';
        }

        $identity = $this->identity(DB::getDefaultConnection());
        $approved = trim((string) config('deltasupport.financial_approved_database', ''));

        if ($identity === null || $requested === '' || $approved === '' || $requested !== $identity['database'] || $requested !== $approved) {
            return 'Refused. '.$requested.' is not the approved target database. No posting was armed.';
        }

        if (app(ProductionDatabaseTarget::class)->isProtected($requested)) {
            return 'Refused. '.$requested.' is not the approved target database. No posting was armed.';
        }

        if (! $this->schemaReady()) {
            return 'Refused. The production initialization state is uncertain. No posting was armed.';
        }

        if (! $this->markerMatches($identity)) {
            return 'Refused. The database identity does not match the initialization marker. No posting was armed.';
        }

        $controls = DB::table('financial_controls')->first();
        if ($controls === null) {
            return 'Refused. The production initialization state is uncertain. No posting was armed.';
        }

        if ((int) $controls->financial_emergency_stop !== 0) {
            return 'Refused. The emergency stop is on. No posting was armed.';
        }

        if ((int) $controls->financial_automation_armed !== 0) {
            return 'Refused. Automatic posting is already armed. No change was made.';
        }

        $planIssues = $this->inactivePlanIssues($controls);
        if ($planIssues !== []) {
            return 'Refused. The financial configuration is not the approved inactive plan. Mismatches: '
                .implode(' | ', $planIssues)
                .' No posting was armed.';
        }

        if ($this->hasBusinessRecords() && ! $allowExistingBusiness) {
            return 'Refused. This database already has business records. No posting was armed.';
        }

        return null;
    }

    /**
     * Exact inactive-plan mismatches. Empty means the approved inactive plan is satisfied.
     *
     * @return list<string>
     */
    public function inactivePlanIssues(?object $controls = null): array
    {
        try {
            if ($controls === null) {
                if (! Schema::hasTable('financial_controls')) {
                    return ['financial_controls table is missing.'];
                }
                $controls = DB::table('financial_controls')->first();
            }
            if ($controls === null) {
                return ['financial_controls row is missing.'];
            }

            return $this->collectInactivePlanIssues($controls);
        } catch (Throwable) {
            return ['The inactive-plan inspection failed because the schema state is uncertain.'];
        }
    }

    /**
     * @return array{driver: string, host: string, port: string, database: string}|null
     */
    private function identity(string $connection): ?array
    {
        $database = DB::connection($connection)->getDatabaseName();
        $config = DB::connection($connection)->getConfig();
        $driver = trim((string) ($config['driver'] ?? ''));
        if (! is_string($database) || trim($database) === '' || $driver === '') {
            return null;
        }

        return [
            'driver' => $driver,
            'host' => trim((string) ($config['host'] ?? '')),
            'port' => trim((string) ($config['port'] ?? '')),
            'database' => trim($database),
        ];
    }

    private function schemaReady(): bool
    {
        foreach (['financial_controls', 'production_initializations', 'commission_plan_levels', 'packages', 'member_transfer_settings', ...self::BUSINESS_TABLES] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return Schema::hasColumn('financial_controls', 'financial_automation_armed')
            && Schema::hasColumn('financial_controls', 'financial_emergency_stop');
    }

    /**
     * @param  array{driver: string, host: string, port: string, database: string}  $identity
     */
    private function markerMatches(array $identity): bool
    {
        $rows = DB::table('production_initializations')->where('marker', self::MARKER)->get();
        if ($rows->count() !== 1) {
            return false;
        }

        $row = $rows->first();

        return (string) $row->driver === $identity['driver']
            && (string) $row->host === $identity['host']
            && (string) $row->port === $identity['port']
            && (string) $row->database_name === $identity['database'];
    }

    private function configurationApproved(object $controls): bool
    {
        return $this->collectInactivePlanIssues($controls) === [];
    }

    /**
     * @return list<string>
     */
    private function collectInactivePlanIssues(object $controls): array
    {
        $issues = [];

        foreach (FinancialControls::FLAGS as $flag) {
            if ((int) ($controls->{$flag} ?? 0) !== 0) {
                $issues[] = 'financial_controls.'.$flag.' must be 0 (inactive) before arming.';
            }
        }

        if (! Schema::hasTable('member_transfer_settings')) {
            $issues[] = 'member_transfer_settings table is missing.';
        } elseif ((int) DB::table('member_transfer_settings')->value('member_transfers_enabled') !== 0) {
            $issues[] = 'member_transfer_settings.member_transfers_enabled must be 0.';
        }

        if (! Schema::hasTable('commission_plan_levels')) {
            $issues[] = 'commission_plan_levels table is missing.';
        } else {
            $levels = DB::table('commission_plan_levels')
                ->where('plan_code', CommissionPlanLevel::PLAN_CODE)
                ->orderBy('level')
                ->get();
            if ($levels->count() !== 20) {
                $issues[] = 'commission_plan_levels must contain exactly 20 rows for plan '.CommissionPlanLevel::PLAN_CODE.' (found '.$levels->count().').';
            }
            if ($levels->contains(fn (object $level): bool => (int) $level->is_active !== 0)) {
                $issues[] = 'commission_plan_levels must all stay inactive (is_active=0).';
            }
            foreach ($levels as $level) {
                $expected = CommissionPlan::RATE_BY_LEVEL[(int) $level->level] ?? null;
                if ($expected === null) {
                    $issues[] = 'commission_plan_levels has unexpected level '.(int) $level->level.'.';
                } elseif (bccomp((string) $level->percentage, $expected, 4) !== 0) {
                    $issues[] = 'commission_plan_levels level '.(int) $level->level.' must be '.$expected.' (found '.(string) $level->percentage.').';
                }
            }
            foreach (array_keys(CommissionPlan::RATE_BY_LEVEL) as $requiredLevel) {
                if (! $levels->contains(fn (object $level): bool => (int) $level->level === $requiredLevel)) {
                    $issues[] = 'commission_plan_levels is missing level '.$requiredLevel.'.';
                }
            }
        }

        $demoIssues = $this->demoCatalogIssues();
        $productionIssues = $this->productionCatalogIssues();
        if ($demoIssues !== [] && $productionIssues !== []) {
            $issues[] = 'Neither the demo catalog nor the production catalog satisfies the approved inactive plan.';
            foreach (array_slice($productionIssues, 0, 8) as $issue) {
                $issues[] = $issue;
            }
            if (count($productionIssues) > 8) {
                $issues[] = (count($productionIssues) - 8).' more production-catalog issues omitted.';
            }
        }

        return $issues;
    }

    /**
     * @return list<string>
     */
    private function demoCatalogIssues(): array
    {
        $issues = [];
        $packages = [
            'DEMO-COAST' => '100.0000',
            'DEMO-HILLS' => '1000.0000',
        ];
        foreach ($packages as $code => $price) {
            $package = DB::table('packages')->where('code', $code)->first();
            if ($package === null) {
                $issues[] = 'Demo package '.$code.' is missing.';
                continue;
            }
            if ((int) $package->roi_eligible !== 1 || (int) $package->level_commission_eligible !== 1) {
                $issues[] = 'Demo package '.$code.' must have roi_eligible=1 and level_commission_eligible=1.';
            }
            if (bccomp((string) $package->price_usd, $price, 4) !== 0) {
                $issues[] = 'Demo package '.$code.' price must be '.$price.' (found '.(string) $package->price_usd.').';
            }
        }

        return $issues;
    }

    /**
     * @return list<string>
     */
    private function productionCatalogIssues(): array
    {
        $issues = [];
        $roi = DB::table('packages')->where('code', 'DST-ROI-002')->first();
        if ($roi === null) {
            $issues[] = 'Production package DST-ROI-002 is missing.';
        } else {
            if ((int) $roi->roi_eligible !== 1) {
                $issues[] = 'DST-ROI-002 roi_eligible must be 1.';
            }
            if ((int) $roi->level_commission_eligible !== 1) {
                $issues[] = 'DST-ROI-002 level_commission_eligible must be 1.';
            }
            if (! $this->isPositiveUsdtPrice((string) $roi->price_usd)) {
                $issues[] = 'DST-ROI-002 catalog price must be a positive USDT amount with up to 4 decimals (found '.(string) $roi->price_usd.').';
            }
            $roiIncomeSource = (string) ($roi->income_source ?? Package::INCOME_SOURCE_LEGACY);
            $definition = config('deltasupport.package_income.packages.DST-ROI-002');
            if ($roiIncomeSource === Package::INCOME_SOURCE_LEGACY) {
                if (! is_array($definition)) {
                    $issues[] = 'config deltasupport.package_income.packages.DST-ROI-002 is missing. Deploy the production package income map.';
                } else {
                    if (bccomp((string) ($definition['roi_daily'] ?? '0'), '0.2500', 4) !== 0) {
                        $issues[] = 'While income_source=legacy_config, DST-ROI-002 config roi_daily must remain 0.2500 for historical purchases.';
                    }
                    if ((int) ($definition['roi_days'] ?? 0) !== 800) {
                        $issues[] = 'While income_source=legacy_config, DST-ROI-002 config roi_days must remain 800 for historical purchases.';
                    }
                    if (bccomp((string) ($definition['commission_pool'] ?? '0'), '0.2400', 4) !== 0) {
                        $issues[] = 'While income_source=legacy_config, DST-ROI-002 config commission_pool must remain 0.2400.';
                    }
                    if ((int) ($definition['commission_days'] ?? 0) !== 400) {
                        $issues[] = 'While income_source=legacy_config, DST-ROI-002 config commission_days must remain 400.';
                    }
                }
            } else {
                $issues = array_merge($issues, $this->authorizedDatabasePlanIssues('DST-ROI-002', $roi));
                // Keep legacy map present so historical no-term Gold purchases still resolve.
                if (! is_array($definition)
                    || bccomp((string) ($definition['roi_daily'] ?? '0'), '0.2500', 4) !== 0
                    || (int) ($definition['roi_days'] ?? 0) !== 800) {
                    $issues[] = 'Keep deltasupport.package_income.packages.DST-ROI-002 at 0.2500×800 for historical Gold purchases even after database cutover.';
                }
            }
        }

        $tour = DB::table('packages')->where('code', 'DST-TOUR-003')->first();
        if ($tour === null) {
            $issues[] = 'Production package DST-TOUR-003 is missing.';
        } else {
            $allowedTypes = [Package::TYPE_PREMIUM, Package::TYPE_TOUR_ROI];
            if (! in_array((string) $tour->package_type, $allowedTypes, true)) {
                $issues[] = 'DST-TOUR-003 package_type must be tour_roi or premium_tour_roi (found '.(string) $tour->package_type.').';
            }
            if ((int) $tour->roi_eligible !== 1) {
                $issues[] = 'DST-TOUR-003 roi_eligible must be 1.';
            }
            if ((int) $tour->level_commission_eligible !== 1) {
                $issues[] = 'DST-TOUR-003 level_commission_eligible must be 1.';
            }
            // Catalog price is Admin-configured (versioned package row). Do not hardcode 500 or 1000.
            if (! $this->isPositiveUsdtPrice((string) $tour->price_usd)) {
                $issues[] = 'DST-TOUR-003 catalog price must be a positive USDT amount with up to 4 decimals (found '.(string) $tour->price_usd.').';
            }

            $incomeSource = (string) ($tour->income_source ?? Package::INCOME_SOURCE_LEGACY);
            $tourDefinition = config('deltasupport.package_income.packages.DST-TOUR-003');
            if ($incomeSource === Package::INCOME_SOURCE_LEGACY) {
                // Legacy map must remain intact for historical Premium entitlements (2.5000 × 1000).
                if (! is_array($tourDefinition)) {
                    $issues[] = 'config deltasupport.package_income.packages.DST-TOUR-003 is missing. Historical Premium ROI requires the legacy income map.';
                } else {
                    if (bccomp((string) ($tourDefinition['roi_daily'] ?? '0'), '2.5000', 4) !== 0) {
                        $issues[] = 'While income_source=legacy_config, DST-TOUR-003 config roi_daily must remain 2.5000 for historical purchases.';
                    }
                    if ((int) ($tourDefinition['roi_days'] ?? 0) !== 1000) {
                        $issues[] = 'While income_source=legacy_config, DST-TOUR-003 config roi_days must remain 1000 for historical purchases.';
                    }
                    if (bccomp((string) ($tourDefinition['commission_pool'] ?? '0'), '2.4000', 4) !== 0) {
                        $issues[] = 'While income_source=legacy_config, DST-TOUR-003 config commission_pool must remain 2.4000.';
                    }
                    if ((int) ($tourDefinition['commission_days'] ?? 0) !== 400) {
                        $issues[] = 'While income_source=legacy_config, DST-TOUR-003 config commission_days must remain 400.';
                    }
                }
            } else {
                $issues = array_merge($issues, $this->authorizedDatabasePlanIssues('DST-TOUR-003', $tour));
                // Keep legacy config map present (not necessarily active) so historical no-term Premium purchases still resolve.
                if (! is_array($tourDefinition)
                    || bccomp((string) ($tourDefinition['roi_daily'] ?? '0'), '2.5000', 4) !== 0
                    || (int) ($tourDefinition['roi_days'] ?? 0) !== 1000) {
                    $issues[] = 'Keep deltasupport.package_income.packages.DST-TOUR-003 at 2.5000×1000 for historical Premium purchases even after database cutover.';
                }
            }
        }

        if (! Schema::hasTable('package_income_activations')) {
            $issues[] = 'package_income_activations table is missing. Run migrations before activating DST-TOUR-003 income.';
        } else {
            $activation = DB::table('package_income_activations')->where('package_code', 'DST-TOUR-003')->first();
            if ($activation === null) {
                $issues[] = 'DST-TOUR-003 income activation business date is missing. Use financial:activate-tour-income after written approval.';
            } elseif (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $activation->activation_business_date)
                && ! preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $activation->activation_business_date)) {
                $issues[] = 'DST-TOUR-003 income activation business date is invalid.';
            }
        }

        return $issues;
    }

    private function hasBusinessRecords(): bool
    {
        foreach (self::BUSINESS_TABLES as $table) {
            if ((int) DB::table($table)->count() !== 0) {
                return true;
            }
        }

        return false;
    }

    private function isPositiveUsdtPrice(string $price): bool
    {
        return (bool) preg_match('/^\d{1,12}(\.\d{1,4})?$/', $price)
            && bccomp($price, '0', 4) > 0;
    }

    /**
     * Validate authorized versioned plan configuration (not a hardcoded chart price).
     *
     * @return list<string>
     */
    private function authorizedDatabasePlanIssues(string $code, object $package): array
    {
        $issues = [];
        $activeId = $package->active_plan_version_id ?? null;
        $version = $activeId
            ? DB::table('package_plan_versions')->where('id', $activeId)->where('package_id', $package->id)->first()
            : null;
        if ($version === null
            || (int) ($version->accrual_authority ?? 0) !== 1
            || (int) ($version->has_daily_roi ?? 0) !== 1
            || $version->roi_daily === null
            || bccomp((string) $version->roi_daily, '0', 4) <= 0
            || (int) ($version->roi_days ?? 0) < 1) {
            $issues[] = $code.' income_source=database requires an authorized active plan version with Daily ROI and duration.';

            return $issues;
        }

        $policy = (string) ($version->rounding_policy ?? '');
        if ($policy === \App\Support\PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY) {
            $cap = $version->total_return_cap ?? null;
            $final = $version->final_day_amount ?? null;
            if ($cap === null || $final === null
                || ! \App\Support\PackageExactReturn::cumulativeMatchesCap(
                    (string) $version->roi_daily,
                    (string) $final,
                    (int) $version->roi_days,
                    (string) $cap
                )) {
                $issues[] = $code.' authorized exact-return plan must keep (days−1)×daily + final-day = total_return_cap.';
            }
        }

        return $issues;
    }
};
