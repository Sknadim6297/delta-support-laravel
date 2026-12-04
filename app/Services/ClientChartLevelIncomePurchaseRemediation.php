<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelAccrual;
use App\Models\PackageLevelIncomeEntitlementCorrection;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Support\PackageExactReturn;
use App\Support\WalletLedgerDirection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Safe remediation for post-activation Gold/Premium purchases missing Level Income entitlements.
 * Entitlement overlays leave immutable term rows untouched. Missed posting is separately gated.
 */
class ClientChartLevelIncomePurchaseRemediation
{
    public const ENTITLEMENT_CONFIRM = 'correct-level-income-purchase-entitlements';

    public const POSTING_CONFIRM = 'post-level-income-missed-commissions';

    public const AUDIT_ENTITLEMENT = 'level_income_purchase_entitlements_corrected';

    public const AUDIT_POSTING = 'level_income_missed_commissions_posted';

    /** @var list<string> */
    public const CORRECTABLE_CODES = ['DST-ROI-002', 'DST-TOUR-003'];

    /** @var list<string> */
    public const INELIGIBLE_CODES = ['DST-TOUR-001', 'DST-TOUR-004', 'DST-TOUR-005'];

    public function __construct(
        private readonly PackageIncomePolicy $policy,
        private readonly ReferralLevelEligibility $eligibility,
        private readonly LevelIncomeRuleResolver $levelRules,
        private readonly SpendableWallet $spendable,
    ) {
    }

    public function entitlementAuthorized(): bool
    {
        return (bool) config('deltasupport.client_chart_plan.level_income_entitlement_correction_authorized', false);
    }

    public function postingAuthorized(): bool
    {
        return (bool) config('deltasupport.client_chart_plan.level_income_missed_posting_authorized', false);
    }

