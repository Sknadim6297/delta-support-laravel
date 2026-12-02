<?php

namespace App\Support;

use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Services\PackageIncomeDefinitionResolver;
use App\Services\PackageIncomePolicy;
use Illuminate\Support\Facades\Schema;

/**
 * Member and admin display of package ROI offers versus purchased contracts.
 * Does not change accrual, snapshots, or wallets.
 */
final class PackageOfferChart
{
    /**
     * @return array<string, mixed>|null
     */
    public static function forPackage(Package $package): ?array
    {
        $code = (string) $package->code;
        $definition = app(PackageIncomePolicy::class)->definition($code);
        $waitDays = null;
        $waitSource = null;
        if ((string) ($package->income_source ?: Package::INCOME_SOURCE_LEGACY) === Package::INCOME_SOURCE_DATABASE) {
            $plan = $package->relationLoaded('activePlanVersion')
                ? $package->activePlanVersion
                : $package->activePlanVersion()->first();
            if ($plan instanceof PackagePlanVersion && $plan->wait_days !== null) {
                $waitDays = (int) $plan->wait_days;
                $waitSource = 'plan';
            }
        }
        $waitDays ??= (int) config('deltasupport.client_chart_plan.wait_days', 9);

        if ($definition === null) {
            // Catalog display from seven-package / client chart before database cutover.
            $seven = SevenPackageLevelIncome::packages()[$code] ?? null;
            $roiChart = PackageExactReturn::chartRowForCode($code);
            if ($seven === null && $roiChart === null) {
                return null;
            }
            if ($seven !== null && ! ($seven['has_daily_roi'] ?? true)) {
                return self::presentCommissionOnly(
                    $seven['commission_pool'],
                    (int) $seven['commission_days'],
                    $seven['total_potential'],
                    'current_offer',
                    $code,
                    $waitDays,
                    $seven['activation_blocked'] ?? false
                );
            }
            if ($roiChart === null) {
                return null;
            }
            $definition = [
                'roi_daily' => $roiChart['roi_daily'],
                'roi_days' => $roiChart['days'],
                'total_return_cap' => $roiChart['total_return_cap'],
                'rounding_policy' => $roiChart['rounding_policy'],
                'final_day_amount' => $roiChart['final_day_amount'],
                'display_daily' => $roiChart['display_daily'],
                'display_monthly' => $roiChart['display_monthly'],
                'commission_pool' => $roiChart['commission_pool'] ?? ($seven['commission_pool'] ?? null),
                'commission_days' => $roiChart['commission_days'] ?? ($seven['commission_days'] ?? null),
            ];
        }

        if (! empty($definition['commission_only'])) {
            $pool = bcadd((string) $definition['commission_pool'], '0', 4);
            $days = (int) $definition['commission_days'];

            return self::presentCommissionOnly(
                $pool,
                $days,
                bcmul($pool, (string) $days, 4),
                'current_offer',
                $code,
                $waitDays,
                false
            );
        }

        $chart = self::present($definition, 'current_offer', $code, $waitDays, $waitSource);
        if (($chart['commission_pool'] ?? null) === null) {
            $approved = PackageExactReturn::approvedLevelCommission($code);
            if ($approved !== null) {
                $chart['commission_pool'] = $approved['commission_pool'];
                $chart['commission_days'] = $approved['commission_days'];
                $chart['commission_total'] = bcmul($approved['commission_pool'], (string) $approved['commission_days'], 4);
                $chart['commission_note'] = 'Approved Level Income definition for new purchases. Associate Commission posting is not used.';
                $chart['level_amounts'] = SevenPackageLevelIncome::levelAmountsForPool($approved['commission_pool'], $code);
            }
        } elseif (($chart['commission_pool'] ?? null) !== null) {
            $chart['commission_total'] = bcmul((string) $chart['commission_pool'], (string) ($chart['commission_days'] ?? 400), 4);
            $chart['level_amounts'] = SevenPackageLevelIncome::levelAmountsForPool((string) $chart['commission_pool'], $code);
        }

        return $chart;
    }

