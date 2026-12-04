<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PackagePurchase;
use Carbon\CarbonImmutable;

class PackageIncomePolicy
{
    public function __construct(private readonly PackageIncomeDefinitionResolver $resolver)
    {
    }

    public function enabled(): bool
    {
        return (bool) config('deltasupport.package_income.enabled', false);
    }

    public function adminRootId(): string
    {
        return (string) config('deltasupport.package_income.admin_root_id', 'ST666666');
    }

    /**
     * Current package definition for catalog / eligibility display.
     * Prefer purchase snapshots via definitionForPurchase() inside accrual.
     *
     * @return array{roi_daily: string, roi_days: int, commission_pool: ?string, commission_days: ?int, source?: string, package_plan_version_id?: ?int}|null
     */
    public function definition(string $packageCode): ?array
    {
        return $this->resolver->forPackageCode($packageCode);
    }

    /**
     * @param  string|null  $businessDate  YYYY-MM-DD for effective-dated ROI overlays
     * @return array{roi_daily: string, roi_days: int, commission_pool: ?string, commission_days: ?int, source?: string, package_plan_version_id?: ?int}|null
     */
    public function definitionForPurchase(PackagePurchase $purchase, ?string $businessDate = null): ?array
    {
        return $this->resolver->forPurchase($purchase, $businessDate);
    }

    public function roiEligible(PackagePurchase $purchase, ?Package $package): bool
    {
        if (! $this->approved($purchase) || ! (bool) $package?->roi_eligible) {
            return false;
        }
        $definition = $this->definitionForPurchase($purchase);
        if ($definition === null || ! empty($definition['commission_only'])) {
            return false;
        }
        $daily = $definition['roi_daily'] ?? null;
        $days = $definition['roi_days'] ?? null;

        return $daily !== null && $daily !== '' && $days !== null && (int) $days > 0;
    }

    public function levelSourceEligible(PackagePurchase $purchase, ?Package $package): bool
    {
        $definition = $this->definitionForPurchase($purchase);
        if (! $this->approved($purchase)
            || $definition === null
            || $definition['commission_pool'] === null
            || $definition['commission_days'] === null
            || $definition['commission_days'] <= 0) {
            return false;
        }

        // Audited entitlement overlays restore Level Income for verified Gold/Premium purchases.
        if (! empty($definition['level_income_corrected'])) {
            return true;
        }

        return (bool) $package?->level_commission_eligible;
    }

    public function qualifiesAsDirect(PackagePurchase $purchase, ?Package $package): bool
    {
        if ($purchase->status !== PackagePurchase::APPROVED || ! $package?->level_commission_eligible) {
            return false;
        }

        return in_array($purchase->package_type, ReferralLevelEligibility::QUALIFYING_PACKAGE_TYPES, true)
            || $this->definitionForPurchase($purchase) !== null
            || $this->definition($purchase->package_code) !== null;
    }

    public function approvalDate(PackagePurchase $purchase): ?CarbonImmutable
    {
        if ($purchase->reviewed_at === null) {
            return null;
        }

        return CarbonImmutable::parse($purchase->reviewed_at)
            ->timezone(config('deltasupport.package_income.timezone'))
            ->startOfDay();
    }

