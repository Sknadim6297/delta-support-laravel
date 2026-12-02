<?php

namespace App\Support;

use App\Services\CommissionPlan;
use InvalidArgumentException;

/**
 * Deterministic 4dp Level Income allocation helpers.
 *
 * Day-index balanced mode (Share $10): each calendar entitlement day’s full-level
 * potential sums to the daily pool, while each level’s sum over all days equals its
 * exact percentage of the duration total. Allocation is a pure function of day index
 * (not payment success count). Skipped/ineligible credits are never redistributed.
 */
final class CommissionPoolDailyAllocation
{
    public const SCALE = 4;

    public const UNIT = '0.0001';

    public const POLICY_LARGEST_REMAINDER = 'largest_remainder_4dp_v1';

    public const POLICY_DAY_INDEX_BALANCED = 'day_index_balanced_4dp_v1';

    /**
     * Static largest-remainder allocation (same every day). Prefer day-index balanced
     * when per-level duration entitlements must match approved percentages exactly.
     *
     * @param  array<int, string>  $rateByLevel
     * @return array<int, string>
     */
    public static function allocate(string $pool, array $rateByLevel): array
    {
        $pool = bcadd($pool, '0', self::SCALE);
        if (bccomp($pool, '0', self::SCALE) <= 0) {
            throw new InvalidArgumentException('Commission pool must be positive.');
        }
        if ($rateByLevel === []) {
            throw new InvalidArgumentException('Rate chart is empty.');
        }

        ksort($rateByLevel, SORT_NUMERIC);
        self::assertRatesTotalOneHundred($rateByLevel);

        $poolUnits = (int) bcmul($pool, '10000', 0);
        $floors = [];
        $remainders = [];
        $floorSum = 0;
        foreach ($rateByLevel as $level => $rate) {
            $rateBp = (int) bcmul(bcadd((string) $rate, '0', 4), '10000', 0);
            $product = $poolUnits * $rateBp;
            $floor = intdiv($product, 1_000_000);
            $floors[(int) $level] = $floor;
            $remainders[(int) $level] = $product % 1_000_000;
            $floorSum += $floor;
        }

        $leftover = $poolUnits - $floorSum;
        if ($leftover < 0) {
            throw new InvalidArgumentException('Floor allocation exceeded the pool.');
        }

        $order = array_keys($remainders);
        usort($order, function (int $a, int $b) use ($remainders): int {
            $cmp = $remainders[$b] <=> $remainders[$a];

            return $cmp !== 0 ? $cmp : $a <=> $b;
        });
        for ($i = 0; $i < $leftover; $i++) {
            $floors[$order[$i]]++;
        }

        return self::unitsToAmounts($floors, $poolUnits);
    }

    /**
     * One entitlement day's level amounts (0-based day index).
     *
     * @param  array<int, string>  $rateByLevel
     * @return array<int, string>
     */
    public static function allocateForDayIndex(
        string $pool,
        int $durationDays,
        int $dayIndex,
        array $rateByLevel
    ): array {
        $schedule = self::buildDayIndexSchedule($pool, $durationDays, $rateByLevel);
        if ($dayIndex < 0 || $dayIndex >= $durationDays) {
            throw new InvalidArgumentException('Day index is outside the commission duration.');
        }

        return $schedule[$dayIndex];
    }