    /**
     * Approved purchases show stored terms only. Pending purchases show the current offer.
     *
     * @return array<string, mixed>|null
     */
    public static function forPurchase(PackagePurchase $purchase): ?array
    {
        if ($purchase->status !== PackagePurchase::APPROVED) {
            $package = $purchase->relationLoaded('package')
                ? $purchase->package
                : $purchase->package()->first();
            $offer = $package instanceof Package ? self::forPackage($package) : null;
            if ($offer === null) {
                return null;
            }
            $offer['kind'] = 'pending_offer';
            $offer['heading'] = 'Current offer';
            $offer['note'] = 'This request is not approved. The figures are the current offer and are snapshotted only when an administrator approves the purchase.';

            return $offer;
        }

        $definition = app(PackageIncomeDefinitionResolver::class)->forPurchase($purchase);
        if ($definition === null) {
            return [
                'kind' => 'missing_entitlement',
                'heading' => 'No ROI entitlement',
                'note' => 'This approved purchase has no stored ROI terms. No entitlement was backfilled.',
            ];
        }

        $wait = self::waitForPurchase($purchase);
        if (! empty($definition['commission_only'])) {
            $pool = bcadd((string) $definition['commission_pool'], '0', 4);
            $days = (int) $definition['commission_days'];

            return self::presentCommissionOnly(
                $pool,
                $days,
                bcmul($pool, (string) $days, 4),
                'purchased_contract',
                (string) $purchase->package_code,
                $wait['days'],
                false
            );
        }

        $chart = self::present(
            $definition,
            'purchased_contract',
            (string) $purchase->package_code,
            $wait['days'],
            $wait['source']
        );
        if (($chart['commission_pool'] ?? null) !== null) {
            $chart['commission_total'] = bcmul((string) $chart['commission_pool'], (string) ($chart['commission_days'] ?? 400), 4);
            $chart['level_amounts'] = SevenPackageLevelIncome::levelAmountsForPool(
                (string) $chart['commission_pool'],
                (string) $purchase->package_code
            );
        }

        return $chart;
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentCommissionOnly(
        string $pool,
        int $commissionDays,
        string $totalPotential,
        string $kind,
        string $packageCode,
        ?int $waitDays,
        bool $activationBlocked,
    ): array {
        return [
            'kind' => $kind === 'purchased_contract' ? 'purchased_contract' : 'commission_only_offer',
            'heading' => $kind === 'purchased_contract' ? 'Purchased commission terms' : 'Commission offer (no daily ROI)',
            'note' => $activationBlocked
                ? 'Chart commission figures are documentary until Share $10 rounding is approved. No daily ROI.'
                : 'This package has no daily ROI. Level Income uses the daily pool for unlocked uplines after the wait period.',
            'matches_client_chart' => false,
            'marketing' => false,
            'commission_only' => true,
            'daily_label' => 'Daily ROI',
            'monthly_label' => 'Monthly ROI',
            'daily_amount' => 'None',
            'monthly_amount' => 'None',
            'days' => 0,
            'total_amount' => 'None',
            'accrual_daily' => null,
            'uses_exact_return' => false,
            'wait_days' => $waitDays,
            'wait_source' => 'plan',
            'commission_pool' => bcadd($pool, '0', 4),
            'commission_days' => $commissionDays,
            'commission_total' => bcadd($totalPotential, '0', 4),
            'commission_note' => 'Level Income pool for new purchases. Associate Commission posting is not used.',
            'level_amounts' => SevenPackageLevelIncome::levelAmountsForPool($pool, $packageCode),
            'package_code' => $packageCode,
            'source' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public static function present(
        array $definition,
        string $kind,
        string $packageCode,
        ?int $waitDays,
        ?string $waitSource,
    ): array {
        $accrual = bcadd((string) ($definition['roi_daily'] ?? '0'), '0', 4);
        $days = (int) ($definition['roi_days'] ?? 0);
        $cap = isset($definition['total_return_cap']) && $definition['total_return_cap'] !== null && $definition['total_return_cap'] !== ''
            ? bcadd((string) $definition['total_return_cap'], '0', 4)
            : null;
        $matches = self::matchesChart($accrual, $days, $cap, $packageCode);
        $chart = PackageExactReturn::chartRowForCode($packageCode);

        $displayDaily = isset($definition['display_daily']) && $definition['display_daily'] !== null && $definition['display_daily'] !== ''
            ? bcadd((string) $definition['display_daily'], '0', 4)
            : null;
        $displayMonthly = isset($definition['display_monthly']) && $definition['display_monthly'] !== null && $definition['display_monthly'] !== ''
            ? bcadd((string) $definition['display_monthly'], '0', 4)
            : null;

        if ($displayDaily === null && $matches && $chart !== null) {
            $displayDaily = bcadd((string) $chart['display_daily'], '0', 4);
        }
        if ($displayMonthly === null && $matches && $chart !== null) {
            $displayMonthly = bcadd((string) $chart['display_monthly'], '0', 4);
        }

        $marketing = $displayDaily !== null;
        $monthlySource = $displayMonthly ?? PackageReturnDisplay::monthlyReturn($marketing ? $displayDaily : $accrual);
        $totalSource = $cap ?? PackageReturnDisplay::totalReturn($accrual, $days);

        $heading = match ($kind) {
            'current_offer' => 'Current package offer',
            'purchased_contract' => $matches
                ? 'Purchased terms'
                : 'Purchased contract',
            default => 'Package ROI',
        };
        $note = match ($kind) {
            'current_offer' => 'These are the figures for a new purchase. Daily accrual uses the exact-return amount, with a final-day adjustment so the total return is exact. Missed days are not restored.',
            'purchased_contract' => $matches
                ? 'These terms were stored on this purchase. They are not replaced when the catalog offer changes.'
                : 'These are the original terms stored on this purchase. They are not the current package offer.',
            default => '',
        };

        return [
            'kind' => $kind,
            'heading' => $heading,
            'note' => $note,
            'matches_client_chart' => $matches,
            'marketing' => $marketing,
            'daily_label' => $marketing ? 'Daily ROI' : 'Contractual daily accrual',
            'monthly_label' => $marketing ? 'Monthly ROI' : 'Monthly accrual illustration',
            'daily_amount' => $marketing ? self::chartMoney((string) $displayDaily) : $accrual,
            'monthly_amount' => self::amountForMode((string) $monthlySource, $marketing),
            'days' => $days,
            'total_amount' => self::amountForMode((string) ($totalSource ?? '0'), $marketing),
            'accrual_daily' => $accrual,
            'uses_exact_return' => ($definition['rounding_policy'] ?? null) === PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY
                || $matches,
            'wait_days' => $waitDays,
            'wait_source' => $waitSource,
            'commission_pool' => isset($definition['commission_pool']) && $definition['commission_pool'] !== null
                ? bcadd((string) $definition['commission_pool'], '0', 4)
                : null,
            'commission_days' => isset($definition['commission_days']) && $definition['commission_days'] !== null
                ? (int) $definition['commission_days']
                : null,
            'commission_note' => null,
            'source' => $definition['source'] ?? null,
        ];
    }

    public static function chartMoney(string $amount): string
    {
        $two = bcadd($amount, '0', 2);
        if (str_ends_with($two, '.00')) {
            return substr($two, 0, -3);
        }

        return $two;
    }

    private static function amountForMode(string $amount, bool $marketing): string
    {
        if ($marketing) {
            return self::chartMoney($amount);
        }

        return bcadd($amount, '0', 4);
    }

    private static function matchesChart(string $accrual, int $days, ?string $cap, string $packageCode): bool
    {
        $chart = PackageExactReturn::chartRowForCode($packageCode);
        if ($chart === null || $cap === null || $days < 1) {
            return false;
        }

        return bccomp($accrual, (string) $chart['roi_daily'], 4) === 0
            && $days === (int) $chart['days']
            && bccomp($cap, (string) $chart['total_return_cap'], 4) === 0;
    }

    /**
     * @return array{days: ?int, source: ?string}
     */
    private static function waitForPurchase(PackagePurchase $purchase): array
    {
        if (Schema::hasTable('package_income_terms')) {
            $term = PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first();
            if ($term !== null
                && Schema::hasColumn('package_income_terms', 'wait_days')
                && $term->wait_days !== null) {
                return ['days' => (int) $term->wait_days, 'source' => 'snapshot'];
            }
        }

        if ($purchase->package_plan_version_id) {
            $version = $purchase->relationLoaded('planVersion')
                ? $purchase->planVersion
                : PackagePlanVersion::query()->find($purchase->package_plan_version_id);
            if ($version instanceof PackagePlanVersion && $version->wait_days !== null) {
                return ['days' => (int) $version->wait_days, 'source' => 'plan'];
            }
        }

        return [
            'days' => (int) config('deltasupport.package_income.wait_days', 10),
            'source' => 'legacy_default',
        ];
    }
}
