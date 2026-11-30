<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Strictly read-only purchase-level ROI entitlement audit.
 * Never posts income, never mutates wallets, never updates packages or terms.
 */
class PackagePurchaseRoiEntitlementAudit
{
    /** @var list<string> */
    public const ROI_TIER_CODES = [
        'DST-TOUR-001',
        'DST-ROI-002',
        'DST-TOUR-003',
        'DST-TOUR-004',
        'DST-TOUR-005',
    ];

    public function __construct(
        private readonly PackageIncomeDefinitionResolver $resolver,
        private readonly PackageIncomePolicy $policy,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function report(?string $packageCode = null, bool $nullOnly = false): array
    {
        $codes = $packageCode !== null && $packageCode !== ''
            ? [$packageCode]
            : array_merge(self::ROI_TIER_CODES, ['DST-RY-006']);

        $purchases = PackagePurchase::query()
            ->where('status', PackagePurchase::APPROVED)
            ->whereIn('package_code', $codes)
            ->orderBy('package_code')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($purchases as $purchase) {
            $row = $this->rowForPurchase($purchase);
            if ($nullOnly && ($row['entitled'] ?? false) === true) {
                continue;
            }
            $rows[] = $row;
        }

        $byCode = [];
        foreach ($rows as $row) {
            $code = (string) $row['package_code'];
            if (! isset($byCode[$code])) {
                $byCode[$code] = [
                    'approved' => 0,
                    'entitled' => 0,
                    'null_entitlement' => 0,
                    'credited_sum' => '0.0000',
                    'entitled_max_liability' => '0.0000',
                ];
            }
            $byCode[$code]['approved']++;
            if ($row['entitled']) {
                $byCode[$code]['entitled']++;
                if ($row['roi_daily'] !== null && $row['roi_days'] !== null) {
                    $byCode[$code]['entitled_max_liability'] = bcadd(
                        $byCode[$code]['entitled_max_liability'],
                        bcmul((string) $row['roi_daily'], (string) $row['roi_days'], 4),
                        4
                    );
                }
            } else {
                $byCode[$code]['null_entitlement']++;
            }
            $byCode[$code]['credited_sum'] = bcadd($byCode[$code]['credited_sum'], (string) $row['credited_sum'], 4);
        }

        $catalog = [];
        foreach ($codes as $code) {
            $package = Package::query()->where('code', $code)->first();
            $def = $this->policy->definition($code);
            $catalog[$code] = [
                'exists' => $package !== null,
                'name' => $package?->name,
                'price_usd' => $package !== null ? (string) $package->price_usd : null,
                'package_type' => $package !== null ? (string) $package->package_type : null,
                'income_source' => $package !== null ? (string) $package->income_source : null,
                'auto_roi_enabled' => $package !== null ? (bool) $package->auto_roi_enabled : null,
                'active_plan_version_id' => $package?->active_plan_version_id,
                'catalog_roi_daily' => $def['roi_daily'] ?? null,
                'catalog_roi_days' => $def['roi_days'] ?? null,
                'catalog_source' => $def['source'] ?? null,
            ];
        }

        $nullRows = array_values(array_filter($rows, fn (array $r): bool => ! $r['entitled']));
        $premiumRows = array_values(array_filter(
            $rows,
            fn (array $r): bool => $r['package_code'] === 'DST-TOUR-003'
        ));

        return [
            'mutates' => false,
            'generated_at' => now()->toIso8601String(),
            'database' => (string) DB::connection()->getDatabaseName(),
            'timezone' => (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata'),
            'wait_days' => (int) config('deltasupport.package_income.wait_days', 10),
            'tour_posting_authorized' => (bool) config('deltasupport.package_income.tour_posting_authorized', false),
            'filters' => [
                'package_code' => $packageCode,
                'null_only' => $nullOnly,
            ],
            'catalog' => $catalog,
            'summary_by_code' => $byCode,
            'totals' => [
                'approved_rows_in_report' => count($rows),
                'entitled' => count(array_filter($rows, fn (array $r): bool => $r['entitled'])),
                'null_entitlement' => count($nullRows),
                'credited_sum' => array_reduce(
                    $rows,
                    fn (string $carry, array $r): string => bcadd($carry, (string) $r['credited_sum'], 4),
                    '0.0000'
                ),
            ],
            'null_entitlements' => $nullRows,
            'premium_purchases' => $premiumRows,
            'purchases' => $rows,
            'read_only_note' => 'This audit never posts ROI, never updates package_income_terms, and never changes financial authorization flags.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rowForPurchase(PackagePurchase $purchase): array
    {
        $definition = $this->resolver->forPurchase($purchase);
        $term = $this->incomeTerm($purchase);
        $credited = $this->creditedTotals((int) $purchase->id);

        $nullReason = null;
        if ($definition === null) {
            if ($term !== null && ($term->monthly_amount === null || $term->duration_months === null)) {
                $nullReason = 'income_term_without_roi_fields';
            } elseif ($term === null && ! $purchase->package_plan_version_id) {
                $nullReason = 'no_term_no_plan_version_no_legacy';
            } elseif ($purchase->package_plan_version_id) {
                $nullReason = 'linked_plan_version_has_no_roi';
            } else {
                $nullReason = 'no_roi_entitlement';
            }
        }

        $entitledMax = null;
        $remainingLiability = null;
        if ($definition !== null) {
            $entitledMax = bcmul((string) $definition['roi_daily'], (string) $definition['roi_days'], 4);
            $remainingLiability = bcsub($entitledMax, (string) $credited['sum'], 4);
            if (bccomp($remainingLiability, '0', 4) < 0) {
                $remainingLiability = '0.0000';
            }
        }

        return [
            'purchase_id' => (int) $purchase->id,
            'reference' => (string) $purchase->reference,
            'member_id' => (string) $purchase->member_id,
            'package_code' => (string) $purchase->package_code,
            'package_name' => (string) $purchase->package_name,
            'price_usd' => (string) $purchase->price_usd,
            'status' => (string) $purchase->status,
            'submitted_at' => optional($purchase->submitted_at)?->toDateTimeString(),
            'reviewed_at' => optional($purchase->reviewed_at)?->toDateTimeString(),
            'package_plan_version_id' => $purchase->package_plan_version_id
                ? (int) $purchase->package_plan_version_id
                : null,
            'income_term' => $term === null ? null : [
                'id' => (int) $term->id,
                'income_definition_source' => $term->income_definition_source,
                'monthly_amount_stores_daily_roi' => $term->monthly_amount === null
                    ? null
                    : (string) $term->monthly_amount,
                'duration_months_stores_roi_days' => $term->duration_months === null
                    ? null
                    : (int) $term->duration_months,
                'commission_base' => $term->commission_base === null ? null : (string) $term->commission_base,
                'package_plan_version_id' => $term->package_plan_version_id
                    ? (int) $term->package_plan_version_id
                    : null,
                'snapshotted_at' => optional($term->snapshotted_at)?->toDateTimeString(),
            ],
            'entitled' => $definition !== null,
            'null_reason' => $nullReason,
            'roi_daily' => $definition['roi_daily'] ?? null,
            'roi_days' => $definition['roi_days'] ?? null,
            'commission_pool' => $definition['commission_pool'] ?? null,
            'entitlement_source' => $definition['source'] ?? null,
            'entitlement_plan_version_id' => $definition['package_plan_version_id'] ?? null,
            'entitled_max_liability' => $entitledMax,
            'credited_rows' => $credited['rows'],
            'credited_sum' => $credited['sum'],
            'remaining_liability' => $remainingLiability,
            'first_accrual_date' => $this->policy->firstAccrualDate($purchase)?->toDateString(),
        ];
    }

    private function incomeTerm(PackagePurchase $purchase): ?PackageIncomeTerm
    {
        if (! Schema::hasTable('package_income_terms')) {
            return null;
        }

        return PackageIncomeTerm::query()
            ->where('package_purchase_id', $purchase->id)
            ->first();
    }

    /**
     * @return array{rows: int, sum: string}
     */
    private function creditedTotals(int $purchaseId): array
    {
        if (! Schema::hasTable('package_roi_accruals')) {
            return ['rows' => 0, 'sum' => '0.0000'];
        }

        $query = PackageRoiAccrual::query()->where('package_purchase_id', $purchaseId);
        if (Schema::hasColumn('package_roi_accruals', 'status')) {
            $query->where('status', 'accrued');
        }

        $rows = (int) (clone $query)->count();
        $sum = (string) ((clone $query)->sum('amount') ?? '0');

        return [
            'rows' => $rows,
            'sum' => bcadd($sum, '0', 4),
        ];
    }
}
