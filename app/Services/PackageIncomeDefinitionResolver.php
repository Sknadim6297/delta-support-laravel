<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Explicit source-selection for daily ROI definitions.
 *
 * Catalog (forPackageCode) — future purchases / Auto ROI status:
 * 1) Legacy config when package.income_source=legacy_config and a config row exists
 * 2) Published DB version with accrual_authority when income_source=database
 *
 * Purchase (forPurchase) — immutable entitlement, never invents history:
 * 1) Valid income-term ROI snapshot
 * 2) Purchase-linked package_plan_version
 * 3) Legacy config code only (GOLD/PREMIUM historical path)
 * 4) Otherwise null — never unrestricted current-catalog fallback
 *
 * Never credits wallets. Never enables associate posting.
 */
class PackageIncomeDefinitionResolver
{
    public const SOURCE_SNAPSHOT = 'purchase_snapshot';

    public const SOURCE_PURCHASE_VERSION = 'purchase_plan_version';

    public const SOURCE_LEGACY_CONFIG = 'legacy_config';

    public const SOURCE_DATABASE = 'database_plan_version';

    public const SOURCE_ENTITLEMENT_CORRECTION = 'level_income_entitlement_correction';

    public const SOURCE_ROI_ENTITLEMENT_CORRECTION = 'roi_entitlement_correction';

    /**
     * @return array{roi_daily: string, roi_days: int, commission_pool: ?string, commission_days: ?int, source: string, package_plan_version_id: ?int}|null
     */
    public function forPackageCode(string $packageCode): ?array
    {
        $package = Package::query()->where('code', $packageCode)->first();
        $legacy = $this->legacyConfig($packageCode);

        if ($package === null) {
            return $legacy === null ? null : $legacy + [
                'source' => self::SOURCE_LEGACY_CONFIG,
                'package_plan_version_id' => null,
            ];
        }

        $mode = (string) ($package->income_source ?? Package::INCOME_SOURCE_LEGACY);

        if ($mode === Package::INCOME_SOURCE_LEGACY) {
            if ($legacy !== null) {
                return $legacy + [
                    'source' => self::SOURCE_LEGACY_CONFIG,
                    'package_plan_version_id' => null,
                ];
            }

            // legacy_config with no config row: catalog stays closed until an authorized DB cutover.
            return null;
        }

        if ($mode === Package::INCOME_SOURCE_DATABASE) {
            $version = $this->authoritativeVersion($package);
            $definition = $version?->asIncomeDefinition();
            if ($definition !== null) {
                return $definition + [
                    'source' => self::SOURCE_DATABASE,
                    'package_plan_version_id' => $version->id,
                ];
            }

            return null;
        }

        // Unknown mode: prefer legacy when present, else authorized DB.
        if ($legacy !== null) {
            return $legacy + [
                'source' => self::SOURCE_LEGACY_CONFIG,
                'package_plan_version_id' => null,
            ];
        }

        $version = $this->authoritativeVersion($package);
        $definition = $version?->asIncomeDefinition();
        if ($definition !== null) {
            return $definition + [
                'source' => self::SOURCE_DATABASE,
                'package_plan_version_id' => $version->id,
            ];
        }

        return null;
    }

    /**
     * Purchase-specific entitlement. Does not use the current package catalog as a
     * fallback for approved purchases that lack a snapshot or linked plan version,
     * except for codes that still resolve from immutable legacy config.
     *
     * @param  string|null  $businessDate  YYYY-MM-DD accrual date for effective-dated overlays
     * @return array{roi_daily: string, roi_days: int, commission_pool: ?string, commission_days: ?int, source: string, package_plan_version_id: ?int}|null
     */
    public function forPurchase(PackagePurchase $purchase, ?string $businessDate = null): ?array
    {
        $definition = null;
        $emptyTermLock = false;
        $term = $this->incomeTermRow($purchase);
        if ($term !== null) {
            $definition = $this->definitionFromIncomeTerm($term);
            // Empty stub terms intentionally lock out legacy/catalog invention.
            // Audited ROI overlays below are the only unlock path for those rows.
            if ($definition === null) {
                $emptyTermLock = true;
            }
        }

        if ($definition === null
            && ! $emptyTermLock
            && Schema::hasColumn('package_purchases', 'package_plan_version_id')
            && $purchase->package_plan_version_id) {
            $version = PackagePlanVersion::query()->find($purchase->package_plan_version_id);
            $fromVersion = $version?->asIncomeDefinition();
            if ($fromVersion !== null) {
                $definition = $fromVersion + [
                    'source' => self::SOURCE_PURCHASE_VERSION,
                    'package_plan_version_id' => $version->id,
                ];
            }
        }

        if ($definition === null && ! $emptyTermLock) {
            // No term/version ROI: only legacy config codes (historical GOLD/PREMIUM).
            $legacy = $this->legacyConfig((string) $purchase->package_code);
            if ($legacy !== null) {
                $definition = $legacy + [
                    'source' => self::SOURCE_LEGACY_CONFIG,
                    'package_plan_version_id' => null,
                ];
            }
        }

        // Audited ROI overlays may restore entitlement when term ROI fields were null.
        $definition = $this->applyRoiEntitlementCorrection($purchase, $definition, $businessDate);
        return $this->applyLevelIncomeEntitlementCorrection($purchase, $definition);
    }

