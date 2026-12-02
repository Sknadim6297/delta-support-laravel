<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Package;
use App\Models\PackagePlanVersion;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Support\PackageExactReturn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Explicit future-only activation workflow for the five client-chart ROI plans.
 * Inactive by default. Never credits wallets. Never remediates historical null entitlements.
 * Never enables Delta Share (DST-RY-006 / DST-RY-007) ROI.
 */
class ClientChartPlanActivation
{
    public const CONFIRM = 'activate-client-chart-exact-return-plans';

    public const EXCLUDED_CODES = ['DST-RY-006', 'DST-RY-007'];

    public function __construct(
        private readonly PackagePlanAdministration $plans,
        private readonly FinancialBusinessDateLock $businessDateLock,
    ) {
    }

    /**
     * @return array{
     *   authorized: bool,
     *   active_config: bool,
     *   applies_to_new_purchases: bool,
     *   packages: list<array<string, mixed>>,
     *   excluded: list<string>,
     *   mutates: bool
     * }
     */
    public function preview(): array
    {
        $rows = [];
        foreach (PackageExactReturn::clientChart() as $chart) {
            $package = Package::query()->where('code', $chart['code'])->first();
            $active = $package?->activePlanVersion;
            $rows[] = [
                'code' => $chart['code'],
                'name' => $chart['name'],
                'proposed_price' => $chart['price'],
                'proposed_roi_daily' => $chart['roi_daily'],
                'proposed_roi_days' => $chart['days'],
                'proposed_cap' => $chart['total_return_cap'],
                'proposed_final_day' => $chart['final_day_amount'],
                'proposed_display_daily' => $chart['display_daily'],
                'proposed_display_monthly' => $chart['display_monthly'],
                'catalog_exists' => $package !== null,
                'catalog_price' => $package !== null ? bcadd((string) $package->price_usd, '0', 4) : null,
                'income_source' => $package !== null
                    ? (string) ($package->income_source ?: Package::INCOME_SOURCE_LEGACY)
                    : null,
                'package_type' => $package !== null ? (string) $package->package_type : null,
                'active_plan_roi_daily' => $active?->roi_daily !== null ? bcadd((string) $active->roi_daily, '0', 4) : null,
                'active_plan_roi_days' => $active?->roi_days,
                'active_accrual_authority' => $active !== null ? (bool) $active->accrual_authority : false,
            ];
        }

        return [
            'authorized' => (bool) config('deltasupport.client_chart_plan.activation_authorized', false),
            'active_config' => (bool) config('deltasupport.client_chart_plan.active', false),
            'applies_to_new_purchases' => (bool) config('deltasupport.client_chart_plan.applies_to_new_purchases', false),
            'packages' => $rows,
            'excluded' => self::EXCLUDED_CODES,
            'mutates' => false,
            'note' => 'Future purchases only after authorize. Historical Premium 2.5000×1000 and existing snapshots stay intact. Delta Share remains Tour Only.',
        ];
    }

    /**
     * Seed inactive draft plan versions from the client chart. Does not authorize accrual.
     */
    public function seedDrafts(User $admin): int
    {
        $plansByCode = [];
        foreach (PackageExactReturn::clientChart() as $chart) {
            $plansByCode[$chart['code']] = $this->planPayloadFromChart($chart, false);
        }

        return $this->plans->seedInactivePlanDrafts($plansByCode, $admin);
    }

