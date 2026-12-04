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
use App\Support\WalletLedgerDirection;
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
 * Missed Level Income recovery uses historical as-of unlock/recipient eligibility and is separately gated.
 */
class PremiumPackageIdMismatchRemediation
{
    public const CORRECT_CONFIRM = 'correct-premium-package-id-mismatches';

    public const POSTING_CONFIRM = 'post-premium-missed-level-income';

    public const AUDIT_CORRECT = 'premium_package_id_mismatches_corrected';

    public const AUDIT_POSTING = 'premium_missed_level_income_posted';

    public const PACKAGE_CODE = 'DST-TOUR-003';

    public const WRONG_PACKAGE_CODE = 'DST-TOUR-004';

    public const LOCK = 'premium-package-id-mismatch-remediation';

    public const LOCK_POSTING = 'premium-missed-level-income-recovery';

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
        private readonly FinancialBusinessDateLock $businessDateLock,
        private readonly FinancialControls $controls,
        private readonly CommissionPlan $commissionPlan,
        private readonly LevelIncomeDirectQualification $qualification,
        private readonly LevelIncomeUnlockGrandfathering $grandfathering,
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
        $failClosed = [];

        foreach (self::TARGET_MEMBERS as $purchaseId => $memberId) {
            $purchase = PackagePurchase::query()->find($purchaseId);
            if ($purchase === null || (string) $purchase->member_id !== $memberId) {
                $rows[] = [
                    'purchase_id' => $purchaseId,
                    'fail_closed' => true,
                    'reason' => 'Purchase missing or member mismatch.',
                    'missed_days' => [],
                    'expected_commission_total_if_posted' => '0.0000',
                ];
                $failClosed[] = $purchaseId;
                continue;
            }

            $detail = $this->missedLevelIncomeForPurchase($purchase, $premium, $vip, $today);
            $rows[] = $detail;
            if (($detail['fail_closed'] ?? false) === true) {
                $failClosed[] = $purchaseId;
            } else {
                $total = bcadd($total, (string) ($detail['expected_commission_total_if_posted'] ?? '0'), 4);
                $candidate = $detail['first_affected_business_date'] ?? null;
                if (is_string($candidate) && $candidate !== '') {
                    $firstAffected = $firstAffected === null || $candidate < $firstAffected
                        ? $candidate
                        : $firstAffected;
                }
            }
        }

        $creditCount = 0;
        $blockedDates = [];
        foreach ($rows as $row) {
            if (($row['fail_closed'] ?? false) === true) {
                continue;
            }
            foreach ($row['missed_days'] ?? [] as $day) {
                $creditCount += count($day['beneficiaries'] ?? []);
            }
            foreach ($row['blocked_dates'] ?? [] as $blockedDate) {
                $blockedDates[] = (string) $blockedDate;
            }
        }
        $blockedDates = array_values(array_unique($blockedDates));
        sort($blockedDates);

