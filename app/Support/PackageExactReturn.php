<?php

namespace App\Support;

/**
 * Exact total-return helpers for package ROI plans.
 * Uses BCMath. Does not credit wallets or authorize plans.
 */
final class PackageExactReturn
{
    public const POLICY_FIXED_DAILY = 'fixed_daily';

    public const POLICY_EXACT_CAP_FINAL_DAY = 'exact_cap_final_day';

    /**
     * Client chart (marketing display vs accrual schedule).
     * Activation of these rates for future purchases requires written approval.
     *
     * @return list<array{
     *   code: string,
     *   name: string,
     *   price: string,
     *   days: int,
     *   display_daily: string,
     *   display_monthly: string,
     *   total_return_cap: string,
     *   roi_daily: string,
     *   final_day_amount: string,
     *   rounding_policy: string,
     *   wait_days: int,
     *   commission_pool: ?string,
     *   commission_days: ?int,
     *   level_commission_eligible: bool
     * }>
     */
    public static function clientChart(): array
    {
        $waitDays = (int) config('deltasupport.client_chart_plan.wait_days', 9);

        return [
            [
                'code' => 'DST-TOUR-001',
                'name' => 'Silver',
                'price' => '50.0000',
                'days' => 900,
                'wait_days' => $waitDays,
                'display_daily' => '0.1100',
                'display_monthly' => '3.3300',
                'total_return_cap' => '100.0000',
                'roi_daily' => '0.1111',
                'final_day_amount' => '0.1211',
                'rounding_policy' => self::POLICY_EXACT_CAP_FINAL_DAY,
                // Future-only seven-package Level Income (Silver 0.1200×400).
                'commission_pool' => '0.1200',
                'commission_days' => 400,
                'level_commission_eligible' => true,
            ],
            [
                'code' => 'DST-ROI-002',
                'name' => 'Gold',
                'price' => '100.0000',
                'days' => 800,
                'wait_days' => $waitDays,
                'display_daily' => '0.2500',
                'display_monthly' => '7.5000',
                'total_return_cap' => '200.0000',
                'roi_daily' => '0.2500',
                'final_day_amount' => '0.2500',
                'rounding_policy' => self::POLICY_EXACT_CAP_FINAL_DAY,
                'commission_pool' => '0.2400',
                'commission_days' => 400,
                'level_commission_eligible' => true,
            ],
            [
                'code' => 'DST-TOUR-003',
                'name' => 'Premium',
                'price' => '500.0000',
                'days' => 700,
                'wait_days' => $waitDays,
                'display_daily' => '1.4300',
                'display_monthly' => '42.8500',
                'total_return_cap' => '1000.0000',
                'roi_daily' => '1.4286',
                'final_day_amount' => '1.4086',
                'rounding_policy' => self::POLICY_EXACT_CAP_FINAL_DAY,
                // NEW purchases: 1.2000. Historical legacy config keeps 2.4000.
                'commission_pool' => '1.2000',
                'commission_days' => 400,
                'level_commission_eligible' => true,
            ],
            [
                'code' => 'DST-TOUR-004',
                'name' => 'VIP',
                'price' => '1000.0000',
                'days' => 600,
                'wait_days' => $waitDays,
                'display_daily' => '3.3300',
                'display_monthly' => '100.0000',
                'total_return_cap' => '2000.0000',
                'roi_daily' => '3.3333',
                'final_day_amount' => '3.3533',
                'rounding_policy' => self::POLICY_EXACT_CAP_FINAL_DAY,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
                'level_commission_eligible' => true,
            ],
            [
                'code' => 'DST-TOUR-005',
                'name' => 'Diamond',
                'price' => '5000.0000',
                'days' => 570,
                'wait_days' => $waitDays,
                'display_daily' => '17.5400',
                'display_monthly' => '526.3100',
                'total_return_cap' => '10000.0000',
                'roi_daily' => '17.5439',
                'final_day_amount' => '17.5209',
                'rounding_policy' => self::POLICY_EXACT_CAP_FINAL_DAY,
                'commission_pool' => '12.0000',
                'commission_days' => 400,
                'level_commission_eligible' => true,
            ],
        ];
    }

    /**
     * Approved Level Income daily pool + duration by package code (future plans).
     * Includes Share codes via SevenPackageLevelIncome. Legacy package_income.packages
     * still supplies historical Premium 2.4000 for non-plan snapshots.
     *
     * @return array{commission_pool: string, commission_days: int}|null
     */
    public static function approvedLevelCommission(string $packageCode): ?array
    {
        $fromSeven = SevenPackageLevelIncome::approvedPool($packageCode);
        if ($fromSeven !== null) {
            return $fromSeven;
        }

        foreach (self::clientChart() as $row) {
            if ($row['code'] !== $packageCode) {
                continue;
            }
            if ($row['commission_pool'] === null || $row['commission_days'] === null) {
                return null;
            }

            return [
                'commission_pool' => bcadd((string) $row['commission_pool'], '0', 4),
                'commission_days' => (int) $row['commission_days'],
            ];
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function chartRowForCode(string $code): ?array
    {
        foreach (self::clientChart() as $row) {
            if ($row['code'] === $code) {
                return $row;
            }
        }

        return null;
    }

    public static function finalDayFromCap(string $cap, string $daily, int $days): string
    {
        if ($days < 1) {
            return bcadd($cap, '0', 4);
        }

        return bcsub($cap, bcmul(bcadd($daily, '0', 4), (string) ($days - 1), 4), 4);
    }

    public static function cumulativeMatchesCap(string $daily, string $finalDay, int $days, string $cap): bool
    {
        if ($days < 1) {
            return false;
        }

        $sum = bcadd(bcmul(bcadd($daily, '0', 4), (string) ($days - 1), 4), bcadd($finalDay, '0', 4), 4);

        return bccomp($sum, bcadd($cap, '0', 4), 4) === 0;
    }

    /**
     * Amount for one business date. Never moves a missed final-day remainder forward.
     *
     * @param  array{
     *   roi_daily: string,
     *   roi_days: int,
     *   total_return_cap?: ?string,
     *   rounding_policy?: ?string,
     *   final_day_amount?: ?string
     * }  $definition
     */
    public static function amountForBusinessDate(
        array $definition,
        \Carbon\CarbonImmutable $businessDate,
        \Carbon\CarbonImmutable $firstAccrualDate,
        string $alreadyCredited,
    ): string {
        $daily = bcadd((string) $definition['roi_daily'], '0', 4);
        $days = (int) $definition['roi_days'];
        $last = $firstAccrualDate->addDays($days - 1);
        $policy = (string) ($definition['rounding_policy'] ?? self::POLICY_FIXED_DAILY);
        $planned = $daily;

        if ($policy === self::POLICY_EXACT_CAP_FINAL_DAY
            && $businessDate->toDateString() === $last->toDateString()) {
            $final = $definition['final_day_amount'] ?? null;
            if ($final !== null && $final !== '') {
                $planned = bcadd((string) $final, '0', 4);
            }
        }

        $cap = $definition['total_return_cap'] ?? null;
        if ($cap !== null && $cap !== '') {
            $remaining = bcsub(bcadd((string) $cap, '0', 4), bcadd($alreadyCredited, '0', 4), 4);
            if (bccomp($remaining, '0', 4) <= 0) {
                return '0.0000';
            }
            if (bccomp($planned, $remaining, 4) > 0) {
                return $remaining;
            }
        }

        return $planned;
    }
}
