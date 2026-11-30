<?php

namespace App\Services;

use App\Models\PackagePurchase;
use App\Support\PackageExactReturn;
use Illuminate\Support\Facades\DB;

/**
 * Read-only preview for historical purchases with null ROI entitlement.
 * Never inserts terms, never credits wallets, never backfills.
 */
class PackageMissingRoiRemediationPreview
{
    /** @var list<int> */
    public const SILVER_IDS = [28, 33, 34, 35, 36, 38, 40, 41];

    /** @var list<int> */
    public const GOLD_IDS = [29, 30, 31, 32, 37, 43, 45, 47];

    /** @var list<int> */
    public const VIP_IDS = [39, 42, 44, 46];

    /** @var list<int> */
    public const DELTA_SHARE_IDS = [48, 49, 50, 51];

    public function __construct(
        private readonly PackagePurchaseRoiEntitlementAudit $audit,
        private readonly PackageIncomePolicy $policy,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $rows = [];
        foreach (array_merge(self::SILVER_IDS, self::GOLD_IDS, self::VIP_IDS) as $id) {
            $purchase = PackagePurchase::query()->find($id);
            if ($purchase === null) {
                $rows[] = [
                    'purchase_id' => $id,
                    'found' => false,
                    'proposal' => null,
                    'note' => 'Purchase not found in this database.',
                ];
                continue;
            }

            $current = $this->audit->rowForPurchase($purchase);
            $proposal = $this->proposalFor($purchase);
            $first = $this->policy->firstAccrualDate($purchase);
            $missedDays = null;
            $maxLiability = null;
            if ($proposal !== null && $first !== null) {
                $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
                $today = now($timezone)->toDateString();
                $last = $first->addDays($proposal['roi_days'] - 1)->toDateString();
                $cursor = $first;
                $missed = 0;
                while ($cursor->toDateString() <= $today && $cursor->toDateString() <= $last) {
                    $missed++;
                    $cursor = $cursor->addDay();
                }
                $missedDays = $missed;
                $maxLiability = bcmul($proposal['roi_daily'], (string) $proposal['roi_days'], 4);
                if (($proposal['total_return_cap'] ?? null) !== null) {
                    $maxLiability = bcadd((string) $proposal['total_return_cap'], '0', 4);
                }
            }

            $rows[] = [
                'purchase_id' => (int) $purchase->id,
                'found' => true,
                'reference' => (string) $purchase->reference,
                'member_id' => (string) $purchase->member_id,
                'package_code' => (string) $purchase->package_code,
                'package_name' => (string) $purchase->package_name,
                'price_usd' => (string) $purchase->price_usd,
                'reviewed_at' => optional($purchase->reviewed_at)?->toDateTimeString(),
                'current_entitled' => $current['entitled'],
                'current_null_reason' => $current['null_reason'],
                'credited_sum' => $current['credited_sum'],
                'first_accrual_date' => $first?->toDateString(),
                'proposal' => $proposal,
                'historical_missed_days_estimate' => $missedDays,
                'maximum_liability_if_full_term' => $maxLiability,
                'authorization_required' => true,
                'auto_backfill' => false,
            ];
        }

        $share = [];
        foreach (self::DELTA_SHARE_IDS as $id) {
            $purchase = PackagePurchase::query()->find($id);
            $share[] = [
                'purchase_id' => $id,
                'found' => $purchase !== null,
                'package_code' => $purchase?->package_code,
                'must_remain_tour_only' => true,
                'proposal' => null,
            ];
        }

        return [
            'mutates' => false,
            'generated_at' => now()->toIso8601String(),
            'database' => (string) DB::connection()->getDatabaseName(),
            'policy' => 'Preview only. Do not insert package_income_terms, backfill, or credit without separate written authorization.',
            'candidates' => $rows,
            'delta_share' => $share,
            'liability_totals' => [
                'silver_exact_cap_if_8' => bcmul('100.0000', '8', 4),
                'gold_exact_cap_if_8' => bcmul('200.0000', '8', 4),
                'vip_exact_cap_if_4' => bcmul('2000.0000', '4', 4),
            ],
        ];
    }

    /**
     * @return array{roi_daily: string, roi_days: int, total_return_cap: string, final_day_amount: string, rounding_policy: string, display_daily: string, display_monthly: string, basis: string}|null
     */
    private function proposalFor(PackagePurchase $purchase): ?array
    {
        $chart = PackageExactReturn::chartRowForCode((string) $purchase->package_code);
        if ($chart === null) {
            return null;
        }

        // Evidence: approved purchase price + package code match client chart commercial terms.
        $priceMatches = bccomp((string) $purchase->price_usd, $chart['price'], 4) === 0;
        if (! $priceMatches && $purchase->package_code !== 'DST-TOUR-003') {
            // Still propose chart terms but flag basis as package-code-only.
            $basis = 'package_code_chart_match_price_differs';
        } else {
            $basis = $priceMatches ? 'approved_price_and_package_code_match_client_chart' : 'package_code_chart_match_price_differs';
        }

        return [
            'roi_daily' => $chart['roi_daily'],
            'roi_days' => $chart['days'],
            'total_return_cap' => $chart['total_return_cap'],
            'final_day_amount' => $chart['final_day_amount'],
            'rounding_policy' => $chart['rounding_policy'],
            'display_daily' => $chart['display_daily'],
            'display_monthly' => $chart['display_monthly'],
            'basis' => $basis,
            'effective_date_rule' => 'Requires separate authorization. Default proposal uses original first accrual (approval + wait); historical missed days are listed for decision only and must not auto-credit.',
        ];
    }
}