    /**
     * Overlay audited ROI entitlement corrections without rewriting term rows.
     * Effective-dated rows apply only on/after effective_from (business date, else today IST).
     *
     * @param  array<string, mixed>|null  $definition
     * @return array<string, mixed>|null
     */
    private function applyRoiEntitlementCorrection(PackagePurchase $purchase, ?array $definition, ?string $businessDate = null): ?array
    {
        if (! Schema::hasTable('package_roi_entitlement_corrections')) {
            return $definition;
        }

        $correction = \App\Models\PackageRoiEntitlementCorrection::query()
            ->where('package_purchase_id', $purchase->id)
            ->first();
        if ($correction === null) {
            return $definition;
        }

        if ($correction->effective_from !== null) {
            $from = \Carbon\CarbonImmutable::parse($correction->effective_from->toDateString())->toDateString();
            $asOf = $businessDate;
            if ($asOf === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf)) {
                $asOf = \Carbon\CarbonImmutable::now(
                    (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata')
                )->toDateString();
            }
            if ($asOf < $from) {
                return $definition;
            }
        }

        $definition ??= [
            'commission_pool' => null,
            'commission_days' => null,
            'package_plan_version_id' => $purchase->package_plan_version_id,
        ];

        $definition['roi_daily'] = bcadd((string) $correction->roi_daily, '0', 4);
        $definition['roi_days'] = (int) $correction->roi_days;
        $preserveUncapped = Schema::hasColumn('package_roi_entitlement_corrections', 'preserve_uncapped')
            && (bool) $correction->preserve_uncapped;
        if (! $preserveUncapped) {
            $definition['total_return_cap'] = bcadd((string) $correction->total_return_cap, '0', 4);
            $definition['final_day_amount'] = bcadd((string) $correction->final_day_amount, '0', 4);
        } else {
            unset($definition['total_return_cap'], $definition['final_day_amount']);
        }
        $definition['rounding_policy'] = (string) $correction->rounding_policy;
        $definition['display_daily'] = $correction->display_daily !== null
            ? bcadd((string) $correction->display_daily, '0', 4)
            : null;
        $definition['display_monthly'] = $correction->display_monthly !== null
            ? bcadd((string) $correction->display_monthly, '0', 4)
            : null;
        $definition['roi_entitlement_corrected'] = true;
        $definition['roi_correction_effective_from'] = $correction->effective_from
            ? $correction->effective_from->toDateString()
            : null;
        $definition['source'] = self::SOURCE_ROI_ENTITLEMENT_CORRECTION;

        return $definition;
    }

    /**
     * Overlay audited Level Income entitlement corrections without rewriting term rows.
     *
     * @param  array<string, mixed>|null  $definition
     * @return array<string, mixed>
     */
    private function applyLevelIncomeEntitlementCorrection(PackagePurchase $purchase, ?array $definition): ?array
    {
        if (! Schema::hasTable('package_level_income_entitlement_corrections')) {
            return $definition;
        }

        $correction = \App\Models\PackageLevelIncomeEntitlementCorrection::query()
            ->where('package_purchase_id', $purchase->id)
            ->first();
        if ($correction === null) {
            return $definition;
        }

        $definition ??= [
            'roi_daily' => null,
            'roi_days' => null,
            'commission_pool' => null,
            'commission_days' => null,
            'package_plan_version_id' => $purchase->package_plan_version_id,
            'commission_only' => true,
        ];
        $definition['commission_pool'] = bcadd((string) $correction->commission_pool, '0', 4);
        $definition['commission_days'] = (int) $correction->commission_days;
        $definition['level_income_corrected'] = true;
        if (Schema::hasColumn('package_level_income_entitlement_corrections', 'effective_first_accrual_date')) {
            $definition['level_income_first_accrual_date'] = $correction->effective_first_accrual_date?->toDateString();
        }
        if (Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')) {
            $definition['level_income_recovery_class'] = (string) $correction->recovery_class;
        }
        if (empty($definition['roi_entitlement_corrected'])) {
            $definition['source'] = self::SOURCE_ENTITLEMENT_CORRECTION;
        }

        return $definition;
    }

