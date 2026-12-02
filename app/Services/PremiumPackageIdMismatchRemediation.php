<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePurchase;
use App\Models\PackagePurchasePackageIdCorrection;
use App\Models\PackageRoiAccrual;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Targeted remediation for historical Premium purchases whose package_id points at VIP.
 * Corrects package_id only. Preserves package_code, purchase type, ROI/LI terms, accruals, wallets.
 * Missed Level Income posting is preview-only until a separate written approval.
 */
class PremiumPackageIdMismatchRemediation
{
    public const CORRECT_CONFIRM = 'correct-premium-package-id-mismatches';

    public const AUDIT_CORRECT = 'premium_package_id_mismatches_corrected';

    public const PACKAGE_CODE = 'DST-TOUR-003';

    public const WRONG_PACKAGE_CODE = 'DST-TOUR-004';

    public const LOCK = 'premium-package-id-mismatch-remediation';

    /**
     * Production-confirmed allowlist. Member + code guards are required.
     *
     * @var array<int, string>
     */
    public const TARGET_MEMBERS = [
        8 => 'ST100017',
        12 => 'ST100005',
        25 => 'ST100044',
    ];

    public function __construct(
        private readonly PackageIncomePolicy $policy,
        private readonly PackageIncomeActivationGate $activation,
        private readonly ReferralLevelEligibility $eligibility,
        private readonly LevelIncomeRuleResolver $levelRules,
        private readonly MemberPaymentControlService $paymentControls,
        private readonly SpendableWallet $spendable,
    ) {
    }

    public function correctionAuthorized(): bool
    {
        return (bool) config('deltasupport.premium_package_id_mismatch.correction_authorized', false);
    }

    /**
     * Missed Premium Level Income posting gate. Defaults false; preview never credits.
     */
    public function recoveryPostingAuthorized(): bool
    {
        return (bool) config('deltasupport.premium_package_id_mismatch.recovery_posting_authorized', false);
    }

    /**
     * Read-only dependency audit + correction preview for the three confirmed purchases.
     *
     * @return array<string, mixed>
     */
    public function previewCorrection(): array
    {
        $vip = $this->packageByCode(self::WRONG_PACKAGE_CODE);
        $premium = $this->packageByCode(self::PACKAGE_CODE);
        $rows = [];
        foreach (self::TARGET_MEMBERS as $purchaseId => $memberId) {
            $purchase = PackagePurchase::query()->find($purchaseId);
            $rows[] = $this->auditPurchase($purchase, $memberId, $vip, $premium);
        }

        return [
            'mutates' => false,
            'correction_authorized' => $this->correctionAuthorized(),
            'recovery_posting_authorized' => $this->recoveryPostingAuthorized(),
            'confirm' => self::CORRECT_CONFIRM,
            'vip_package' => $vip === null ? null : [
                'id' => (int) $vip->id,
                'code' => (string) $vip->code,
                'level_commission_eligible' => (bool) $vip->level_commission_eligible,
                'roi_eligible' => (bool) $vip->roi_eligible,
            ],
            'premium_package' => $premium === null ? null : [
                'id' => (int) $premium->id,
                'code' => (string) $premium->code,
                'level_commission_eligible' => (bool) $premium->level_commission_eligible,
                'roi_eligible' => (bool) $premium->roi_eligible,
            ],
            'preserves' => [
                'package_code' => self::PACKAGE_CODE,
                'roi_daily' => '2.5000',
                'roi_days' => 1000,
                'commission_pool' => '2.4000',
                'commission_days' => 400,
                'purchase_type' => 'unchanged',
                'income_terms' => 'unchanged',
                'existing_roi_accruals' => 'unchanged',
                'existing_level_accruals' => 'unchanged',
                'wallet_balances' => 'unchanged',
                'vip_level_income' => 'not_enabled',
                'associate_commission' => 'untouched',
            ],
            'purchases' => $rows,
            'correctable_count' => count(array_filter($rows, fn (array $r): bool => (bool) ($r['correctable'] ?? false))),
            'note' => 'READ-ONLY. Does not rewrite package_id, terms, accruals, or wallets.',
        ];
    }

