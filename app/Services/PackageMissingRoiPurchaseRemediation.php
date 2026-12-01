<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PackageRoiEntitlementCorrection;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Support\PackageExactReturn;
use App\Support\WalletLedgerDirection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Targeted remediation for the 20 production purchases with null ROI entitlement.
 * Entitlement overlays leave immutable term rows untouched. Missed ROI posting is separately gated.
 * Tour-only IDs 48–51 stay excluded.
 */
class PackageMissingRoiPurchaseRemediation
{
    public const ENTITLEMENT_CONFIRM = 'correct-missing-roi-purchase-entitlements';

    public const POSTING_CONFIRM = 'post-missing-roi-missed-accruals';

    public const AUDIT_ENTITLEMENT = 'missing_roi_purchase_entitlements_corrected';

    public const AUDIT_POSTING = 'missing_roi_missed_accruals_posted';

    public const LOCK_KEY = 'missing-roi-purchase-remediation';

    /** @var list<int> */
    public const AFFECTED_IDS = [28, 33, 34, 35, 36, 38, 40, 41, 29, 30, 31, 32, 37, 43, 45, 47, 39, 42, 44, 46];

    /** @var list<int> */
    public const EXCLUDED_TOUR_ONLY_IDS = [48, 49, 50, 51];

    /** @var list<string> */
    public const CORRECTABLE_CODES = ['DST-TOUR-001', 'DST-ROI-002', 'DST-TOUR-004'];

    public function __construct(
        private readonly PackageIncomePolicy $policy,
        private readonly MemberPaymentControlService $paymentControls,
        private readonly SpendableWallet $spendable,
    ) {
    }

    public function entitlementAuthorized(): bool
    {
        return (bool) config('deltasupport.client_chart_plan.roi_entitlement_correction_authorized', false);
    }