    /**
     * Publish + authorize exact-return plans for future purchases only.
     * Requires config activation_authorized=true and matching confirm token.
     *
     * @return array{activated: list<string>, skipped: list<string>, applied: list<array<string, mixed>>}
     */
    public function activateFutureOnly(User $admin, string $confirmToken, bool $updateCatalogPrices = true): array
    {
        if ($confirmToken !== self::CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No package plan was activated.');
        }
        if (! (bool) config('deltasupport.client_chart_plan.activation_authorized', false)) {
            throw new RuntimeException(
                'Client chart plan activation is not authorized. Set deltasupport.client_chart_plan.activation_authorized=true only after written approval. No change was made.'
            );
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $activated = [];
        $skipped = [];
        $applied = [];

        // Shared package-plan guard serializes the whole cutover against approvals and financial:daily.
        // authorizeAccrualPlan also takes the same guard per package — hold once here and authorize inline.
        $planLocks = $this->businessDateLock->acquirePackagePlanGuard('activate client chart package plans');

        try {
            DB::transaction(function () use ($admin, $updateCatalogPrices, &$activated, &$skipped, &$applied): void {
                foreach (PackageExactReturn::clientChart() as $chart) {
                    $code = $chart['code'];
                    if (in_array($code, self::EXCLUDED_CODES, true)) {
                        $skipped[] = $code;
                        continue;
                    }

                    $package = Package::query()->where('code', $code)->lockForUpdate()->first();
                    if ($package === null) {
                        throw new RuntimeException('Package '.$code.' is missing. No change was kept.');
                    }
                    if ($package->package_type === Package::TYPE_TOUR || ! $package->reservesFutureIncome()) {
                        throw new RuntimeException(
                            $code.' is Tour Only and cannot receive client-chart ROI activation. No change was kept.'
                        );
                    }

                    if ($updateCatalogPrices
                        && bccomp((string) $package->price_usd, $chart['price'], 4) !== 0) {
                        $beforePrice = bcadd((string) $package->price_usd, '0', 4);
                        $package->price_usd = $chart['price'];
                        $package->save();
                        $applied[] = [
                            'key' => $code.'.price_usd',
                            'before' => $beforePrice,
                            'after' => $chart['price'],
                        ];
                    }

                    // Publish plan without going through authorizeAccrualPlan (nested plan-guard).
                    $version = $this->plans->savePlanVersion(
                        $package->fresh(),
                        $this->planPayloadFromChart($chart, false),
                        $admin,
                        true
                    );

                    $version = PackagePlanVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
                    $locked = Package::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();
                    $version->accrual_authority = true;
                    $version->save();
                    $locked->income_source = Package::INCOME_SOURCE_DATABASE;
                    $locked->roi_eligible = true;
                    $locked->active_plan_version_id = $version->id;
                    $locked->save();

                    $activated[] = $code;
                    $applied[] = [
                        'key' => $code.'.plan',
                        'before' => 'prior_catalog_or_legacy',
                        'after' => 'v'.$version->version_number.' exact_return '.$chart['roi_daily'].'×'.$chart['days'],
                    ];
                }

                // Hard refuse accidental Delta Share ROI enablement.
                $share = Package::query()->where('code', 'DST-RY-006')->lockForUpdate()->first();
                if ($share !== null) {
                    if ((int) $share->roi_eligible === 1) {
                        throw new RuntimeException('DST-RY-006 must remain ROI-ineligible. No change was kept.');
                    }
                    $shareRoiPlan = PackagePlanVersion::query()
                        ->where('package_id', $share->id)
                        ->where('has_daily_roi', true)
                        ->where('accrual_authority', true)
                        ->exists();
                    if ($shareRoiPlan) {
                        throw new RuntimeException('DST-RY-006 must not have an authorized Daily ROI plan. No change was kept.');
                    }
                }
            });
        } catch (Throwable $e) {
            Log::error('Client chart plan activation failed: '.$e->getMessage());
            throw $e;
        } finally {
            $this->businessDateLock->releaseAll($planLocks);
        }

        if (WalletLedgerEntry::query()->count() !== $ledgerBefore) {
            throw new RuntimeException('Wallet ledger changed during client chart activation. Investigate immediately.');
        }

        AdminActivityLog::query()->create([
            'user_id' => $admin->id,
            'action' => 'client_chart_plans_activated_future_only',
            'subject' => 'client_chart_exact_return_v1',
            'format' => null,
            'scope' => 'admin',
            'filters' => [
                'activated' => $activated,
                'skipped' => $skipped,
                'applied' => $applied,
                'note' => 'Future purchases only. Historical entitlements unchanged.',
            ],
            'row_count' => count($activated),
        ]);

        Log::info('Client chart plans activated for future purchases only.', [
            'activated' => $activated,
            'skipped' => $skipped,
        ]);

        return [
            'activated' => $activated,
            'skipped' => array_values(array_unique(array_merge($skipped, self::EXCLUDED_CODES))),
            'applied' => $applied,
        ];
    }

    /**
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>
     */
    private function planPayloadFromChart(array $chart, bool $accrualAuthority): array
    {
        $levelEligible = (bool) ($chart['level_commission_eligible']
            ?? in_array($chart['code'], ['DST-ROI-002', 'DST-TOUR-003'], true));
        $approved = PackageExactReturn::approvedLevelCommission((string) $chart['code']);
        $pool = array_key_exists('commission_pool', $chart)
            ? $chart['commission_pool']
            : ($approved['commission_pool'] ?? null);
        $days = array_key_exists('commission_days', $chart)
            ? $chart['commission_days']
            : ($approved['commission_days'] ?? null);

        return [
            'has_daily_roi' => true,
            'roi_daily' => $chart['roi_daily'],
            'roi_days' => $chart['days'],
            'total_return_cap' => $chart['total_return_cap'],
            'rounding_policy' => $chart['rounding_policy'],
            'final_day_amount' => $chart['final_day_amount'],
            'display_daily' => $chart['display_daily'],
            'display_monthly' => $chart['display_monthly'],
            'wait_days' => (int) ($chart['wait_days'] ?? config('deltasupport.client_chart_plan.wait_days', 9)),
            'commission_pool' => $pool,
            'commission_days' => $days,
            'level_commission_eligible' => $levelEligible,
            'label' => (string) config('deltasupport.client_chart_plan.version_code', 'client_chart_exact_return_v1'),
            'change_note' => $accrualAuthority
                ? 'Authorized client-chart exact-return plan for FUTURE purchases only.'
                : 'Inactive client-chart draft. Do not authorize until written approval.',
            'accrual_authority' => $accrualAuthority,
        ];
    }
}