    /**
     * Full schedule: dayIndex => (level => amount).
     *
     * @param  array<int, string>  $rateByLevel
     * @return array<int, array<int, string>>
     */
    public static function buildDayIndexSchedule(
        string $pool,
        int $durationDays,
        array $rateByLevel
    ): array {
        $pool = bcadd($pool, '0', self::SCALE);
        if ($durationDays < 1) {
            throw new InvalidArgumentException('Duration days must be at least 1.');
        }
        ksort($rateByLevel, SORT_NUMERIC);
        self::assertRatesTotalOneHundred($rateByLevel);

        $dailyPoolUnits = (int) bcmul($pool, '10000', 0);
        $totalUnits = $dailyPoolUnits * $durationDays;
        $entitlements = [];
        $check = 0;
        foreach ($rateByLevel as $level => $rate) {
            $rateBp = (int) bcmul(bcadd((string) $rate, '0', 4), '10000', 0);
            $product = $totalUnits * $rateBp;
            if ($product % 1_000_000 !== 0) {
                throw new InvalidArgumentException(
                    'Duration entitlement for level '.$level.' is not an exact 0.0001 USDT multiple.'
                );
            }
            $units = intdiv($product, 1_000_000);
            $entitlements[(int) $level] = $units;
            $check += $units;
        }
        if ($check !== $totalUnits) {
            throw new InvalidArgumentException('Level duration entitlements do not sum to the chart total.');
        }

        $allocated = [];
        foreach (array_keys($entitlements) as $level) {
            $allocated[$level] = 0;
        }

        $schedule = [];
        for ($day = 0; $day < $durationDays; $day++) {
            $floors = [];
            $fracs = [];
            $floorSum = 0;
            foreach ($entitlements as $level => $entitlement) {
                // desire = entitlement*(day+1)/duration - allocated
                $desireNum = $entitlement * ($day + 1) - $allocated[$level] * $durationDays;
                if ($desireNum < 0) {
                    throw new InvalidArgumentException('Negative desire at day '.$day.' level '.$level.'.');
                }
                $floor = intdiv($desireNum, $durationDays);
                $frac = $desireNum % $durationDays;
                $floors[$level] = $floor;
                $fracs[$level] = $frac;
                $floorSum += $floor;
            }

            $leftover = $dailyPoolUnits - $floorSum;
            if ($leftover < 0) {
                throw new InvalidArgumentException('Day '.$day.' floor sum exceeded the daily pool.');
            }

            $order = array_keys($fracs);
            usort($order, function (int $a, int $b) use ($fracs): int {
                $cmp = $fracs[$b] <=> $fracs[$a];

                return $cmp !== 0 ? $cmp : $a <=> $b;
            });
            for ($i = 0; $i < $leftover; $i++) {
                $floors[$order[$i]]++;
            }

            $dayUnits = 0;
            $dayAmounts = [];
            foreach ($floors as $level => $units) {
                $allocated[$level] += $units;
                $dayUnits += $units;
                $dayAmounts[$level] = bcdiv((string) $units, '10000', self::SCALE);
            }
            if ($dayUnits !== $dailyPoolUnits) {
                throw new InvalidArgumentException('Day '.$day.' allocation does not equal the daily pool.');
            }
            $schedule[$day] = $dayAmounts;
        }

        foreach ($entitlements as $level => $entitlement) {
            if ($allocated[$level] !== $entitlement) {
                throw new InvalidArgumentException(
                    'Level '.$level.' allocated '.$allocated[$level].' units, expected '.$entitlement.'.'
                );
            }
        }

        return $schedule;
    }

    /**
     * Exact duration entitlements (pool × days × rate / 100) at 4dp.
     *
     * @param  array<int, string>  $rateByLevel
     * @return array<int, string>
     */
    public static function durationEntitlements(string $pool, int $durationDays, array $rateByLevel): array
    {
        $total = bcmul(bcadd($pool, '0', 4), (string) $durationDays, 4);
        $out = [];
        foreach ($rateByLevel as $level => $rate) {
            $out[(int) $level] = bcdiv(bcmul($total, bcadd((string) $rate, '0', 4), 8), '100', 4);
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    public static function allocateBaseline(string $pool): array
    {
        return self::allocate($pool, CommissionPlan::RATE_BY_LEVEL);
    }

    /**
     * @param  array<int, string>  $rateByLevel
     */
    private static function assertRatesTotalOneHundred(array $rateByLevel): void
    {
        $rateSum = '0.0000';
        foreach ($rateByLevel as $rate) {
            $rateSum = bcadd($rateSum, bcadd((string) $rate, '0', 4), 4);
        }
        if (bccomp($rateSum, '100.0000', 4) !== 0) {
            throw new InvalidArgumentException('Rate chart must total exactly 100.0000%.');
        }
    }

    /**
     * @param  array<int, int>  $floors
     * @return array<int, string>
     */
    private static function unitsToAmounts(array $floors, int $poolUnits): array
    {
        $out = [];
        $check = 0;
        foreach ($floors as $level => $units) {
            $out[$level] = bcdiv((string) $units, '10000', self::SCALE);
            $check += $units;
        }
        if ($check !== $poolUnits) {
            throw new InvalidArgumentException('Allocated units do not equal the pool.');
        }

        return $out;
    }
}