    public function postingAuthorized(): bool
    {
        return (bool) config('deltasupport.client_chart_plan.roi_missed_posting_authorized', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(?string $asOf = null): array
    {
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = $asOf !== null
            ? CarbonImmutable::parse($asOf, $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();

        $rows = [];
        $aggregate = '0.0000';
        $failClosed = [];
        foreach (self::AFFECTED_IDS as $id) {
            $purchase = PackagePurchase::query()->find($id);
            if ($purchase === null) {
                $rows[] = [
                    'purchase_id' => $id,
                    'found' => false,
                    'eligible' => false,
                    'fail_closed' => true,
                    'reason' => 'Purchase not found.',
                    'missed_days' => [],
                    'missed_dates' => [],
                    'expected_roi_total_if_posted' => '0.0000',
                    'beneficiaries' => [],
                ];
                $failClosed[] = $id;
                continue;
            }

            $detail = $this->detailForPurchase($purchase, $today, false);
            if (($detail['fail_closed'] ?? false) === true) {
                $failClosed[] = $id;
            }
            $rows[] = $detail;
            $aggregate = bcadd($aggregate, (string) $detail['expected_roi_total_if_posted'], 4);
        }

        $tourOnly = [];
        foreach (self::EXCLUDED_TOUR_ONLY_IDS as $id) {
            $purchase = PackagePurchase::query()->find($id);
            $tourOnly[] = [
                'purchase_id' => $id,
                'found' => $purchase !== null,
                'package_code' => $purchase?->package_code,
                'excluded' => true,
                'must_remain_tour_only' => true,
            ];
        }

        return [
            'mutates' => false,
            'as_of' => $today->toDateString(),
            'affected_count' => count(self::AFFECTED_IDS),
            'fail_closed_purchase_ids' => $failClosed,
            'expected_roi_total_if_posted' => $aggregate,
            'entitlement_correction_authorized' => $this->entitlementAuthorized(),
            'missed_roi_posting_authorized' => $this->postingAuthorized(),
            'entitlement_confirm' => self::ENTITLEMENT_CONFIRM,
            'posting_confirm' => self::POSTING_CONFIRM,
            'terms' => [
                'silver' => ['roi_daily' => '0.1111', 'roi_days' => 900, 'cap' => '100.0000'],
                'gold' => ['roi_daily' => '0.2500', 'roi_days' => 800, 'cap' => '200.0000'],
                'vip' => ['roi_daily' => '3.3333', 'roi_days' => 600, 'cap' => '2000.0000'],
            ],
            'purchases' => $rows,
            'excluded_tour_only' => $tourOnly,
            'note' => 'READ-ONLY. Does not rewrite immutable snapshots or credit wallets. Tour-only 48–51 excluded.',
        ];
    }

    /**
     * @return array{created: list<int>, skipped: list<int>}
     */
    public function applyEntitlementCorrections(User $admin, string $confirmToken): array
    {
        if ($confirmToken !== self::ENTITLEMENT_CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No ROI entitlement correction was applied.');
        }
        if (! $this->entitlementAuthorized()) {
            throw new RuntimeException('ROI entitlement correction is not authorized. No change was made.');
        }

        $lock = Cache::lock(self::LOCK_KEY, 600);
        if (! $lock->get()) {
            throw new RuntimeException('Missing ROI remediation lock is held. No change was made.');
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $walletBefore = $this->spendableFingerprint();
        $created = [];
        $skipped = [];

        try {
            DB::transaction(function () use ($admin, &$created, &$skipped): void {
                foreach (self::AFFECTED_IDS as $id) {
                    $purchase = PackagePurchase::query()->whereKey($id)->lockForUpdate()->first();
                    if ($purchase === null || $purchase->status !== PackagePurchase::APPROVED) {
                        throw new RuntimeException(
                            'Purchase '.$id.' is missing or not approved. No change was kept.'
                        );
                    }
                    if (! in_array((string) $purchase->package_code, self::CORRECTABLE_CODES, true)) {
                        throw new RuntimeException(
                            'Purchase '.$id.' package code is not in the audited ROI remediation set. No change was kept.'
                        );
                    }

                    $existing = PackageRoiEntitlementCorrection::query()
                        ->where('package_purchase_id', $purchase->id)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null) {
                        $skipped[] = (int) $purchase->id;
                        continue;
                    }

                    if (! $this->needsEntitlementCorrection($purchase)) {
                        continue;
                    }

                    $proposal = $this->proposalFor($purchase);
                    if ($proposal === null) {
                        throw new RuntimeException(
                            'Purchase '.$id.' has no approved ROI proposal. No change was kept.'
                        );
                    }

                    PackageRoiEntitlementCorrection::query()->create([
                        'package_purchase_id' => $purchase->id,
                        'member_id' => $purchase->member_id,
                        'package_code' => $purchase->package_code,
                        'roi_daily' => $proposal['roi_daily'],
                        'roi_days' => $proposal['roi_days'],
                        'total_return_cap' => $proposal['total_return_cap'],
                        'final_day_amount' => $proposal['final_day_amount'],
                        'rounding_policy' => $proposal['rounding_policy'],
                        'display_daily' => $proposal['display_daily'],
                        'display_monthly' => $proposal['display_monthly'],
                        'basis' => $proposal['basis'],
                        'idempotency_key' => 'roi-entitlement:'.$purchase->id,
                        'actor' => 'admin:'.$admin->id,
                        'reason' => 'Audited ROI entitlement overlay. Immutable term row unchanged. Tour-only excluded.',
                    ]);
                    $created[] = (int) $purchase->id;
                }

                if ($created === [] && $skipped === []) {
                    throw new RuntimeException('No verified missing ROI entitlements were found. No change was kept.');
                }
                if ($created === []) {
                    return;
                }

                AdminActivityLog::query()->create([
                    'user_id' => $admin->id,
                    'action' => self::AUDIT_ENTITLEMENT,
                    'subject' => 'missing_roi_purchase_remediation_v1',
                    'format' => null,
                    'scope' => 'admin',
                    'filters' => [
                        'created_purchase_ids' => $created,
                        'skipped_purchase_ids' => $skipped,
                        'excluded_tour_only' => self::EXCLUDED_TOUR_ONLY_IDS,
                        'note' => 'ROI overlays only. Term rows unchanged. Missed ROI not posted.',
                    ],
                    'row_count' => count($created),
                ]);
            });
        } catch (Throwable $e) {
            Log::error('Missing ROI entitlement correction failed: '.$e->getMessage());
            throw $e;
        } finally {
            $lock->release();
        }

        if (WalletLedgerEntry::query()->count() !== $ledgerBefore
            || $this->spendableFingerprint() !== $walletBefore) {
            throw new RuntimeException('Wallets or ledger changed during ROI entitlement correction. Investigate immediately.');
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * @return array{posted_lines: int, skipped_existing: int, purchase_ids: list<int>, total_credited: string, fail_closed: list<int>}
     */
    public function postMissedRoi(User $admin, string $confirmToken, ?string $asOf = null): array
    {
        if ($confirmToken !== self::POSTING_CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No missed ROI was posted.');
        }
        if (! $this->postingAuthorized()) {
            throw new RuntimeException('Missing ROI posting is not authorized. No wallet was credited.');
        }

        $lock = Cache::lock(self::LOCK_KEY, 600);
        if (! $lock->get()) {
            throw new RuntimeException('Missing ROI remediation lock is held. No wallet was credited.');
        }

        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = $asOf !== null
            ? CarbonImmutable::parse($asOf, $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();

        $walletBefore = $this->spendableFingerprint();
        $postedLines = 0;
        $skippedExisting = 0;
        $purchaseIds = [];
        $totalCredited = '0.0000';
        $failClosed = [];

        try {
            DB::transaction(function () use (
                $admin,
                $today,
                &$postedLines,
                &$skippedExisting,
                &$purchaseIds,
                &$totalCredited,
                &$failClosed
            ): void {
                $corrections = PackageRoiEntitlementCorrection::query()
                    ->whereIn('package_purchase_id', self::AFFECTED_IDS)
                    ->orderBy('package_purchase_id')
                    ->lockForUpdate()
                    ->get();

                foreach ($corrections as $correction) {
                    $purchase = PackagePurchase::query()
                        ->whereKey($correction->package_purchase_id)
                        ->lockForUpdate()
                        ->first();
                    if ($purchase === null || $purchase->status !== PackagePurchase::APPROVED) {
                        $failClosed[] = (int) $correction->package_purchase_id;
                        throw new RuntimeException(
                            'Purchase '.$correction->package_purchase_id.' missing during ROI posting. No change was kept.'
                        );
                    }

                    $detail = $this->detailForPurchase($purchase, $today, true);
                    if (($detail['fail_closed'] ?? false) === true) {
                        $failClosed[] = (int) $purchase->id;
                        throw new RuntimeException(
                            'Historical ROI eligibility cannot be established for purchase '.$purchase->id.'. No change was kept.'
                        );
                    }

                    $purchaseIds[] = (int) $purchase->id;
                    foreach ($detail['missed_days'] as $day) {
                        $key = $purchase->id.'|'.$day['business_date'];
                        if (PackageRoiAccrual::query()->where('idempotency_key', $key)->exists()) {
                            $skippedExisting++;
                            continue;
                        }
                        if (! $this->creditRoiLine($purchase, $day['business_date'], $day['amount'], $key)) {
                            $skippedExisting++;
                            continue;
                        }
                        $postedLines++;
                        $totalCredited = bcadd($totalCredited, (string) $day['amount'], 4);
                    }
                }

                AdminActivityLog::query()->create([
                    'user_id' => $admin->id,
                    'action' => self::AUDIT_POSTING,
                    'subject' => 'missing_roi_purchase_remediation_v1',
                    'format' => null,
                    'scope' => 'admin',
                    'filters' => [
                        'as_of' => $today->toDateString(),
                        'purchase_ids' => $purchaseIds,
                        'posted_lines' => $postedLines,
                        'skipped_existing' => $skippedExisting,
                        'total_credited' => $totalCredited,
                        'note' => 'Missed ROI posted to Unified Wallet. Term rows unchanged.',
                    ],
                    'row_count' => $postedLines,
                ]);
            });
        } catch (Throwable $e) {
            Log::error('Missing ROI posting failed: '.$e->getMessage());
            throw $e;
        } finally {
            $lock->release();
        }

        $walletAfter = $this->spendableFingerprint();
        $delta = bcsub($walletAfter, $walletBefore, 4);
        if (bccomp($delta, $totalCredited, 4) !== 0) {
            throw new RuntimeException(
                'Wallet reconciliation failed after missed ROI posting. Expected +'.$totalCredited.', observed +'.$delta.'.'
            );
        }

        return [
            'posted_lines' => $postedLines,
            'skipped_existing' => $skippedExisting,
            'purchase_ids' => $purchaseIds,
            'total_credited' => $totalCredited,
            'fail_closed' => $failClosed,
        ];
    }

    private function needsEntitlementCorrection(PackagePurchase $purchase): bool
    {
        if (PackageRoiEntitlementCorrection::query()->where('package_purchase_id', $purchase->id)->exists()) {
            return false;
        }

        // Probe native path only: empty stub term without ROI fields, or no term/plan/legacy.
        $term = Schema::hasTable('package_income_terms')
            ? PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first()
            : null;

        if ($term !== null) {
            if ($term->monthly_amount !== null
                && $term->duration_months !== null
                && (int) $term->duration_months > 0) {
                return false;
            }

            // Empty stub term is the audited null-lock case for these 20 IDs.
            return true;
        }

        // No term: entitled only if plan version or legacy already supplies ROI.
        $definition = app(PackageIncomeDefinitionResolver::class)->forPurchase($purchase);

        return $definition === null;
    }

    /**
     * @return array<string, mixed>
     */
    private function detailForPurchase(PackagePurchase $purchase, CarbonImmutable $today, bool $requireOverlay): array
    {
        $proposal = $this->proposalFor($purchase);
        $hasOverlay = Schema::hasTable('package_roi_entitlement_corrections')
            && PackageRoiEntitlementCorrection::query()->where('package_purchase_id', $purchase->id)->exists();
        $first = $this->policy->firstAccrualDate($purchase);
        $package = Package::query()->find($purchase->package_id);
        $term = Schema::hasTable('package_income_terms')
            ? PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first()
            : null;

        $base = [
            'purchase_id' => (int) $purchase->id,
            'found' => true,
            'reference' => (string) $purchase->reference,
            'member_id' => (string) $purchase->member_id,
            'package_code' => (string) $purchase->package_code,
            'reviewed_at' => optional($purchase->reviewed_at)?->toDateTimeString(),
            'proposal' => $proposal,
            'entitlement_overlay_present' => $hasOverlay,
            'first_accrual_date' => $first?->toDateString(),
            'wait_days_preserved' => true,
            'term_roi_daily' => $term?->monthly_amount !== null ? bcadd((string) $term->monthly_amount, '0', 4) : null,
            'term_roi_days' => $term?->duration_months,
            'beneficiaries' => [(string) $purchase->member_id],
            'missed_days' => [],
            'missed_dates' => [],
            'missed_day_count' => 0,
            'expected_roi_total_if_posted' => '0.0000',
            'eligible' => false,
            'fail_closed' => false,
        ];

        if ($requireOverlay && ! $hasOverlay) {
            return array_merge($base, ['fail_closed' => true, 'reason' => 'ROI entitlement overlay required before posting.']);
        }
        if ($proposal === null) {
            return array_merge($base, ['fail_closed' => true, 'reason' => 'No approved ROI proposal for package code.']);
        }
        if ($first === null) {
            return array_merge($base, ['fail_closed' => true, 'reason' => 'Historical first accrual date cannot be established.']);
        }
        if ($package === null) {
            return array_merge($base, ['fail_closed' => true, 'reason' => 'Package record cannot be established.']);
        }
        // Catalog roi_eligible may still be false for Silver/VIP on production; audited proposal is authority.

        $definition = [
            'roi_daily' => $proposal['roi_daily'],
            'roi_days' => $proposal['roi_days'],
            'total_return_cap' => $proposal['total_return_cap'],
            'final_day_amount' => $proposal['final_day_amount'],
            'rounding_policy' => $proposal['rounding_policy'],
        ];

        $missed = [];
        $total = '0.0000';
        $creditedSum = bcadd((string) PackageRoiAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->where('status', 'accrued')
            ->sum('amount'), '0', 4);
        $last = $first->addDays($proposal['roi_days'] - 1);
        $cursor = $first;
        while ($cursor->lessThanOrEqualTo($today) && $cursor->lessThanOrEqualTo($last)) {
            $date = $cursor->toDateString();
            $key = $purchase->id.'|'.$date;
            $exists = PackageRoiAccrual::query()->where('idempotency_key', $key)->exists()
                || PackageRoiAccrual::query()
                    ->where('package_purchase_id', $purchase->id)
                    ->whereDate('business_date', $date)
                    ->exists();
            if ($exists) {
                $cursor = $cursor->addDay();
                continue;
            }
            if (! $this->paymentControls->allowsRoi($purchase->member_id, $date)) {
                $cursor = $cursor->addDay();
                continue;
            }
            $amount = PackageExactReturn::amountForBusinessDate($definition, $cursor, $first, $creditedSum);
            if (bccomp($amount, '0', 4) === 1) {
                $missed[] = [
                    'business_date' => $date,
                    'amount' => $amount,
                    'beneficiary_member_id' => (string) $purchase->member_id,
                ];
                $total = bcadd($total, $amount, 4);
                $creditedSum = bcadd($creditedSum, $amount, 4);
            }
            $cursor = $cursor->addDay();
        }

        return array_merge($base, [
            'eligible' => true,
            'fail_closed' => false,
            'missed_days' => $missed,
            'missed_dates' => array_column($missed, 'business_date'),
            'missed_day_count' => count($missed),
            'expected_roi_total_if_posted' => $total,
        ]);
    }

    /**
     * @return array{roi_daily: string, roi_days: int, total_return_cap: string, final_day_amount: string, rounding_policy: string, display_daily: string, display_monthly: string, basis: string}|null
     */
    private function proposalFor(PackagePurchase $purchase): ?array
    {
        if (! in_array((string) $purchase->package_code, self::CORRECTABLE_CODES, true)) {
            return null;
        }

        $chart = PackageExactReturn::chartRowForCode((string) $purchase->package_code);
        if ($chart === null) {
            return null;
        }

        $priceMatches = bccomp((string) $purchase->price_usd, $chart['price'], 4) === 0;

        return [
            'roi_daily' => $chart['roi_daily'],
            'roi_days' => (int) $chart['days'],
            'total_return_cap' => $chart['total_return_cap'],
            'final_day_amount' => $chart['final_day_amount'],
            'rounding_policy' => $chart['rounding_policy'],
            'display_daily' => $chart['display_daily'],
            'display_monthly' => $chart['display_monthly'],
            'basis' => $priceMatches
                ? 'approved_price_and_package_code_match_client_chart'
                : 'package_code_chart_match_price_differs',
        ];
    }

    private function creditRoiLine(PackagePurchase $purchase, string $businessDate, string $amount, string $key): bool
    {
        $member = Member::query()->where('member_id', $purchase->member_id)->lockForUpdate()->first();
        if ($member === null) {
            return false;
        }
        if (! $this->paymentControls->allowsRoi($member->member_id, $businessDate)) {
            return false;
        }
        if (PackageRoiAccrual::query()->where('idempotency_key', $key)->lockForUpdate()->exists()) {
            return false;
        }

        $reference = 'PROI-REM-'.$purchase->id.'-'.str_replace('-', '', $businessDate);
        PackageRoiAccrual::query()->create([
            'reference' => $reference,
            'idempotency_key' => $key,
            'package_purchase_id' => $purchase->id,
            'member_id' => $member->member_id,
            'member_name' => $member->member_name,
            'package_code' => $purchase->package_code,
            'package_name' => $purchase->package_name,
            'business_date' => $businessDate,
            'amount' => $amount,
            'status' => 'calculated',
        ]);

        $accrual = PackageRoiAccrual::query()->where('idempotency_key', $key)->lockForUpdate()->firstOrFail();
        $movement = $this->spendable->credit($member, $amount);
        $member->save();
        $update = ['status' => 'accrued', 'updated_at' => now()];
        if (Schema::hasColumn('package_roi_accruals', 'credited_wallet')) {
            $update['credited_wallet'] = 'working';
        }
        PackageRoiAccrual::query()->whereKey($accrual->id)->update($update);

        app(WalletLedgerPoster::class)->append(
            WalletLedgerDirection::CREDIT,
            $member->member_id,
            'working',
            $amount,
            $reference,
            $reference,
            'Missing ROI remediation credit into Unified Wallet.',
            (int) $purchase->id,
            $movement['opening'],
            $movement['closing']
        );

        return true;
    }

    private function spendableFingerprint(): string
    {
        return bcadd(
            (string) DB::table('members')->sum('working_wallet_amount'),
            (string) DB::table('members')->sum('roi_wallet_amount'),
            4
        );
    }
}