    /**
     * Apply package_id corrections only for the allowlisted mismatched Premium purchases.
     *
     * @return array{corrected: list<int>, skipped: list<int>, already: list<int>}
     */
    public function applyCorrections(User $admin, string $confirmToken): array
    {
        if ($confirmToken !== self::CORRECT_CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No package_id was changed.');
        }
        if (! $this->correctionAuthorized()) {
            throw new RuntimeException(
                'Premium package_id mismatch correction is not authorized. No package_id was changed.'
            );
        }

        $lock = Cache::lock(self::LOCK, 120);
        if (! $lock->get()) {
            throw new RuntimeException('Another Premium package_id correction is in progress. No change was made.');
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $walletBefore = $this->spendableFingerprint();
        $roiBefore = $this->roiFingerprint();
        $goldLiBefore = $this->goldLevelFingerprint();
        $corrected = [];
        $skipped = [];
        $already = [];

        try {
            DB::transaction(function () use (
                $admin,
                $ledgerBefore,
                $walletBefore,
                $roiBefore,
                $goldLiBefore,
                &$corrected,
                &$skipped,
                &$already
            ): void {
                $vip = $this->packageByCode(self::WRONG_PACKAGE_CODE);
                $premium = $this->packageByCode(self::PACKAGE_CODE);
                if ($vip === null || $premium === null) {
                    throw new RuntimeException('VIP or Premium catalog package is missing. No package_id was changed.');
                }
                if ((bool) $premium->level_commission_eligible !== true) {
                    throw new RuntimeException(
                        'Premium catalog level_commission_eligible must remain true. No package_id was changed.'
                    );
                }

                foreach (self::TARGET_MEMBERS as $purchaseId => $memberId) {
                    $purchase = PackagePurchase::query()->whereKey($purchaseId)->lockForUpdate()->first();
                    $audit = $this->auditPurchase($purchase, $memberId, $vip, $premium);
                    if (! ($audit['correctable'] ?? false)) {
                        if (($audit['already_corrected'] ?? false) || ($audit['already_points_to_premium'] ?? false)) {
                            $already[] = $purchaseId;
                        } else {
                            $skipped[] = $purchaseId;
                        }
                        continue;
                    }

                    $existing = PackagePurchasePackageIdCorrection::query()
                        ->where('package_purchase_id', $purchaseId)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null) {
                        $already[] = $purchaseId;
                        continue;
                    }

                    // Audited column repair only — do not rewrite code/type/terms via mass assignment.
                    DB::table('package_purchases')->where('id', $purchase->id)->update([
                        'package_id' => (int) $premium->id,
                        'updated_at' => now(),
                    ]);
                    $purchase->package_id = (int) $premium->id;

                    PackagePurchasePackageIdCorrection::query()->create([
                        'package_purchase_id' => $purchase->id,
                        'member_id' => $purchase->member_id,
                        'package_code' => (string) $purchase->package_code,
                        'from_package_id' => (int) $vip->id,
                        'from_package_code' => (string) $vip->code,
                        'to_package_id' => (int) $premium->id,
                        'to_package_code' => (string) $premium->code,
                        'purchase_type_preserved' => (string) $purchase->package_type,
                        'idempotency_key' => 'premium-pkgid:'.$purchase->id,
                        'actor' => 'admin:'.$admin->id,
                        'reason' => 'Correct package_id VIP→Premium for historical DST-TOUR-003 purchase; preserve ROI/LI terms.',
                        'dependency_snapshot' => $audit['dependencies'] ?? [],
                    ]);

                    $corrected[] = $purchaseId;
                }

                if (WalletLedgerEntry::query()->count() !== $ledgerBefore
                    || $this->spendableFingerprint() !== $walletBefore
                    || $this->roiFingerprint() !== $roiBefore
                    || $this->goldLevelFingerprint() !== $goldLiBefore) {
                    throw new RuntimeException(
                        'Post-correction fingerprint drift detected (wallets/ROI/Gold LI/ledger). No package_id was kept.'
                    );
                }

                // Idempotent re-runs that only see already-corrected rows must not spam audit logs.
                if ($corrected !== []) {
                    AdminActivityLog::query()->create([
                        'user_id' => $admin->id,
                        'action' => self::AUDIT_CORRECT,
                        'subject' => 'premium_package_id_mismatch_v1',
                        'format' => null,
                        'scope' => 'admin',
                        'filters' => [
                            'corrected' => $corrected,
                            'skipped' => $skipped,
                            'already' => $already,
                            'vip_level_income_enabled' => false,
                            'wallets_credited' => false,
                        ],
                        'row_count' => count($corrected),
                    ]);
                }
            });
        } catch (Throwable $e) {
            Log::error('Premium package_id correction failed: '.$e->getMessage());
            throw $e;
        } finally {
            optional($lock)->release();
        }

        return [
            'corrected' => $corrected,
            'skipped' => $skipped,
            'already' => $already,
        ];
    }