        return [
            'mutates' => false,
            'credits_wallets' => false,
            'as_of' => $today->toDateString(),
            'first_affected_business_date' => $firstAffected,
            'expected_commission_total_if_posted' => $failClosed === [] ? $total : '0.0000',
            'expected_credit_lines_if_posted' => $failClosed === [] ? $creditCount : 0,
            'fail_closed_purchase_ids' => $failClosed,
            'blocked_dates' => $blockedDates,
            'pool' => '2.4000',
            'commission_days' => 400,
            'roi_terms_preserved' => ['roi_daily' => '2.5000', 'roi_days' => 1000],
            'eligibility_basis' => 'historical_as_of_schedule_time_legacy_then_authorized_grandfather',
            'eligibility_as_of' => 'package_income.schedule_time',
            'sponsor_chain_basis' => 'registration_time_sponsor_id_with_created_at_ordering',
            'eligibility_note' => 'Eligibility is reconstructed at financial:daily schedule_time (not end-of-day). Before authorized effective_from: legacy unlock as-of schedule instant. On/after: authorized bands + schedule-instant qualification + grandfather snapshot capped by schedule-instant legacy. Sponsor edges require registration-time sponsor_id with created_at ordering and child registration on/before the schedule instant. Insufficient evidence blocks that date only; blocked dates are never posted.',
            'vip_level_income_enabled' => false,
            'correction_authorized' => $this->correctionAuthorized(),
            'recovery_posting_authorized' => $this->recoveryPostingAuthorized(),
            'posting_authorized' => $this->recoveryPostingAuthorized(),
            'posting_confirm' => self::POSTING_CONFIRM,
            'purchases' => $rows,
            'note' => 'READ-ONLY recovery preview. Duplicate-safe against existing package_level_accruals idempotency keys. Does not credit wallets.',
        ];
    }

    /**
     * Separately gated missed Premium Level Income posting into the Unified (working) Wallet.
     * Uses the same historical as-of eligibility as preview. Idempotent on accrual keys.
     *
     * @return array{posted_lines: int, skipped_existing: int, purchase_ids: list<int>, total_credited: string, as_of: string}
     */
    public function postMissedLevelIncome(User $admin, string $confirmToken, ?string $asOf = null): array
    {
        if ($confirmToken !== self::POSTING_CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No missed Premium Level Income was posted.');
        }
        if (! $this->recoveryPostingAuthorized()) {
            throw new RuntimeException(
                'Premium missed Level Income posting is not authorized. No wallet was credited.'
            );
        }
        if ($this->controls->emergencyStopped()) {
            throw new RuntimeException('Financial emergency stop is active. No wallet was credited.');
        }
        if ($this->commissionPlan->integrityErrors() !== []) {
            throw new RuntimeException(
                'Level Income rate chart failed integrity checks. No wallet was credited.'
            );
        }

        $lock = Cache::lock(self::LOCK_POSTING, 600);
        if (! $lock->get()) {
            throw new RuntimeException('Premium missed Level Income recovery lock is held. No wallet was credited.');
        }

        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = $asOf !== null
            ? CarbonImmutable::parse($asOf, $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();

        $walletBefore = $this->spendableFingerprint();
        $ledgerBefore = WalletLedgerEntry::query()->count();
        $postedLines = 0;
        $skippedExisting = 0;
        $purchaseIds = [];
        $totalCredited = '0.0000';
        $sharedLocks = [];

        try {
            DB::transaction(function () use (
                $admin,
                $today,
                $walletBefore,
                $ledgerBefore,
                &$postedLines,
                &$skippedExisting,
                &$purchaseIds,
                &$totalCredited,
                &$sharedLocks
            ): void {
                $premium = $this->packageByCode(self::PACKAGE_CODE);
                $vip = $this->packageByCode(self::WRONG_PACKAGE_CODE);
                if ($premium === null || ! (bool) $premium->level_commission_eligible) {
                    throw new RuntimeException(
                        'Premium catalog is missing or Level Income ineligible. No wallet was credited.'
                    );
                }

                $details = [];
                $dates = [];
                foreach (self::TARGET_MEMBERS as $purchaseId => $memberId) {
                    $purchase = PackagePurchase::query()->whereKey($purchaseId)->lockForUpdate()->first();
                    if ($purchase === null || (string) $purchase->member_id !== $memberId) {
                        throw new RuntimeException(
                            'Purchase '.$purchaseId.' missing or member mismatch during Premium LI recovery. No change was kept.'
                        );
                    }
                    if ($purchase->status !== PackagePurchase::APPROVED
                        || (string) $purchase->package_code !== self::PACKAGE_CODE) {
                        throw new RuntimeException(
                            'Purchase '.$purchaseId.' is not an approved Premium source. No change was kept.'
                        );
                    }

                    $detail = $this->missedLevelIncomeForPurchase($purchase, $premium, $vip, $today);
                    if (($detail['fail_closed'] ?? false) === true) {
                        throw new RuntimeException(
                            'Historical eligibility cannot be established for purchase '.$purchaseId
                            .': '.((string) ($detail['reason'] ?? 'fail_closed')).' No change was kept.'
                        );
                    }
                    $details[$purchaseId] = ['purchase' => $purchase, 'detail' => $detail];
                    foreach ($detail['missed_dates'] ?? [] as $date) {
                        $dates[] = (string) $date;
                    }
                }

                $sharedLocks = $this->acquireSharedFinancialLocks($dates);
                $this->businessDateLock->refreshOwned($sharedLocks);

                foreach ($details as $purchaseId => $bundle) {
                    /** @var PackagePurchase $purchase */
                    $purchase = $bundle['purchase'];
                    $detail = $bundle['detail'];
                    if ((int) ($detail['missed_day_count'] ?? 0) === 0) {
                        continue;
                    }

                    $purchaseIds[] = $purchaseId;
                    $fromName = (string) (Member::query()->where('member_id', $purchase->member_id)->value('member_name')
                        ?? $purchase->member_id);

                    foreach ($detail['missed_days'] as $day) {
                        $this->businessDateLock->refreshOwned($sharedLocks);
                        foreach ($day['beneficiaries'] as $line) {
                            $key = $purchase->id.'|'.$line['member_id'].'|'.$day['business_date'];
                            if (PackageLevelAccrual::query()->where('idempotency_key', $key)->lockForUpdate()->exists()) {
                                $skippedExisting++;
                                continue;
                            }

                            $row = [
                                'reference' => 'PLVL-PREM-'.$purchase->id.'-'.$line['member_id'].'-'.str_replace('-', '', $day['business_date']),
                                'purchase_id' => (string) $purchase->id,
                                'member_id' => (string) $line['member_id'],
                                'from_member_id' => (string) $purchase->member_id,
                                'from_member_name' => $fromName,
                                'level' => (string) $line['level'],
                                'package_code' => self::PACKAGE_CODE,
                                'package_name' => (string) $purchase->package_name,
                                'business_date' => (string) $day['business_date'],
                                'pool' => (string) $detail['pool'],
                                'rate' => (string) $line['rate'],
                                'amount' => (string) $line['amount'],
                            ];

                            if (! $this->creditRecoveryLine($row)) {
                                $skippedExisting++;
                                continue;
                            }
                            $postedLines++;
                            $totalCredited = bcadd($totalCredited, (string) $line['amount'], 4);
                        }
                    }
                }

                $walletAfter = $this->spendableFingerprint();
                $expectedWallet = bcadd($walletBefore, $totalCredited, 4);
                if (bccomp($walletAfter, $expectedWallet, 4) !== 0) {
                    throw new RuntimeException(
                        'Wallet fingerprint drift after Premium LI recovery. No change was kept.'
                    );
                }
                if (WalletLedgerEntry::query()->count() !== $ledgerBefore + $postedLines) {
                    throw new RuntimeException(
                        'Ledger row count drift after Premium LI recovery. No change was kept.'
                    );
                }

                if ($postedLines > 0) {
                    AdminActivityLog::query()->create([
                        'user_id' => $admin->id,
                        'action' => self::AUDIT_POSTING,
                        'subject' => 'premium_missed_level_income_v1',
                        'format' => null,
                        'scope' => 'admin',
                        'filters' => [
                            'as_of' => $today->toDateString(),
                            'purchase_ids' => $purchaseIds,
                            'posted_lines' => $postedLines,
                            'skipped_existing' => $skippedExisting,
                            'total_credited' => $totalCredited,
                            'eligibility_basis' => 'historical_as_of_schedule_time_legacy_then_authorized_grandfather',
                            'eligibility_as_of' => 'package_income.schedule_time',
                            'sponsor_chain_basis' => 'registration_time_sponsor_id_with_created_at_ordering',
                            'wallet' => 'working',
                            'vip_level_income_enabled' => false,
                            'associate_commission' => 'untouched',
                            'shared_scheduler_locks' => true,
                        ],
                        'row_count' => $postedLines,
                    ]);
                }
            });
        } catch (Throwable $e) {
            Log::error('Premium missed Level Income posting failed: '.$e->getMessage());
            throw $e;
        } finally {
            if ($sharedLocks !== []) {
                $this->businessDateLock->releaseAll($sharedLocks);
            }
            optional($lock)->release();
        }

        return [
            'posted_lines' => $postedLines,
            'skipped_existing' => $skippedExisting,
            'purchase_ids' => $purchaseIds,
            'total_credited' => $totalCredited,
            'as_of' => $today->toDateString(),
            'fail_closed' => [],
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

        $base = [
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
            'pool' => $pool,
            'commission_days' => $days,
            'missed_day_count' => 0,
            'missed_dates' => [],
            'missed_days' => [],
            'expected_commission_total_if_posted' => '0.0000',
            'eligibility_basis' => 'historical_as_of_schedule_time_legacy_then_authorized_grandfather',
            'eligibility_as_of' => 'package_income.schedule_time',
            'sponsor_chain_basis' => 'registration_time_sponsor_id_with_created_at_ordering',
            'fail_closed' => false,
            'blocked_days' => [],
            'tour_posting_authorized' => $this->activation->tourPostingAuthorized(),
        ];

        if ($definition === null || ($definition['commission_pool'] ?? null) === null || $days <= 0) {
            return array_merge($base, [
                'fail_closed' => true,
                'reason' => 'Premium Level Income definition cannot be established.',
            ]);
        }
        if ($premium === null || ! $this->policy->levelSourceEligible($purchase, $premium)) {
            return array_merge($base, [
                'fail_closed' => true,
                'reason' => 'Premium Level Income source eligibility cannot be established.',
            ]);
        }
        if ($originalFirst === null || $allowedFirst === null) {
            return array_merge($base, [
                'fail_closed' => true,
                'reason' => 'Historical first accrual / allowed income date cannot be established.',
            ]);
        }
        if (Member::query()->where('member_id', $purchase->member_id)->doesntExist()) {
            return array_merge($base, [
                'fail_closed' => true,
                'reason' => 'Source member record is missing; sponsor chain cannot be reconstructed.',
            ]);
        }

        $lastPosted = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereIn('status', ['accrued', 'calculated'])
            ->max('business_date');

        $firstAffected = null;
        if ($blockedByWrongFk) {
            $firstAffected = $lastPosted
                ? CarbonImmutable::parse((string) $lastPosted, $this->policy->businessTimezone())->addDay()->toDateString()
                : $allowedFirst->toDateString();
        } elseif ($lastPosted === null) {
            $firstAffected = $allowedFirst->toDateString();
        }

        $missedDays = [];
        $blockedDays = [];
        $expectedTotal = '0.0000';
        $windowLast = $originalFirst->addDays($days - 1);
        $cursor = $allowedFirst->greaterThan($originalFirst) ? $allowedFirst : $originalFirst;
        while ($cursor->lessThanOrEqualTo($today) && $cursor->lessThanOrEqualTo($windowLast)) {
            $date = $cursor->toDateString();
            $walk = $this->beneficiariesForDate($purchase, $pool, $date);
            if (($walk['date_blocked'] ?? false) === true) {
                $blockedDays[] = [
                    'business_date' => $date,
                    'reason' => (string) ($walk['reason'] ?? 'Historical evidence insufficient for this date.'),
                    'rule_mode' => $walk['rule_mode'] ?? null,
                ];
                $cursor = $cursor->addDay();
                continue;
            }

            $lines = [];
            $dayTotal = '0.0000';
            foreach ($walk['lines'] as $line) {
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
                    'rule_mode' => $walk['rule_mode'] ?? LevelIncomeRuleResolver::MODE_LEGACY,
                    'beneficiaries' => $lines,
                ];
                $expectedTotal = bcadd($expectedTotal, $dayTotal, 4);
            }
            $cursor = $cursor->addDay();
        }

        return array_merge($base, [
            'last_posted_level_date' => $lastPosted,
            'first_affected_business_date' => $firstAffected,
            'missed_day_count' => count($missedDays),
            'missed_dates' => array_column($missedDays, 'business_date'),
            'missed_days' => $missedDays,
            'blocked_day_count' => count($blockedDays),
            'blocked_dates' => array_column($blockedDays, 'business_date'),
            'blocked_days' => $blockedDays,
            'expected_commission_total_if_posted' => $expectedTotal,
            'fail_closed' => false,
        ]);
    }

    /**
     * Historical beneficiaries for one business date.
     * Legacy before authorized effective_from; authorized bands + as-of metric + grandfather as-of thereafter.
     *
     * @return array{date_blocked: bool, reason?: string, rule_mode?: string, lines: list<array<string, mixed>>}
     */
    private function beneficiariesForDate(PackagePurchase $purchase, string $pool, string $businessDate): array
    {
        $source = Member::query()->where('member_id', $purchase->member_id)->first();
        if ($source === null) {
            return [
                'date_blocked' => true,
                'reason' => 'Source member missing on '.$businessDate.'.',
                'lines' => [],
            ];
        }

        $asOf = $this->eligibility->businessScheduleAsOf($businessDate);
        $sourceCreated = $source->created_at;
        // created_at alone is not sponsor proof; it only bounds when the registration-time edge could exist.
        if ($sourceCreated === null || $sourceCreated->greaterThan($asOf)) {
            return [
                'date_blocked' => true,
                'reason' => 'Source member registration timestamp missing or after schedule instant on '.$businessDate
                    .'; — registration-time sponsor edge cannot be established.',
                'lines' => [],
            ];
        }

        $context = $this->levelRules->postingContextFor($purchase, $businessDate);
        $mode = (string) ($context['mode'] ?? LevelIncomeRuleResolver::MODE_LEGACY);
        $authorized = $context['version'] ?? null;

        if ($mode === LevelIncomeRuleResolver::MODE_AUTHORIZED) {
            if ($authorized === null || $authorized->bands->isEmpty()) {
                return [
                    'date_blocked' => true,
                    'reason' => 'Authorized unlock version/bands missing for '.$businessDate.'.',
                    'rule_mode' => $mode,
                    'lines' => [],
                ];
            }
            if ($this->grandfathering->isEnabled($authorized) && ! $this->grandfathering->hasCapture($authorized)) {
                return [
                    'date_blocked' => true,
                    'reason' => 'Grandfather baseline not captured for authorized version on '.$businessDate.'.',
                    'rule_mode' => $mode,
                    'lines' => [],
                ];
            }
        }

        $lines = [];
        $cursor = $source->sponsor_id;
        $seen = [$source->member_id => true];
        $previous = $source;

        for ($level = 1; $level <= ReferralLevelEligibility::MAX_LEVELS; $level++) {
            if (! filled($cursor)) {
                break;
            }
            if (isset($seen[$cursor])) {
                return [
                    'date_blocked' => true,
                    'reason' => 'Circular sponsor chain detected at '.$cursor.' on '.$businessDate.'.',
                    'rule_mode' => $mode,
                    'lines' => [],
                ];
            }
            $seen[$cursor] = true;
            if ($cursor === $this->policy->adminRootId()) {
                break;
            }
            $sponsor = Member::query()->where('member_id', $cursor)->first();
            if ($sponsor === null) {
                return [
                    'date_blocked' => true,
                    'reason' => 'Broken sponsor chain at '.$cursor.' on '.$businessDate.'.',
                    'rule_mode' => $mode,
                    'lines' => [],
                ];
            }
            $childCreated = $previous->created_at;
            $sponsorCreated = $sponsor->created_at;
            // Reliable edge evidence: registration-time sponsor_id + both timestamps + sponsor registered
            // at/before the child. Co-existence by business date alone is intentionally insufficient.
            if ($childCreated === null || $sponsorCreated === null) {
                return [
                    'date_blocked' => true,
                    'reason' => 'Missing registration timestamp on edge '.$previous->member_id
                        .' → '.$cursor.' — historical sponsor relationship cannot be verified; date blocked.',
                    'rule_mode' => $mode,
                    'lines' => [],
                ];
            }
            if ($childCreated->greaterThan($asOf)) {
                return [
                    'date_blocked' => true,
                    'reason' => 'Child '.$previous->member_id.' registered after schedule instant on '.$businessDate
                        .' — edge to '.$cursor.' not historically applicable; date blocked.',
                    'rule_mode' => $mode,
                    'lines' => [],
                ];
            }
            if ($sponsorCreated->greaterThan($childCreated)) {
                return [
                    'date_blocked' => true,
                    'reason' => 'Anachronistic sponsor edge '.$previous->member_id.' → '.$cursor
                        .': sponsor registered after child — not reliable historical evidence; date blocked.',
                    'rule_mode' => $mode,
                    'lines' => [],
                ];
            }

            if ($mode === LevelIncomeRuleResolver::MODE_AUTHORIZED) {
                $authorized->loadMissing('bands');
                $breakdown = $this->qualification->breakdownForVersionAsOf(
                    $sponsor->member_id,
                    $authorized,
                    $businessDate,
                    $asOf
                );
                $metric = (int) ($breakdown['total_metric'] ?? 0);
                $activated = $this->qualification->isPersonallyActivatedForVersionAsOf(
                    $sponsor->member_id,
                    $authorized,
                    $businessDate,
                    $asOf
                );
                $proposed = $this->levelRules->unlockedLevelsForPurchase(
                    $purchase,
                    $businessDate,
                    $metric,
                    $activated
                );
                $unlocked = $this->grandfathering->applyAsOf(
                    $sponsor->member_id,
                    $authorized,
                    $proposed,
                    $businessDate,
                    $asOf
                );
                $rate = $this->levelRules->rateForLevelForPurchase($purchase, $businessDate, $level)
                    ?? CommissionPlan::RATE_BY_LEVEL[$level]
                    ?? null;
                $metricLabel = 'qualification_metric_as_of';
            } else {
                $metric = $this->eligibility->qualifyingDirectCountAsOf(
                    $sponsor->member_id,
                    $businessDate,
                    $asOf
                );
                $unlocked = $this->levelRules->legacyLevelsForCount($metric);
                $rate = CommissionPlan::RATE_BY_LEVEL[$level] ?? null;
                $metricLabel = 'qualifying_directs_as_of';
            }

            $recipientOk = Member::query()
                ->where('member_id', $sponsor->member_id)
                ->whereExists(function ($query) use ($asOf): void {
                    $this->eligibility->qualifyingPurchaseConstraintAsOf($query, $asOf);
                })
                ->exists();
            $payOk = $this->paymentControls->allowsLevel($sponsor->member_id, $businessDate);

            $exclude = [];
            if (! $recipientOk) {
                $exclude[] = 'recipient_ineligible_as_of';
            }
            if ($unlocked < $level) {
                $exclude[] = 'unlock_lt_level_as_of';
            }
            if (! $payOk) {
                $exclude[] = 'payment_blocked';
            }

            if ($exclude === []) {
                $amount = $rate !== null ? $this->policy->levelAmount($pool, $level, $rate) : null;
                if ($amount !== null && bccomp($amount, '0', 4) === 1) {
                    $lines[] = [
                        'member_id' => $sponsor->member_id,
                        'level' => $level,
                        'rate' => (string) $rate,
                        'amount' => $amount,
                        'unlocked_levels_as_of' => $unlocked,
                        $metricLabel => $metric,
                        'rule_mode' => $mode,
                        'exclude_reasons' => [],
                    ];
                }
            }

            $previous = $sponsor;
            $cursor = $sponsor->sponsor_id;
        }

        return [
            'date_blocked' => false,
            'rule_mode' => $mode,
            'lines' => $lines,
        ];
    }

    /**
     * Shared exclusive locks with financial:daily / Tour recovery for each recovered business date.
     *
     * @param  list<string>  $businessDates
     * @return list<\Illuminate\Contracts\Cache\Lock>
     */
    private function acquireSharedFinancialLocks(array $businessDates): array
    {
        $dates = array_values(array_unique(array_filter(array_map(
            static fn ($d): string => is_string($d) ? trim($d) : '',
            $businessDates
        ))));
        sort($dates);
        if ($dates === []) {
            return [];
        }

        $locks = [];
        try {
            $rule = $this->businessDateLock->makeRuleGuard();
            if (! $rule->get()) {
                throw new RuntimeException(
                    'Cannot post Premium missed Level Income while Level Income rules or another financial run holds '
                    .$this->businessDateLock->ruleGuardKey().'. No wallet was credited.'
                );
            }
            $locks[] = $rule;

            $plan = $this->businessDateLock->makePackagePlanGuard();
            if (! $plan->get()) {
                throw new RuntimeException(
                    'Cannot post Premium missed Level Income while package plan cutover holds '
                    .$this->businessDateLock->packagePlanGuardKey().'. No wallet was credited.'
                );
            }
            $locks[] = $plan;

            foreach ($dates as $date) {
                $dateLock = $this->businessDateLock->make($date);
                if (! $dateLock->get()) {
                    throw new RuntimeException(
                        'Package income for '.$date.' is already running (shared scheduler lock). No wallet was credited.'
                    );
                }
                $locks[] = $dateLock;
            }
        } catch (Throwable $e) {
            $this->businessDateLock->releaseAll($locks);
            throw $e;
        }

        return $locks;
    }

    /**
     * @param  array<string, string>  $row
     */
    private function creditRecoveryLine(array $row): bool
    {
        $member = Member::query()->where('member_id', $row['member_id'])->lockForUpdate()->first();
        if ($member === null || $member->member_id === $this->policy->adminRootId()) {
            return false;
        }
        if (! $this->paymentControls->allowsLevel($member->member_id, $row['business_date'])) {
            return false;
        }

        $key = $row['purchase_id'].'|'.$row['member_id'].'|'.$row['business_date'];
        if (PackageLevelAccrual::query()->where('idempotency_key', $key)->lockForUpdate()->exists()) {
            return false;
        }

        PackageLevelAccrual::query()->create([
            'reference' => $row['reference'],
            'idempotency_key' => $key,
            'accrual_type' => (
                str_starts_with((string) $row['reference'], 'PLVL-REM-')
                || str_starts_with((string) $row['reference'], 'PLVL-PREM-')
            ) ? 'recovery_adjustment' : 'base',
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
            'Premium missed Level Income recovery credit into Unified Wallet.',
            (int) $row['purchase_id'],
            $movement['opening'],
            $movement['closing']
        );

        return true;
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