    /**
     * Catalog definition for NEW snapshot recording after a plan version was attached.
     * Prefer the purchase-linked version; otherwise the current authorized catalog.
     *
     * @return array{roi_daily: string, roi_days: int, commission_pool: ?string, commission_days: ?int, source: string, package_plan_version_id: ?int}|null
     */
    public function forNewApprovalSnapshot(PackagePurchase $purchase): ?array
    {
        if (Schema::hasColumn('package_purchases', 'package_plan_version_id')
            && $purchase->package_plan_version_id) {
            $version = PackagePlanVersion::query()->find($purchase->package_plan_version_id);
            $definition = $version?->asIncomeDefinition();
            if ($definition !== null) {
                $payload = $definition + [
                    'source' => self::SOURCE_PURCHASE_VERSION,
                    'package_plan_version_id' => $version->id,
                ];

                // Only fill omitted Gold/Premium pools when the linked plan still enables Level Income.
                return $version->level_commission_eligible
                    ? $this->fillApprovedLevelCommission((string) $purchase->package_code, $payload)
                    : $payload;
            }
        }

        $catalog = $this->forPackageCode((string) $purchase->package_code);
        if ($catalog === null) {
            return null;
        }

        $package = Package::query()->where('code', (string) $purchase->package_code)->first();
        if ($package !== null && ! $package->level_commission_eligible) {
            return $catalog;
        }

        return $this->fillApprovedLevelCommission((string) $purchase->package_code, $catalog);
    }

    /**
     * New approvals only. Fills a null Gold/Premium pool from the approved chart
     * definition when the active plan omitted it. Does not fill intentionally
     * disabled Level Income plans. Does not rewrite an existing purchase snapshot.
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function fillApprovedLevelCommission(string $packageCode, array $definition): array
    {
        $approved = \App\Support\PackageExactReturn::approvedLevelCommission($packageCode);
        if ($approved === null) {
            return $definition;
        }
        if (($definition['commission_pool'] ?? null) === null) {
            $definition['commission_pool'] = $approved['commission_pool'];
        }
        if (($definition['commission_days'] ?? null) === null) {
            $definition['commission_days'] = $approved['commission_days'];
        }

        return $definition;
    }

    public function activeVersionForPackage(Package $package): ?PackagePlanVersion
    {
        if ($package->active_plan_version_id) {
            $version = PackagePlanVersion::query()
                ->whereKey($package->active_plan_version_id)
                ->where('package_id', $package->id)
                ->where('status', PackagePlanVersion::STATUS_PUBLISHED)
                ->first();
            if ($version) {
                return $version;
            }
        }

        return PackagePlanVersion::query()
            ->where('package_id', $package->id)
            ->where('status', PackagePlanVersion::STATUS_PUBLISHED)
            ->orderByDesc('version_number')
            ->first();
    }

    public function authoritativeVersion(Package $package): ?PackagePlanVersion
    {
        $version = $this->activeVersionForPackage($package);
        if ($version === null || ! $version->accrual_authority) {
            return null;
        }

        return $version;
    }

    /**
     * Approved purchases that lack a clear ROI entitlement (for admin review).
     * Does not invent terms. Does not credit wallets.
     *
     * @return Collection<int, array{purchase_id: int, reference: string, member_id: string, reason: string}>
     */
    public function ambiguousApprovedPurchases(Package $package): Collection
    {
        return PackagePurchase::query()
            ->where('package_id', $package->id)
            ->where('status', PackagePurchase::APPROVED)
            ->orderBy('id')
            ->get()
            ->map(function (PackagePurchase $purchase): ?array {
                if ($this->forPurchase($purchase) !== null) {
                    return null;
                }

                $term = $this->incomeTermRow($purchase);
                $reason = 'no_roi_entitlement';
                if ($term === null && ! $purchase->package_plan_version_id) {
                    $reason = 'missing_snapshot_and_plan_version';
                } elseif ($term !== null && ($term->monthly_amount === null || $term->duration_months === null)) {
                    $reason = 'income_term_without_roi_fields';
                } elseif ($purchase->package_plan_version_id) {
                    $reason = 'linked_plan_version_has_no_roi';
                }

                return [
                    'purchase_id' => (int) $purchase->id,
                    'reference' => (string) $purchase->reference,
                    'member_id' => (string) $purchase->member_id,
                    'reason' => $reason,
                ];
            })
            ->filter()
            ->values();
    }

    private function incomeTermRow(PackagePurchase $purchase): ?PackageIncomeTerm
    {
        if (! Schema::hasTable('package_income_terms')) {
            return null;
        }

        return PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first();
    }