    /**
     * Duplicate-safe missed Premium Level Income recovery preview. Never credits wallets.
     *
     * @return array<string, mixed>
     */
    public function previewMissedLevelIncome(?string $asOf = null): array
    {
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = $asOf !== null
            ? CarbonImmutable::parse($asOf, $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();

        $premium = $this->packageByCode(self::PACKAGE_CODE);
        $vip = $this->packageByCode(self::WRONG_PACKAGE_CODE);
        $rows = [];
        $total = '0.0000';
        $firstAffected = null;

        foreach (self::TARGET_MEMBERS as $purchaseId => $memberId) {
            $purchase = PackagePurchase::query()->find($purchaseId);
            if ($purchase === null || (string) $purchase->member_id !== $memberId) {
                $rows[] = [
                    'purchase_id' => $purchaseId,
                    'error' => 'Purchase missing or member mismatch.',
                ];
                continue;
            }

            $detail = $this->missedLevelIncomeForPurchase($purchase, $premium, $vip, $today);
            $rows[] = $detail;
            $total = bcadd($total, (string) ($detail['expected_commission_total_if_posted'] ?? '0'), 4);
            $candidate = $detail['first_affected_business_date'] ?? null;
            if (is_string($candidate) && $candidate !== '') {
                $firstAffected = $firstAffected === null || $candidate < $firstAffected
                    ? $candidate
                    : $firstAffected;
            }
        }

        return [
            'mutates' => false,
            'credits_wallets' => false,
            'as_of' => $today->toDateString(),
            'first_affected_business_date' => $firstAffected,
            'expected_commission_total_if_posted' => $total,
            'pool' => '2.4000',
            'commission_days' => 400,
            'roi_terms_preserved' => ['roi_daily' => '2.5000', 'roi_days' => 1000],
            'vip_level_income_enabled' => false,
            'correction_authorized' => $this->correctionAuthorized(),
            'recovery_posting_authorized' => $this->recoveryPostingAuthorized(),
            // Hard false until a separate posting implementation is approved and gated.
            'posting_authorized' => false,
            'purchases' => $rows,
            'note' => 'READ-ONLY recovery preview. Duplicate-safe against existing package_level_accruals idempotency keys. Does not credit wallets.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditPurchase(
        ?PackagePurchase $purchase,
        string $expectedMember,
        ?Package $vip,
        ?Package $premium,
    ): array {
        if ($purchase === null) {
            return [
                'purchase_id' => null,
                'correctable' => false,
                'error' => 'Purchase not found.',
            ];
        }

        $joined = $purchase->package_id ? Package::query()->find($purchase->package_id) : null;
        $term = Schema::hasTable('package_income_terms')
            ? PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first()
            : null;
        $definition = $this->policy->definitionForPurchase($purchase);
        $roi = PackageRoiAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->selectRaw('count(*) as c, coalesce(sum(amount),0) as amt, min(business_date) as first_d, max(business_date) as last_d')
            ->first();
        $li = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->selectRaw('count(*) as c, coalesce(sum(amount),0) as amt, min(business_date) as first_d, max(business_date) as last_d')
            ->first();
        $ledger = Schema::hasTable('wallet_ledger_entries')
            ? (int) WalletLedgerEntry::query()->where('package_purchase_id', $purchase->id)->count()
            : 0;
        $correction = Schema::hasTable('package_purchase_package_id_corrections')
            ? PackagePurchasePackageIdCorrection::query()->where('package_purchase_id', $purchase->id)->first()
            : null;

        $alreadyPremium = $premium !== null && (int) $purchase->package_id === (int) $premium->id;
        $mismatch = $vip !== null
            && (string) $purchase->package_code === self::PACKAGE_CODE
            && (int) $purchase->package_id === (int) $vip->id
            && (string) $purchase->member_id === $expectedMember
            && $purchase->status === PackagePurchase::APPROVED;

        $eligJoined = $this->policy->levelSourceEligible($purchase, $joined);
        $eligPremium = $this->policy->levelSourceEligible($purchase, $premium);

        $dependencies = [
            'reference' => (string) $purchase->reference,
            'member_id' => (string) $purchase->member_id,
            'status' => (string) $purchase->status,
            'package_code' => (string) $purchase->package_code,
            'package_type' => (string) $purchase->package_type,
            'package_id' => (int) $purchase->package_id,
            'joined_code' => $joined?->code,
            'joined_level_commission_eligible' => (bool) ($joined?->level_commission_eligible),
            'price_usd' => bcadd((string) ($purchase->price_usd ?? '0'), '0', 4),
            'package_plan_version_id' => $purchase->package_plan_version_id,
            'term_present' => $term !== null,
            'definition' => $definition === null ? null : [
                'roi_daily' => $definition['roi_daily'] ?? null,
                'roi_days' => $definition['roi_days'] ?? null,
                'commission_pool' => $definition['commission_pool'] ?? null,
                'commission_days' => $definition['commission_days'] ?? null,
                'source' => $definition['source'] ?? null,
            ],
            'roi_accruals' => [
                'count' => (int) ($roi->c ?? 0),
                'amount' => bcadd((string) ($roi->amt ?? '0'), '0', 4),
                'first' => $roi->first_d ?? null,
                'last' => $roi->last_d ?? null,
            ],
            'level_accruals' => [
                'count' => (int) ($li->c ?? 0),
                'amount' => bcadd((string) ($li->amt ?? '0'), '0', 4),
                'first' => $li->first_d ?? null,
                'last' => $li->last_d ?? null,
            ],
            'ledger_rows' => $ledger,
            'level_source_eligible_joined' => $eligJoined,
            'level_source_eligible_premium_catalog' => $eligPremium,
            'prior_correction_id' => $correction?->id,
        ];

        $blockers = [];
        if ((string) $purchase->member_id !== $expectedMember) {
            $blockers[] = 'member_mismatch';
        }
        if ((string) $purchase->package_code !== self::PACKAGE_CODE) {
            $blockers[] = 'package_code_not_premium';
        }
        if ($purchase->status !== PackagePurchase::APPROVED) {
            $blockers[] = 'not_approved';
        }
        if ($vip === null || $premium === null) {
            $blockers[] = 'catalog_missing';
        }
        if ($correction !== null) {
            $blockers[] = 'already_audited';
        }
        if ($alreadyPremium) {
            $blockers[] = 'already_points_to_premium';
        }
        if (! $mismatch && ! $alreadyPremium) {
            $blockers[] = 'not_confirmed_vip_mismatch';
        }
        if ($definition !== null) {
            if (bccomp((string) ($definition['roi_daily'] ?? '0'), '2.5000', 4) !== 0
                || (int) ($definition['roi_days'] ?? 0) !== 1000) {
                $blockers[] = 'roi_terms_unexpected';
            }
            if (bccomp((string) ($definition['commission_pool'] ?? '0'), '2.4000', 4) !== 0
                || (int) ($definition['commission_days'] ?? 0) !== 400) {
                $blockers[] = 'commission_terms_unexpected';
            }
        } else {
            $blockers[] = 'definition_null';
        }

        return [
            'purchase_id' => (int) $purchase->id,
            'member_id' => (string) $purchase->member_id,
            'correctable' => $mismatch && $blockers === [],
            'already_corrected' => $correction !== null,
            'already_points_to_premium' => $alreadyPremium,
            'blockers' => $blockers,
            'proposed' => [
                'from_package_id' => $vip?->id,
                'to_package_id' => $premium?->id,
                'package_code_unchanged' => self::PACKAGE_CODE,
                'package_type_unchanged' => (string) $purchase->package_type,
            ],
            'dependencies' => $dependencies,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function missedLevelIncomeForPurchase(
        PackagePurchase $purchase,
        ?Package $premium,
        ?Package $vip,
        CarbonImmutable $today,
    ): array {
        $definition = $this->policy->definitionForPurchase($purchase);
        $pool = bcadd((string) ($definition['commission_pool'] ?? '2.4000'), '0', 4);
        $days = (int) ($definition['commission_days'] ?? 400);
        $originalFirst = $this->activation->originalFirstAccrualDate($purchase, $this->policy);
        $allowedFirst = $this->activation->firstAllowedIncomeDate($purchase, $this->policy);

        $joined = $purchase->package_id ? Package::query()->find($purchase->package_id) : null;
        $blockedByWrongFk = $joined !== null
            && $premium !== null
            && (int) $joined->id !== (int) $premium->id
            && ! $this->policy->levelSourceEligible($purchase, $joined)
            && $this->policy->levelSourceEligible($purchase, $premium);

        $lastPosted = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereIn('status', ['accrued', 'calculated'])
            ->max('business_date');

        $firstAffected = null;
        if ($blockedByWrongFk) {
            $firstAffected = $lastPosted
                ? CarbonImmutable::parse((string) $lastPosted, $this->policy->businessTimezone())->addDay()->toDateString()
                : ($allowedFirst?->toDateString());
        } elseif ($allowedFirst !== null && (int) ($lastPosted ? 1 : 0) === 0) {
            $firstAffected = $allowedFirst->toDateString();
        }

        // Recovery preview enumerates expected gaps even when live tour posting is locked.
        // Posting/credits remain unauthorized; this block never writes accruals or wallets.
        $missedDays = [];
        $expectedTotal = '0.0000';
        if ($originalFirst !== null && $allowedFirst !== null && $premium !== null
            && $this->policy->levelSourceEligible($purchase, $premium)) {
            $windowLast = $originalFirst->addDays($days - 1);
            $cursor = $allowedFirst->greaterThan($originalFirst) ? $allowedFirst : $originalFirst;
            while ($cursor->lessThanOrEqualTo($today) && $cursor->lessThanOrEqualTo($windowLast)) {
                $date = $cursor->toDateString();
                $beneficiaries = $this->beneficiariesForDate($purchase, $pool, $date);
                $lines = [];
                $dayTotal = '0.0000';
                foreach ($beneficiaries as $line) {
                    $key = $purchase->id.'|'.$line['member_id'].'|'.$date;
                    $already = PackageLevelAccrual::query()
                        ->where('idempotency_key', $key)
                        ->whereIn('status', ['accrued', 'calculated'])
                        ->exists();
                    if ($already) {
                        continue;
                    }
                    $lines[] = $line + ['idempotency_key' => $key, 'already_posted' => false];
                    $dayTotal = bcadd($dayTotal, (string) $line['amount'], 4);
                }
                if ($lines !== []) {
                    if ($firstAffected === null || $date < $firstAffected) {
                        $firstAffected = $date;
                    }
                    $missedDays[] = [
                        'business_date' => $date,
                        'day_total' => $dayTotal,
                        'beneficiaries' => $lines,
                    ];
                    $expectedTotal = bcadd($expectedTotal, $dayTotal, 4);
                }
                $cursor = $cursor->addDay();
            }
        }

        return [
            'purchase_id' => (int) $purchase->id,
            'member_id' => (string) $purchase->member_id,
            'package_code' => (string) $purchase->package_code,
            'package_id' => (int) $purchase->package_id,
            'joined_code' => $joined?->code,
            'blocked_by_wrong_package_id' => $blockedByWrongFk,
            'level_source_eligible_joined' => $this->policy->levelSourceEligible($purchase, $joined),
            'level_source_eligible_premium' => $this->policy->levelSourceEligible($purchase, $premium),
            'original_first_accrual_date' => $originalFirst?->toDateString(),
            'allowed_first_income_date' => $allowedFirst?->toDateString(),
            'last_posted_level_date' => $lastPosted,
            'first_affected_business_date' => $firstAffected,
            'pool' => $pool,
            'commission_days' => $days,
            'missed_day_count' => count($missedDays),
            'missed_dates' => array_column($missedDays, 'business_date'),
            'missed_days' => $missedDays,
            'expected_commission_total_if_posted' => $expectedTotal,
            'tour_posting_authorized' => $this->activation->tourPostingAuthorized(),
        ];
    }

    /**
     * @return list<array{member_id: string, level: int, rate: string, amount: string, exclude_reasons: list<string>}>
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

            $exclude = [];
            $unlocked = (int) ($this->eligibility->forMember($sponsor->member_id, $purchase, $businessDate)['unlocked_levels'] ?? 0);
            $recipientOk = Member::query()
                ->where('member_id', $sponsor->member_id)
                ->whereExists(function ($query): void {
                    $this->eligibility->qualifyingPurchaseConstraint($query);
                })
                ->exists();
            $payOk = $this->paymentControls->allowsLevel($sponsor->member_id, $businessDate);
            if (! $recipientOk) {
                $exclude[] = 'recipient_ineligible';
            }
            if ($unlocked < $level) {
                $exclude[] = 'unlock_lt_level';
            }
            if (! $payOk) {
                $exclude[] = 'payment_blocked';
            }

            if ($exclude === []) {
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
                        'exclude_reasons' => [],
                    ];
                }
            }

            $cursor = $sponsor->sponsor_id;
        }

        return $lines;
    }

    private function packageByCode(string $code): ?Package
    {
        return Package::query()->where('code', $code)->first();
    }

    private function spendableFingerprint(): string
    {
        $total = '0.0000';
        Member::query()->orderBy('id')->chunkById(200, function ($chunk) use (&$total): void {
            foreach ($chunk as $member) {
                $total = bcadd($total, $this->spendable->stored($member), 4);
            }
        });

        return $total;
    }

    private function roiFingerprint(): string
    {
        return PackageRoiAccrual::query()->count().':'
            .bcadd((string) (PackageRoiAccrual::query()->sum('amount') ?? '0'), '0', 4);
    }

    private function goldLevelFingerprint(): string
    {
        $query = PackageLevelAccrual::query()
            ->whereIn('package_purchase_id', function ($sub): void {
                $sub->select('id')->from('package_purchases')->where('package_code', 'DST-ROI-002');
            });

        return (clone $query)->count().':'
            .bcadd((string) ((clone $query)->sum('amount') ?? '0'), '0', 4);
    }
}