    public function firstAccrualDate(PackagePurchase $purchase): ?CarbonImmutable
    {
        // Prefer immutable purchase term snapshot (new approvals after chart cutover).
        if (\Illuminate\Support\Facades\Schema::hasTable('package_income_terms')) {
            $term = \App\Models\PackageIncomeTerm::query()
                ->where('package_purchase_id', $purchase->id)
                ->first();
            if ($term !== null) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('package_income_terms', 'first_accrual_date')
                    && $term->first_accrual_date !== null) {
                    return CarbonImmutable::parse($term->first_accrual_date)
                        ->timezone($this->businessTimezone())
                        ->startOfDay();
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('package_income_terms', 'wait_days')
                    && $term->wait_days !== null) {
                    return $this->approvalDate($purchase)?->addDays((int) $term->wait_days);
                }
            }
        }

        // Linked plan version wait (chart plans use 9; legacy plans typically 10).
        $wait = (int) config('deltasupport.package_income.wait_days', 10);
        if ($purchase->package_plan_version_id) {
            $version = $purchase->planVersion;
            if ($version && $version->wait_days !== null) {
                $wait = (int) $version->wait_days;
            }
        }

        return $this->approvalDate($purchase)?->addDays($wait);
    }

    /**
     * Effective first date for Level Income only. Retroactive Level Income
     * corrections must never move the immutable ROI start date.
     *
     * @param  array<string, mixed>|null  $definition
     */
    public function levelIncomeFirstAccrualDate(PackagePurchase $purchase, ?array $definition = null): ?CarbonImmutable
    {
        $definition ??= $this->definitionForPurchase($purchase);
        $override = $definition['level_income_first_accrual_date'] ?? null;
        if ($override !== null) {
            return CarbonImmutable::parse($override, $this->businessTimezone())->startOfDay();
        }

        return $this->firstAccrualDate($purchase);
    }

    public function businessTimezone(): string
    {
        return (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
    }

    /**
     * Wait days for a NEW approval snapshot. Prefers linked plan version, else legacy config (10).
     */
    public function waitDaysForNewApproval(PackagePurchase $purchase): int
    {
        if ($purchase->package_plan_version_id) {
            $version = $purchase->planVersion;
            if ($version && $version->wait_days !== null) {
                return max(0, (int) $version->wait_days);
            }
        }

        return max(0, (int) config('deltasupport.package_income.wait_days', 10));
    }

    public function lastAccrualDate(CarbonImmutable $first, int $days): ?CarbonImmutable
    {
        if ($days < 1) {
            return null;
        }

        return $first->addDays($days - 1);
    }

    public function withinWindow(CarbonImmutable $businessDate, CarbonImmutable $first, int $days): bool
    {
        $last = $this->lastAccrualDate($first, $days);
        if ($last === null) {
            return false;
        }

        return $businessDate->greaterThanOrEqualTo($first) && $businessDate->lessThanOrEqualTo($last);
    }

    public function levelAmount(string $pool, int $level, ?string $rate = null): ?string
    {
        $rate ??= app(LevelIncomeRuleResolver::class)->rateForLevel($level);
        if ($rate === null) {
            return null;
        }

        return bcdiv(bcmul($pool, $rate, 4), '100', 4);
    }

    /**
     * Level amount using purchase-scoped Level Income rates (applicability-aware).
     * DST-RY-007 uses day-index balanced 4dp allocation (entitlement calendar day,
     * not payment-success count). Truncated levelAmount is not used for that code.
     */
    public function levelAmountForPurchase(string $pool, int $level, PackagePurchase $purchase, string $businessDate): ?string
    {
        $rate = app(LevelIncomeRuleResolver::class)->rateForLevelForPurchase($purchase, $businessDate, $level);

        if ((string) $purchase->package_code === \App\Support\SevenPackageLevelIncome::SHARE_10_CODE) {
            $first = $this->levelIncomeFirstAccrualDate($purchase);
            if ($first === null) {
                return null;
            }
            $biz = CarbonImmutable::parse($businessDate, $this->businessTimezone())->startOfDay();
            $dayIndex = (int) $first->diffInDays($biz, false);
            $days = (int) (\App\Support\SevenPackageLevelIncome::packages()[\App\Support\SevenPackageLevelIncome::SHARE_10_CODE]['commission_days'] ?? 400);
            if ($dayIndex < 0 || $dayIndex >= $days) {
                return null;
            }
            $allocated = \App\Support\SevenPackageLevelIncome::share10DailyAllocationForDay($dayIndex);

            return $allocated[$level] ?? null;
        }

        return $this->levelAmount($pool, $level, $rate);
    }

    private function approved(PackagePurchase $purchase): bool
    {
        return $purchase->status === PackagePurchase::APPROVED && $purchase->reviewed_at !== null;
    }
}