    /**
     * @return array{
     *   roi_daily: string,
     *   roi_days: int,
     *   commission_pool: ?string,
     *   commission_days: ?int,
     *   total_return_cap: ?string,
     *   rounding_policy: ?string,
     *   final_day_amount: ?string,
     *   display_daily: ?string,
     *   display_monthly: ?string,
     *   source: string,
     *   package_plan_version_id: ?int
     * }|null
     */
    private function definitionFromIncomeTerm(PackageIncomeTerm $term): ?array
    {
        $planVersionId = $term->package_plan_version_id ? (int) $term->package_plan_version_id : null;
        $linkedPlan = null;
        if ($planVersionId !== null) {
            $linkedPlan = PackagePlanVersion::query()->find($planVersionId);
        }

        $commissionPool = $term->commission_base === null || $term->commission_base === ''
            ? null
            : bcadd((string) $term->commission_base, '0', 4);

        // Prefer immutable term snapshot; otherwise the purchase-linked immutable plan version.
        // Never invent from the current catalog or live legacy config.
        $commissionDays = null;
        if (Schema::hasColumn('package_income_terms', 'commission_days')
            && $term->commission_days !== null
            && (int) $term->commission_days > 0) {
            $commissionDays = (int) $term->commission_days;
        } elseif ($linkedPlan !== null && $linkedPlan->commission_days !== null && (int) $linkedPlan->commission_days > 0) {
            $commissionDays = (int) $linkedPlan->commission_days;
        }

        // Pool may also come from the linked immutable plan when the term omitted it
        // (post-activation defect terms linked to a later-corrected plan stay on the old version).
        if ($commissionPool === null && $linkedPlan !== null && $linkedPlan->commission_pool !== null) {
            $commissionPool = bcadd((string) $linkedPlan->commission_pool, '0', 4);
        }

        $hasRoi = $term->monthly_amount !== null
            && $term->duration_months !== null
            && (int) $term->duration_months >= 1;
        $hasCommission = $commissionPool !== null && $commissionDays !== null && $commissionDays > 0;

        if (! $hasRoi && ! $hasCommission) {
            return null;
        }

        return [
            'roi_daily' => $hasRoi ? bcadd((string) $term->monthly_amount, '0', 4) : null,
            'roi_days' => $hasRoi ? (int) $term->duration_months : null,
            'commission_pool' => $commissionPool,
            'commission_days' => $commissionDays,
            'total_return_cap' => $term->total_return_cap === null ? null : bcadd((string) $term->total_return_cap, '0', 4),
            'rounding_policy' => $hasRoi ? $term->rounding_policy : null,
            'final_day_amount' => $term->final_day_amount === null ? null : bcadd((string) $term->final_day_amount, '0', 4),
            'display_daily' => $term->display_daily === null ? null : bcadd((string) $term->display_daily, '0', 4),
            'display_monthly' => $term->display_monthly === null ? null : bcadd((string) $term->display_monthly, '0', 4),
            'source' => self::SOURCE_SNAPSHOT,
            'package_plan_version_id' => $planVersionId,
            'commission_only' => ! $hasRoi && $hasCommission,
        ];
    }

    /**
     * @return array{
     *   roi_daily: string,
     *   roi_days: int,
     *   commission_pool: ?string,
     *   commission_days: ?int,
     *   total_return_cap: ?string,
     *   rounding_policy: ?string,
     *   final_day_amount: ?string,
     *   display_daily: ?string,
     *   display_monthly: ?string
     * }|null
     */
    private function legacyConfig(string $packageCode): ?array
    {
        $rules = config('deltasupport.package_income.packages.'.$packageCode);
        if (! is_array($rules) || ! isset($rules['roi_daily'], $rules['roi_days'])) {
            return null;
        }

        $hasPool = array_key_exists('commission_pool', $rules) && $rules['commission_pool'] !== null;

        return [
            'roi_daily' => bcadd((string) $rules['roi_daily'], '0', 4),
            'roi_days' => (int) $rules['roi_days'],
            'commission_pool' => $hasPool ? bcadd((string) $rules['commission_pool'], '0', 4) : null,
            'commission_days' => array_key_exists('commission_days', $rules) && $rules['commission_days'] !== null
                ? (int) $rules['commission_days']
                : null,
            // Historical legacy Gold/Premium: fixed daily × days (no exact-cap final-day policy).
            'total_return_cap' => null,
            'rounding_policy' => \App\Support\PackageExactReturn::POLICY_FIXED_DAILY,
            'final_day_amount' => null,
            'display_daily' => null,
            'display_monthly' => null,
        ];
    }
}
