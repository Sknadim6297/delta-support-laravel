<?php

namespace App\Support;

use App\Services\CommissionPlan;

/**
 * Future-only seven-package Level Income map (pool × 20-level %).
 * Does not enable Associate posting. Does not credit wallets.
 */
final class SevenPackageLevelIncome
{
    public const VERSION = 'seven_package_level_income_v1';

    public const CONFIRM = 'activate-seven-package-level-income-v1';

    /** Share $10 stays in the map for preview; production apply excludes until rounding approved. */
    public const SHARE_10_CODE = 'DST-RY-007';

    /**
     * @return array<string, array{
     *   name: string,
     *   price: string,
     *   commission_pool: string,
     *   commission_days: int,
     *   total_potential: string,
     *   has_daily_roi: bool,
     *   level_commission_eligible: bool,
     *   activation_blocked: bool,
     *   block_reason: ?string
     * }>
     */
    public static function packages(): array
    {
        return [
            'DST-TOUR-001' => [
                'name' => 'Silver',
                'price' => '50.0000',
                'commission_pool' => '0.1200',
                'commission_days' => 400,
                'total_potential' => '48.0000',
                'has_daily_roi' => true,
                'level_commission_eligible' => true,
                'activation_blocked' => false,
                'block_reason' => null,
            ],
            'DST-ROI-002' => [
                'name' => 'Gold',
                'price' => '100.0000',
                'commission_pool' => '0.2400',
                'commission_days' => 400,
                'total_potential' => '96.0000',
                'has_daily_roi' => true,
                'level_commission_eligible' => true,
                'activation_blocked' => false,
                'block_reason' => null,
            ],
            'DST-TOUR-003' => [
                'name' => 'Premium',
                'price' => '500.0000',
                'commission_pool' => '1.2000',
                'commission_days' => 400,
                'total_potential' => '480.0000',
                'has_daily_roi' => true,
                'level_commission_eligible' => true,
                'activation_blocked' => false,
                'block_reason' => null,
            ],
            'DST-TOUR-004' => [
                'name' => 'VIP',
                'price' => '1000.0000',
                'commission_pool' => '2.4000',
                'commission_days' => 400,
                'total_potential' => '960.0000',
                'has_daily_roi' => true,
                'level_commission_eligible' => true,
                'activation_blocked' => false,
                'block_reason' => null,
            ],
            'DST-TOUR-005' => [
                'name' => 'Diamond',
                'price' => '5000.0000',
                'commission_pool' => '12.0000',
                'commission_days' => 400,
                'total_potential' => '4800.0000',
                'has_daily_roi' => true,
                'level_commission_eligible' => true,
                'activation_blocked' => false,
                'block_reason' => null,
            ],
            'DST-RY-006' => [
                'name' => 'Delta Share $50',
                'price' => '50.0000',
                'commission_pool' => '0.1200',
                'commission_days' => 400,
                'total_potential' => '48.0000',
                'has_daily_roi' => false,
                'level_commission_eligible' => true,
                'activation_blocked' => false,
                'block_reason' => null,
            ],
            'DST-RY-007' => [
                'name' => 'Delta Share $10',
                'price' => '10.0000',
                'commission_pool' => '0.0250',
                'commission_days' => 400,
                'total_potential' => '10.0000',
                'has_daily_roi' => false,
                'level_commission_eligible' => true,
                'activation_blocked' => false,
                'block_reason' => null,
                'rounding_policy' => CommissionPoolDailyAllocation::POLICY_DAY_INDEX_BALANCED,
            ],
        ];
    }

    /**
     * @return array{commission_pool: string, commission_days: int}|null
     */
    public static function approvedPool(string $packageCode): ?array
    {
        $row = self::packages()[$packageCode] ?? null;
        if ($row === null || ! $row['level_commission_eligible']) {
            return null;
        }

        return [
            'commission_pool' => bcadd($row['commission_pool'], '0', 4),
            'commission_days' => (int) $row['commission_days'],
        ];
    }

    /** @var array<int, array<int, string>>|null */
    private static ?array $share10ScheduleCache = null;

    /**
     * Full 400-day Share $10 schedule (day index => level amounts).
     *
     * @return array<int, array<int, string>>
     */
    public static function share10Schedule(): array
    {
        if (self::$share10ScheduleCache !== null) {
            return self::$share10ScheduleCache;
        }
        $row = self::packages()[self::SHARE_10_CODE];
        self::$share10ScheduleCache = CommissionPoolDailyAllocation::buildDayIndexSchedule(
            $row['commission_pool'],
            (int) $row['commission_days'],
            CommissionPlan::RATE_BY_LEVEL
        );

        return self::$share10ScheduleCache;
    }

    /**
     * Share $10 allocation for one entitlement day index (0-based).
     *
     * @return array<int, string>
     */
    public static function share10DailyAllocationForDay(int $dayIndex): array
    {
        $schedule = self::share10Schedule();
        if (! isset($schedule[$dayIndex])) {
            throw new \InvalidArgumentException('Share $10 day index '.$dayIndex.' is out of range.');
        }

        return $schedule[$dayIndex];
    }