    /**
     * Read-only preview: affected purchases, missed dates, beneficiaries, exact amounts.
     *
     * @return array<string, mixed>
     */
    public function preview(?string $asOf = null): array
    {
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = $asOf !== null
            ? CarbonImmutable::parse($asOf, $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();

        $purchases = PackagePurchase::query()
            ->whereIn('package_code', self::CORRECTABLE_CODES)
            ->where('status', PackagePurchase::APPROVED)
            ->orderBy('id')
            ->get();

        $rows = [];
        $totalLiability = '0.0000';
        foreach ($purchases as $purchase) {
            $detail = $this->detailForPurchase($purchase, $today, false);
            if ($detail === null) {
                continue;
            }
            $rows[] = $detail;
            $totalLiability = bcadd($totalLiability, (string) $detail['expected_commission_total_if_posted'], 4);
        }

        return [
            'mutates' => false,
            'as_of' => $today->toDateString(),
            'affected_count' => count($rows),
            'expected_commission_total_if_posted' => $totalLiability,
            'entitlement_correction_authorized' => $this->entitlementAuthorized(),
            'missed_income_posting_authorized' => $this->postingAuthorized(),
            'entitlement_confirm' => self::ENTITLEMENT_CONFIRM,
            'posting_confirm' => self::POSTING_CONFIRM,
            'gold_pool' => '0.2400',
            'premium_pool' => '2.4000',
            'commission_days' => 400,
            'ineligible_codes_unchanged' => self::INELIGIBLE_CODES,
            'purchases' => $rows,
            'note' => 'READ-ONLY. Does not rewrite immutable snapshots, credit wallets, or post accruals.',
        ];
    }

    /**
     * Apply audited entitlement overlays for verified missing Gold/Premium Level Income only.
     *
     * @return array{created: list<int>, skipped: list<int>}
     */
    public function applyEntitlementCorrections(User $admin, string $confirmToken): array
    {
        if ($confirmToken !== self::ENTITLEMENT_CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No entitlement correction was applied.');
        }
        if (! $this->entitlementAuthorized()) {
            throw new RuntimeException(
                'Level Income entitlement correction is not authorized. No change was made.'
            );
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $walletBefore = $this->spendableFingerprint();
        $created = [];
        $skipped = [];
        $asOf = CarbonImmutable::now((string) config('deltasupport.package_income.timezone', 'Asia/Kolkata'))->startOfDay();

        try {
            DB::transaction(function () use ($admin, $asOf, &$created, &$skipped): void {
                $purchases = PackagePurchase::query()
                    ->whereIn('package_code', self::CORRECTABLE_CODES)
                    ->where('status', PackagePurchase::APPROVED)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($purchases as $purchase) {
                    $approved = PackageExactReturn::approvedLevelCommission((string) $purchase->package_code);
                    if ($approved === null) {
                        continue;
                    }

                    $existing = PackageLevelIncomeEntitlementCorrection::query()
                        ->where('package_purchase_id', $purchase->id)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null) {
                        $skipped[] = (int) $purchase->id;
                        continue;
                    }

                    if (! $this->needsEntitlementCorrection($purchase, $approved)) {
                        continue;
                    }

                    $term = Schema::hasTable('package_income_terms')
                        ? PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first()
                        : null;
                    // Leave legacy purchases without plan/term alone.
                    if ($term === null && ! $purchase->package_plan_version_id) {
                        continue;
                    }

                    PackageLevelIncomeEntitlementCorrection::query()->create([
                        'package_purchase_id' => $purchase->id,
                        'member_id' => $purchase->member_id,
                        'package_code' => $purchase->package_code,
                        'commission_pool' => $approved['commission_pool'],
                        'commission_days' => $approved['commission_days'],
                        'original_term_commission_base' => $term?->commission_base,
                        'original_term_commission_days' => $term !== null
                            && Schema::hasColumn('package_income_terms', 'commission_days')
                            ? $term->commission_days
                            : null,
                        'original_plan_version_id' => $purchase->package_plan_version_id,
                        'idempotency_key' => 'li-entitlement:'.$purchase->id,
                        'actor' => 'admin:'.$admin->id,
                        'reason' => 'Audited overlay for missing chart Level Income entitlement. Immutable term row unchanged.',
                    ]);
                    $created[] = (int) $purchase->id;
                }

                if ($created === [] && $skipped === []) {
                    throw new RuntimeException('No verified missing Level Income entitlements were found. No change was kept.');
                }

                // Idempotent retry: when every candidate already has an overlay, do not insert another audit.
                if ($created === []) {
                    return;
                }

                AdminActivityLog::query()->create([
                    'user_id' => $admin->id,
                    'action' => self::AUDIT_ENTITLEMENT,
                    'subject' => 'level_income_purchase_remediation_v1',
                    'format' => null,
                    'scope' => 'admin',
                    'filters' => [
                        'created_purchase_ids' => $created,
                        'skipped_purchase_ids' => $skipped,
                        'as_of' => $asOf->toDateString(),
                        'note' => 'Entitlement overlays only. Term rows unchanged. Missed income not posted.',
                    ],
                    'row_count' => count($created),
                ]);
            });
        } catch (Throwable $e) {
            Log::error('Level Income entitlement correction failed: '.$e->getMessage());
            throw $e;
        }

        if (WalletLedgerEntry::query()->count() !== $ledgerBefore
            || $this->spendableFingerprint() !== $walletBefore) {
            throw new RuntimeException('Wallets or ledger changed during entitlement correction. Investigate immediately.');
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Post missed Level Income for purchases that already have an entitlement overlay.
     * Uses historical eligibility per business date and existing accrual idempotency keys.
     *
     * @return array{posted_lines: int, skipped_existing: int, purchase_ids: list<int>, total_credited: string}
     */
    public function postMissedIncome(User $admin, string $confirmToken, ?string $asOf = null): array
    {
        if ($confirmToken !== self::POSTING_CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No missed Level Income was posted.');
        }
        if (! $this->postingAuthorized()) {
            throw new RuntimeException(
                'Level Income missed-income posting is not authorized. No wallet was credited.'
            );
        }

        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = $asOf !== null
            ? CarbonImmutable::parse($asOf, $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();

        $postedLines = 0;
        $skippedExisting = 0;
        $purchaseIds = [];
        $totalCredited = '0.0000';
        $details = [];

        try {
            DB::transaction(function () use ($admin, $today, &$postedLines, &$skippedExisting, &$purchaseIds, &$totalCredited, &$details): void {
                $corrections = PackageLevelIncomeEntitlementCorrection::query()
                    ->orderBy('package_purchase_id')
                    ->lockForUpdate()
                    ->get();

                foreach ($corrections as $correction) {
                    $purchase = PackagePurchase::query()
                        ->whereKey($correction->package_purchase_id)
                        ->lockForUpdate()
                        ->first();
                    if ($purchase === null || $purchase->status !== PackagePurchase::APPROVED) {
                        continue;
                    }

                    $detail = $this->detailForPurchase($purchase, $today, true);
                    if ($detail === null || $detail['missed_day_count'] === 0) {
                        continue;
                    }

                    $purchaseIds[] = (int) $purchase->id;
                    foreach ($detail['missed_days'] as $day) {
                        foreach ($day['beneficiaries'] as $line) {
                            $key = $purchase->id.'|'.$line['member_id'].'|'.$day['business_date'];
                            if (PackageLevelAccrual::query()->where('idempotency_key', $key)->exists()) {
                                $skippedExisting++;
                                continue;
                            }

                            $row = [
                                'reference' => 'PLVL-REM-'.$purchase->id.'-'.$line['member_id'].'-'.str_replace('-', '', $day['business_date']),
                                'purchase_id' => (string) $purchase->id,
                                'member_id' => $line['member_id'],
                                'from_member_id' => (string) $purchase->member_id,
                                'from_member_name' => (string) (Member::query()->where('member_id', $purchase->member_id)->value('member_name') ?? $purchase->member_id),
                                'level' => (string) $line['level'],
                                'package_code' => (string) $purchase->package_code,
                                'package_name' => (string) $purchase->package_name,
                                'business_date' => $day['business_date'],
                                'pool' => (string) $detail['proposed_commission_pool'],
                                'rate' => (string) $line['rate'],
                                'amount' => (string) $line['amount'],
                            ];

                            $credited = $this->creditRemediationLine($row);
                            if ($credited) {
                                $postedLines++;
                                $totalCredited = bcadd($totalCredited, (string) $line['amount'], 4);
                            } else {
                                $skippedExisting++;
                            }
                        }
                    }
                    $details[] = [
                        'purchase_id' => (int) $purchase->id,
                        'missed_day_count' => $detail['missed_day_count'],
                        'expected_total' => $detail['expected_commission_total_if_posted'],
                    ];
                }

                AdminActivityLog::query()->create([
                    'user_id' => $admin->id,
                    'action' => self::AUDIT_POSTING,
                    'subject' => 'level_income_purchase_remediation_v1',
                    'format' => null,
                    'scope' => 'admin',
                    'filters' => [
                        'as_of' => $today->toDateString(),
                        'purchase_ids' => $purchaseIds,
                        'posted_lines' => $postedLines,
                        'skipped_existing' => $skippedExisting,
                        'total_credited' => $totalCredited,
                        'details' => $details,
                        'note' => 'Missed Level Income posted to Unified Wallet. Entitlement overlays unchanged. Historical term rows unchanged.',
                    ],
                    'row_count' => $postedLines,
                ]);
            });
        } catch (Throwable $e) {
            Log::error('Level Income missed posting failed: '.$e->getMessage());
            throw $e;
        }

        return [
            'posted_lines' => $postedLines,
            'skipped_existing' => $skippedExisting,
            'purchase_ids' => $purchaseIds,
            'total_credited' => $totalCredited,
        ];
    }

    /**
     * @param  array{commission_pool: string, commission_days: int}  $approved
     */
    private function needsEntitlementCorrection(PackagePurchase $purchase, array $approved): bool
    {
        if (PackageLevelIncomeEntitlementCorrection::query()->where('package_purchase_id', $purchase->id)->exists()) {
            return false;
        }

        // Ignore overlay when probing pre-correction need.
        $term = Schema::hasTable('package_income_terms')
            ? PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first()
            : null;
        $plan = $purchase->package_plan_version_id
            ? PackagePlanVersion::query()->find($purchase->package_plan_version_id)
            : null;

        $pool = null;
        if ($term !== null && $term->commission_base !== null && $term->commission_base !== '') {
            $pool = bcadd((string) $term->commission_base, '0', 4);
        } elseif ($plan?->commission_pool !== null) {
            $pool = bcadd((string) $plan->commission_pool, '0', 4);
        }

        $days = null;
        if ($term !== null
            && Schema::hasColumn('package_income_terms', 'commission_days')
            && $term->commission_days !== null
            && (int) $term->commission_days > 0) {
            $days = (int) $term->commission_days;
        } elseif ($plan?->commission_days !== null && (int) $plan->commission_days > 0) {
            $days = (int) $plan->commission_days;
        }

        if ($pool !== null
            && $days !== null
            && bccomp($pool, $approved['commission_pool'], 4) === 0
            && $days === (int) $approved['commission_days']) {
            return false;
        }

        return $pool === null || $days === null
            || bccomp((string) ($pool ?? '0'), $approved['commission_pool'], 4) !== 0
            || (int) ($days ?? 0) !== (int) $approved['commission_days'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function detailForPurchase(PackagePurchase $purchase, CarbonImmutable $today, bool $requireOverlay): ?array
    {
        if (! in_array((string) $purchase->package_code, self::CORRECTABLE_CODES, true)) {
            return null;
        }

        $approved = PackageExactReturn::approvedLevelCommission((string) $purchase->package_code);
        if ($approved === null) {
            return null;
        }

        $term = Schema::hasTable('package_income_terms')
            ? PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first()
            : null;
        $plan = $purchase->package_plan_version_id
            ? PackagePlanVersion::query()->find($purchase->package_plan_version_id)
            : null;
        if ($term === null && $plan === null) {
            return null;
        }

        $hasOverlay = Schema::hasTable('package_level_income_entitlement_corrections')
            && PackageLevelIncomeEntitlementCorrection::query()
                ->where('package_purchase_id', $purchase->id)
                ->exists();

        if ($requireOverlay && ! $hasOverlay) {
            return null;
        }

        if (! $requireOverlay && ! $hasOverlay && ! $this->needsEntitlementCorrection($purchase, $approved)) {
            return null;
        }

        $package = Package::query()->find($purchase->package_id);
        $pool = $approved['commission_pool'];
        $days = (int) $approved['commission_days'];
        $first = $this->policy->firstAccrualDate($purchase);
        $missedDays = [];
        $expectedTotal = '0.0000';

        if ($first !== null) {
            $last = $first->addDays($days - 1);
            $cursor = $first;
            while ($cursor->lessThanOrEqualTo($today) && $cursor->lessThanOrEqualTo($last)) {
                $date = $cursor->toDateString();
                $beneficiaries = $this->beneficiariesForDate($purchase, $pool, $date);
                $dayTotal = '0.0000';
                $lines = [];
                foreach ($beneficiaries as $line) {
                    $key = $purchase->id.'|'.$line['member_id'].'|'.$date;
                    $already = PackageLevelAccrual::query()
                        ->where('idempotency_key', $key)
                        ->whereIn('status', ['accrued', 'calculated'])
                        ->exists();
                    if ($already) {
                        continue;
                    }
                    $lines[] = $line;
                    $dayTotal = bcadd($dayTotal, (string) $line['amount'], 4);
                }
                if ($lines !== []) {
                    $missedDays[] = [
                        'business_date' => $date,
                        'beneficiaries' => $lines,
                        'day_total' => $dayTotal,
                    ];
                    $expectedTotal = bcadd($expectedTotal, $dayTotal, 4);
                }
                $cursor = $cursor->addDay();
            }
        }

        return [
            'purchase_id' => (int) $purchase->id,
            'reference' => (string) $purchase->reference,
            'member_id' => (string) $purchase->member_id,
            'package_code' => (string) $purchase->package_code,
            'reviewed_at' => optional($purchase->reviewed_at)?->toDateTimeString(),
            'package_plan_version_id' => $purchase->package_plan_version_id,
            'wait_days_preserved' => true,
            'roi_terms_preserved' => true,
            'term_commission_base' => $term?->commission_base !== null && $term->commission_base !== ''
                ? bcadd((string) $term->commission_base, '0', 4)
                : null,
            'term_commission_days' => $term !== null && Schema::hasColumn('package_income_terms', 'commission_days')
                ? $term->commission_days
                : null,
            'plan_commission_pool' => $plan?->commission_pool !== null
                ? bcadd((string) $plan->commission_pool, '0', 4)
                : null,
            'plan_commission_days' => $plan?->commission_days,
            'entitlement_overlay_present' => $hasOverlay,
            'proposed_commission_pool' => $pool,
            'proposed_commission_days' => $days,
            'first_accrual_date' => $first?->toDateString(),
            'missed_day_count' => count($missedDays),
            'missed_dates' => array_column($missedDays, 'business_date'),
            'missed_days' => $missedDays,
            'expected_commission_total_if_posted' => $expectedTotal,
            'package_level_flag' => (bool) $package?->level_commission_eligible,
            'remediation_applied' => $hasOverlay,
        ];
    }

    /**
     * @return list<array{member_id: string, level: int, rate: string, amount: string}>
     */
    private function beneficiariesForDate(PackagePurchase $purchase, string $pool, string $businessDate): array
    {
        $source = Member::query()->where('member_id', $purchase->member_id)->first();
        if ($source === null) {
            return [];
        }

        $lines = [];
        $cursor = $source->sponsor_id;
        $seen = [$source->member_id => true];

        for ($level = 1; $level <= ReferralLevelEligibility::MAX_LEVELS; $level++) {
            if (! filled($cursor) || isset($seen[$cursor])) {
                break;
            }
            $seen[$cursor] = true;
            if ($cursor === $this->policy->adminRootId()) {
                break;
            }
            $sponsor = Member::query()->where('member_id', $cursor)->first();
            if ($sponsor === null) {
                break;
            }
            $unlocked = $this->eligibility->forMember($sponsor->member_id, $purchase, $businessDate)['unlocked_levels'] ?? 0;
            if ($unlocked >= $level) {
                $rate = $this->levelRules->rateForLevelForPurchase($purchase, $businessDate, $level)
                    ?? CommissionPlan::RATE_BY_LEVEL[$level]
                    ?? null;
                $amount = $rate !== null ? $this->policy->levelAmount($pool, $level, $rate) : null;
                if ($amount !== null && bccomp($amount, '0', 4) === 1) {
                    $lines[] = [
                        'member_id' => $sponsor->member_id,
                        'level' => $level,
                        'rate' => (string) $rate,
                        'amount' => $amount,
                    ];
                }
            }
            $cursor = $sponsor->sponsor_id;
        }

        return $lines;
    }

    /**
     * @param  array<string, string>  $row
     */
    private function creditRemediationLine(array $row): bool
    {
        return DB::transaction(function () use ($row): bool {
            $member = Member::query()->where('member_id', $row['member_id'])->lockForUpdate()->first();
            if (! $member || $member->member_id === $this->policy->adminRootId()) {
                return false;
            }

            $key = $row['purchase_id'].'|'.$row['member_id'].'|'.$row['business_date'];
            $existing = PackageLevelAccrual::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                return false;
            }

            PackageLevelAccrual::query()->create([
                'reference' => $row['reference'],
                'idempotency_key' => $key,
                'accrual_type' => 'recovery_adjustment',
                'package_purchase_id' => (int) $row['purchase_id'],
                'member_id' => $member->member_id,
                'member_name' => $member->member_name,
                'from_member_id' => $row['from_member_id'],
                'from_member_name' => $row['from_member_name'],
                'level' => (int) $row['level'],
                'package_code' => $row['package_code'],
                'package_name' => $row['package_name'],
                'business_date' => $row['business_date'],
                'pool_amount' => $row['pool'],
                'rate_percentage' => $row['rate'],
                'amount' => $row['amount'],
                'status' => 'calculated',
            ]);

            $accrual = PackageLevelAccrual::query()->where('idempotency_key', $key)->lockForUpdate()->firstOrFail();
            $movement = $this->spendable->credit($member, $row['amount']);
            $member->save();
            $accrual->forceFill(['status' => 'accrued'])->save();

            app(WalletLedgerPoster::class)->append(
                WalletLedgerDirection::CREDIT,
                $member->member_id,
                'working',
                $row['amount'],
                $row['reference'],
                $row['reference'],
                'Level Income remediation credit into Unified Wallet.',
                (int) $row['purchase_id'],
                $movement['opening'],
                $movement['closing']
            );

            return true;
        });
    }

    private function spendableFingerprint(): string
    {
        $working = (string) DB::table('members')->sum('working_wallet_amount');
        $roi = (string) DB::table('members')->sum('roi_wallet_amount');

        return bcadd($working, $roi, 4);
    }
}