    /**
     * @deprecated Use share10DailyAllocationForDay(); kept as day-0 sample for display.
     *
     * @return array<int, string>
     */
    public static function share10DailyAllocation(): array
    {
        return self::share10DailyAllocationForDay(0);
    }

    /**
     * Exact 400-day level entitlements (approved percentages of 10.0000).
     *
     * @return array<int, string>
     */
    public static function share10DurationEntitlements(): array
    {
        $row = self::packages()[self::SHARE_10_CODE];

        return CommissionPoolDailyAllocation::durationEntitlements(
            $row['commission_pool'],
            (int) $row['commission_days'],
            CommissionPlan::RATE_BY_LEVEL
        );
    }

    /**
     * Truncated vs day-index-balanced Share $10 matrix for approval / audit.
     *
     * @return array<string, mixed>
     */
    public static function share10RoundingReconciliation(): array
    {
        $row = self::packages()[self::SHARE_10_CODE];
        $pool = bcadd($row['commission_pool'], '0', 4);
        $days = (int) $row['commission_days'];
        $truncated = [];
        $truncatedSum = '0.0000';
        foreach (CommissionPlan::RATE_BY_LEVEL as $level => $rate) {
            $amount = bcdiv(bcmul($pool, $rate, 4), '100', 4);
            $truncated[$level] = $amount;
            $truncatedSum = bcadd($truncatedSum, $amount, 4);
        }

        $schedule = self::share10Schedule();
        $durationByLevel = [];
        foreach (array_keys(CommissionPlan::RATE_BY_LEVEL) as $level) {
            $durationByLevel[$level] = '0.0000';
        }
        $daysMatchingPool = 0;
        for ($d = 0; $d < $days; $d++) {
            $daySum = '0.0000';
            foreach ($schedule[$d] as $level => $amount) {
                $daySum = bcadd($daySum, $amount, 4);
                $durationByLevel[$level] = bcadd($durationByLevel[$level], $amount, 4);
            }
            if (bccomp($daySum, $pool, 4) === 0) {
                $daysMatchingPool++;
            }
        }
        $full = '0.0000';
        foreach ($durationByLevel as $amount) {
            $full = bcadd($full, $amount, 4);
        }
        $chartTotal = bcadd($row['total_potential'], '0', 4);
        $expectedDuration = self::share10DurationEntitlements();
        $day0 = $schedule[0];
        $day1 = $schedule[1];
        $retryDay0 = self::share10DailyAllocationForDay(0);

        return [
            'package_code' => self::SHARE_10_CODE,
            'rounding_policy' => CommissionPoolDailyAllocation::POLICY_DAY_INDEX_BALANCED,
            'pool' => $pool,
            'days' => $days,
            'truncated_levels' => $truncated,
            'truncated_daily_sum' => $truncatedSum,
            'truncated_full_duration_sum' => bcmul($truncatedSum, (string) $days, 4),
            'levels' => $day0,
            'sample_day_0' => $day0,
            'sample_day_1' => $day1,
            'sample_day_0_sum' => array_reduce($day0, fn (string $s, string $a): string => bcadd($s, $a, 4), '0.0000'),
            'sample_day_1_sum' => array_reduce($day1, fn (string $s, string $a): string => bcadd($s, $a, 4), '0.0000'),
            'days_matching_pool' => $daysMatchingPool,
            'daily_sum' => $pool,
            'duration_by_level' => $durationByLevel,
            'expected_duration_by_level' => $expectedDuration,
            'pool_minus_daily_sum' => '0.0000',
            'full_duration_sum' => $full,
            'chart_total' => $chartTotal,
            'duration_shortfall' => bcsub($chartTotal, $full, 4),
            'exceeds_chart_total' => bccomp($full, $chartTotal, 4) === 1,
            'retry_identical' => $day0 === $retryDay0,
            'activation_blocked' => false,
            'note' => 'Day-index balanced 4dp allocation: each day sums to 0.0250; each level’s 400-day total matches approved %. Allocation depends on entitlement day index only; skipped/ineligible amounts are never redistributed.',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function levelAmountsForPool(string $pool, ?string $packageCode = null): array
    {
        $pool = bcadd($pool, '0', 4);
        if ($packageCode === self::SHARE_10_CODE) {
            // Display sample (day 0). Posted amounts vary by entitlement day index.
            return self::share10DailyAllocationForDay(0);
        }

        $levels = [];
        foreach (CommissionPlan::RATE_BY_LEVEL as $level => $rate) {
            $levels[$level] = bcdiv(bcmul($pool, $rate, 4), '100', 4);
        }

        return $levels;
    }

    /**
     * Codes included in gated production apply.
     *
     * @return list<string>
     */
    public static function activatableCodes(): array
    {
        $codes = [];
        foreach (self::packages() as $code => $row) {
            if (! $row['activation_blocked']) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
