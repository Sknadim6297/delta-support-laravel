<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Support\PackageExactReturn;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Future-only Level Income correction for client-chart Gold/Premium plans.
 * Restores approved commission_pool/days without changing ROI exact-return terms.
 * Never rewrites historical snapshots, never credits wallets, never applies remediation writes.
 */
class ClientChartLevelIncomeCorrection
{
    public const CONFIRM = 'correct-client-chart-level-income-plans';

    public const AUDIT_ACTION = 'client_chart_level_income_plans_corrected_future_only';

    public const AUDIT_SUBJECT = 'client_chart_level_income_correction_v1';

    /** @var list<string> */
    public const CORRECTABLE_CODES = ['DST-ROI-002', 'DST-TOUR-003'];

    /** @var list<string> */
    public const LEVEL_INELIGIBLE_CODES = ['DST-TOUR-001', 'DST-TOUR-004', 'DST-TOUR-005'];

    /**
     * Production Gold/Premium plan versions already corrected before the audit row failed.
     * Recovery must not republish these.
     *
     * @var list<int>
     */
    public const PRODUCTION_CORRECTED_PLAN_IDS = [21, 22];

    public function __construct(
        private readonly PackagePlanAdministration $plans,
        private readonly FinancialBusinessDateLock $businessDateLock,
        private readonly PackageIncomePolicy $policy,
        private readonly ReferralLevelEligibility $eligibility,
        private readonly LevelIncomeRuleResolver $levelRules,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $rows = [];
        foreach (self::CORRECTABLE_CODES as $code) {
            $approved = PackageExactReturn::approvedLevelCommission($code);
            $package = Package::query()->where('code', $code)->first();
            $active = $package?->activePlanVersion;
            $rows[] = [
                'code' => $code,
                'approved_commission_pool' => $approved['commission_pool'] ?? null,
                'approved_commission_days' => $approved['commission_days'] ?? null,
                'catalog_exists' => $package !== null,
                'income_source' => $package !== null
                    ? (string) ($package->income_source ?: Package::INCOME_SOURCE_LEGACY)
                    : null,
                'active_plan_id' => $active?->id,
                'active_plan_version' => $active?->version_number,
                'active_roi_daily' => $active?->roi_daily !== null ? bcadd((string) $active->roi_daily, '0', 4) : null,
                'active_roi_days' => $active?->roi_days,
                'active_wait_days' => $active?->wait_days,
                'active_commission_pool' => $active?->commission_pool !== null
                    ? bcadd((string) $active->commission_pool, '0', 4)
                    : null,
                'active_commission_days' => $active?->commission_days,
                'needs_correction' => $active !== null && (
                    $active->commission_pool === null
                    || $active->commission_days === null
                    || ($approved !== null && (
                        bccomp(bcadd((string) ($active->commission_pool ?? '0'), '0', 4), $approved['commission_pool'], 4) !== 0
                        || (int) $active->commission_days !== (int) $approved['commission_days']
                    ))
                ),
            ];
        }

        return [
            'authorized' => (bool) config('deltasupport.client_chart_plan.level_income_correction_authorized', false),
            'confirm_token' => self::CONFIRM,
            'packages' => $rows,
            'level_ineligible_unchanged' => self::LEVEL_INELIGIBLE_CODES,
            'mutates' => false,
            'note' => 'Publishes NEW immutable Gold/Premium plan versions with approved Level Income pools. Preserves ROI exact-return + wait_days=9. Does not rewrite historical snapshots or credit wallets. Post-activation purchase remediation remains preview-only.',
            'remediation_preview' => $this->remediationAudit(),
        ];
    }

    /**
     * Publish corrected Gold/Premium plan versions for FUTURE purchases only.
     *
     * @return array{corrected: list<string>, applied: list<array<string, mixed>>}
     */
    public function applyFutureOnly(User $admin, string $confirmToken): array
    {
        if ($confirmToken !== self::CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No Level Income plan correction was applied.');
        }
        if (! (bool) config('deltasupport.client_chart_plan.level_income_correction_authorized', false)) {
            throw new RuntimeException(
                'Client chart Level Income correction is not authorized. Set deltasupport.client_chart_plan.level_income_correction_authorized=true only after written approval. No change was made.'
            );
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $corrected = [];
        $applied = [];
        $skipped = [];
        $planLocks = $this->businessDateLock->acquirePackagePlanGuard('correct client chart level income plans');

        try {
            DB::transaction(function () use ($admin, &$corrected, &$applied, &$skipped): void {
                foreach (self::CORRECTABLE_CODES as $code) {
                    $package = Package::query()->where('code', $code)->lockForUpdate()->first();
                    if ($package === null) {
                        throw new RuntimeException('Package '.$code.' is missing. No change was kept.');
                    }
                    if ((string) ($package->income_source ?: Package::INCOME_SOURCE_LEGACY) !== Package::INCOME_SOURCE_DATABASE) {
                        throw new RuntimeException(
                            $code.' income_source must be database before Level Income correction. No change was kept.'
                        );
                    }

                    $active = $package->activePlanVersion;
                    if ($active === null || ! $active->accrual_authority || ! $active->has_daily_roi) {
                        throw new RuntimeException(
                            $code.' requires an authorized active ROI plan before Level Income correction. No change was kept.'
                        );
                    }

                    $approved = PackageExactReturn::approvedLevelCommission($code);
                    if ($approved === null) {
                        throw new RuntimeException($code.' has no approved Level Income definition. No change was kept.');
                    }

                    // Idempotent retry: already-corrected active plans are left unchanged.
                    if (! $this->activeNeedsLevelIncomeCorrection($active, $approved)) {
                        $skipped[] = $code;
                        $applied[] = [
                            'key' => $code.'.level_income_plan',
                            'before_plan_id' => $active->id,
                            'after_plan_id' => $active->id,
                            'commission_pool' => $approved['commission_pool'],
                            'commission_days' => $approved['commission_days'],
                            'roi_daily' => bcadd((string) $active->roi_daily, '0', 4),
                            'roi_days' => (int) $active->roi_days,
                            'wait_days' => $active->wait_days !== null
                                ? (int) $active->wait_days
                                : (int) config('deltasupport.client_chart_plan.wait_days', 9),
                            'skipped' => true,
                        ];
                        continue;
                    }

                    $payload = $this->correctedPayloadFromActivePlan($active, $approved, $code);
                    $version = $this->plans->savePlanVersion($package->fresh(), $payload, $admin, true);

                    $version = PackagePlanVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
                    $locked = Package::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();
                    $version->accrual_authority = true;
                    $version->save();
                    $locked->income_source = Package::INCOME_SOURCE_DATABASE;
                    $locked->roi_eligible = true;
                    $locked->level_commission_eligible = true;
                    $locked->active_plan_version_id = $version->id;
                    $locked->save();

                    $corrected[] = $code;
                    $applied[] = [
                        'key' => $code.'.level_income_plan',
                        'before_plan_id' => $active->id,
                        'after_plan_id' => $version->id,
                        'commission_pool' => $approved['commission_pool'],
                        'commission_days' => $approved['commission_days'],
                        'roi_daily' => bcadd((string) $active->roi_daily, '0', 4),
                        'roi_days' => (int) $active->roi_days,
                        'wait_days' => $active->wait_days !== null
                            ? (int) $active->wait_days
                            : (int) config('deltasupport.client_chart_plan.wait_days', 9),
                        'skipped' => false,
                    ];
                }

                foreach (self::LEVEL_INELIGIBLE_CODES as $code) {
                    $package = Package::query()->where('code', $code)->lockForUpdate()->first();
                    if ($package === null) {
                        continue;
                    }
                    if ((bool) $package->level_commission_eligible) {
                        throw new RuntimeException($code.' must remain Level Income ineligible. No change was kept.');
                    }
                    $active = $package->activePlanVersion;
                    if ($active !== null && (
                        $active->commission_pool !== null
                        || $active->commission_days !== null
                        || (bool) $active->level_commission_eligible
                    )) {
                        throw new RuntimeException(
                            $code.' active plan must not gain Level Income eligibility during correction. No change was kept.'
                        );
                    }
                }

                // Audit stays inside the same transaction as plan publish.
                // Skip duplicate logs when a prior run already recorded the correction.
                if ($corrected !== [] || ($skipped !== [] && ! $this->correctionAuditExists())) {
                    $this->writeCorrectionAudit($admin, $corrected, $skipped, $applied);
                }
            });
        } catch (Throwable $e) {
            Log::error('Client chart Level Income correction failed: '.$e->getMessage());
            throw $e;
        } finally {
            $this->businessDateLock->releaseAll($planLocks);
        }

        if (WalletLedgerEntry::query()->count() !== $ledgerBefore) {
            throw new RuntimeException('Wallet ledger changed during Level Income correction. Investigate immediately.');
        }

        return [
            'corrected' => $corrected,
            'skipped' => $skipped,
            'applied' => $applied,
            'audit_recovered' => false,
        ];
    }

    /**
     * Write the missing admin audit when Gold/Premium active plans are already corrected.
     * Never republishes plan versions. Never credits wallets. Never remediates history.
     *
     * @param  list<int>|null  $expectedPlanIds  Production expects [21, 22]; null skips the id check.
     * @return array{recovered: bool, already_present: bool, applied: list<array<string, mixed>>}
     */
    public function recoverMissingAudit(User $admin, string $confirmToken, ?array $expectedPlanIds = self::PRODUCTION_CORRECTED_PLAN_IDS): array
    {
        if ($confirmToken !== self::CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No audit recovery was applied.');
        }
        if (! (bool) config('deltasupport.client_chart_plan.level_income_correction_authorized', false)) {
            throw new RuntimeException(
                'Client chart Level Income correction is not authorized. No audit recovery was applied.'
            );
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $planCountBefore = PackagePlanVersion::query()->count();
        $applied = [];
        $activeIds = [];

        foreach (self::CORRECTABLE_CODES as $code) {
            $package = Package::query()->where('code', $code)->first();
            if ($package === null) {
                throw new RuntimeException('Package '.$code.' is missing. No audit recovery was applied.');
            }
            $active = $package->activePlanVersion;
            if ($active === null) {
                throw new RuntimeException($code.' has no active plan. No audit recovery was applied.');
            }
            $approved = PackageExactReturn::approvedLevelCommission($code);
            if ($approved === null) {
                throw new RuntimeException($code.' has no approved Level Income definition. No audit recovery was applied.');
            }
            if ($this->activeNeedsLevelIncomeCorrection($active, $approved)) {
                throw new RuntimeException(
                    $code.' active plan '.$active->id.' is not already corrected. No audit recovery was applied; use the full correction path instead of recovery.'
                );
            }
            $activeIds[] = (int) $active->id;
            $applied[] = [
                'key' => $code.'.level_income_plan',
                'before_plan_id' => $active->id,
                'after_plan_id' => $active->id,
                'commission_pool' => $approved['commission_pool'],
                'commission_days' => $approved['commission_days'],
                'roi_daily' => bcadd((string) $active->roi_daily, '0', 4),
                'roi_days' => (int) $active->roi_days,
                'wait_days' => $active->wait_days !== null
                    ? (int) $active->wait_days
                    : (int) config('deltasupport.client_chart_plan.wait_days', 9),
                'skipped' => true,
                'audit_recovery' => true,
            ];
        }

        if ($expectedPlanIds !== null) {
            sort($activeIds);
            $expected = $expectedPlanIds;
            sort($expected);
            if ($activeIds !== $expected) {
                throw new RuntimeException(
                    'Active corrected plan ids '.implode(',', $activeIds)
                    .' do not match expected '.implode(',', $expected)
                    .'. No audit recovery was applied.'
                );
            }
        }

        if ($this->correctionAuditExists()) {
            return [
                'recovered' => false,
                'already_present' => true,
                'applied' => $applied,
                'active_plan_ids' => $activeIds,
            ];
        }

        DB::transaction(function () use ($admin, $applied, $activeIds): void {
            // Re-check under lock so concurrent recovery cannot insert twice.
            if ($this->correctionAuditExists()) {
                return;
            }
            foreach (self::CORRECTABLE_CODES as $code) {
                Package::query()->where('code', $code)->lockForUpdate()->firstOrFail();
            }
            $this->writeCorrectionAudit($admin, [], self::CORRECTABLE_CODES, $applied, [
                'audit_recovery' => true,
                'active_plan_ids' => $activeIds,
                'note' => 'Audit recovery only. Existing corrected active plans were not republished. Historical snapshots unchanged. Remediation not applied.',
            ]);
        });

        if (PackagePlanVersion::query()->count() !== $planCountBefore) {
            throw new RuntimeException('Plan versions changed during audit recovery. Investigate immediately.');
        }
        if (WalletLedgerEntry::query()->count() !== $ledgerBefore) {
            throw new RuntimeException('Wallet ledger changed during audit recovery. Investigate immediately.');
        }

        return [
            'recovered' => true,
            'already_present' => false,
            'applied' => $applied,
            'active_plan_ids' => $activeIds,
        ];
    }

    public function correctionAuditExists(): bool
    {
        return AdminActivityLog::query()->where('action', self::AUDIT_ACTION)->exists();
    }

    /**
     * @param  list<string>  $corrected
     * @param  list<string>  $skipped
     * @param  list<array<string, mixed>>  $applied
     * @param  array<string, mixed>  $extraFilters
     */
    private function writeCorrectionAudit(
        User $admin,
        array $corrected,
        array $skipped,
        array $applied,
        array $extraFilters = []
    ): void {
        AdminActivityLog::query()->create([
            'user_id' => $admin->id,
            'action' => self::AUDIT_ACTION,
            'subject' => self::AUDIT_SUBJECT,
            'format' => null,
            'scope' => 'admin',
            'filters' => array_merge([
                'corrected' => $corrected,
                'skipped' => $skipped,
                'applied' => $applied,
                'note' => 'Future purchases only. Historical snapshots unchanged. Remediation not applied.',
            ], $extraFilters),
            'row_count' => count($corrected) + count($skipped),
        ]);
    }

    /**
     * @param  array{commission_pool: string, commission_days: int}  $approved
     */
    private function activeNeedsLevelIncomeCorrection(PackagePlanVersion $active, array $approved): bool
    {
        if ($active->commission_pool === null || $active->commission_days === null) {
            return true;
        }

        return bccomp(bcadd((string) $active->commission_pool, '0', 4), $approved['commission_pool'], 4) !== 0
            || (int) $active->commission_days !== (int) $approved['commission_days']
            || ! (bool) $active->level_commission_eligible;
    }

    /**
     * Read-only audit of post-activation Gold/Premium purchases missing Level Income fields.
     * Does not mutate rows or credit wallets.
     *
     * @return array<string, mixed>
     */
    public function remediationAudit(): array
    {
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $purchases = PackagePurchase::query()
            ->whereIn('package_code', self::CORRECTABLE_CODES)
            ->where('status', PackagePurchase::APPROVED)
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($purchases as $purchase) {
            $package = Package::query()->find($purchase->package_id);
            $term = Schema::hasTable('package_income_terms')
                ? PackageIncomeTerm::query()->where('package_purchase_id', $purchase->id)->first()
                : null;
            $plan = $purchase->package_plan_version_id
                ? PackagePlanVersion::query()->find($purchase->package_plan_version_id)
                : null;

            $approved = PackageExactReturn::approvedLevelCommission((string) $purchase->package_code);
            if ($approved === null) {
                continue;
            }

            // Historical legacy path without plan/term: leave alone.
            if ($term === null && $plan === null) {
                continue;
            }

            $definition = $this->policy->definitionForPurchase($purchase);
            $eligible = $package !== null && $this->policy->levelSourceEligible($purchase, $package);
            $runtimePool = $definition['commission_pool'] ?? null;
            $runtimeDays = $definition['commission_days'] ?? null;
            $hasApprovedRuntime = $eligible
                && $runtimePool !== null
                && $runtimeDays !== null
                && bccomp((string) $runtimePool, $approved['commission_pool'], 4) === 0
                && (int) $runtimeDays === (int) $approved['commission_days'];

            if ($hasApprovedRuntime) {
                continue;
            }

            // Flag when runtime Level Income is missing/incomplete for a snapshotted or plan-linked purchase.
            $missingPool = $runtimePool === null;
            $missingDays = $runtimeDays === null;
            if (! $missingPool && ! $missingDays && $eligible) {
                continue;
            }

            $first = $this->policy->firstAccrualDate($purchase);
            $missedDates = [];
            if ($first !== null) {
                $lastCommission = $first->addDays($approved['commission_days'] - 1);
                $cursor = $first;
                while ($cursor->lessThanOrEqualTo($today) && $cursor->lessThanOrEqualTo($lastCommission)) {
                    $already = PackageLevelAccrual::query()
                        ->where('package_purchase_id', $purchase->id)
                        ->whereDate('business_date', $cursor->toDateString())
                        ->where('status', 'accrued')
                        ->exists();
                    if (! $already) {
                        $missedDates[] = $cursor->toDateString();
                    }
                    $cursor = $cursor->addDay();
                }
            }

            $beneficiaries = $this->previewBeneficiaries(
                $purchase,
                $approved['commission_pool'],
                $missedDates[0] ?? ($today->toDateString())
            );

            $expectedPerDay = '0.0000';
            foreach ($beneficiaries as $line) {
                $expectedPerDay = bcadd($expectedPerDay, (string) $line['amount'], 4);
            }
            $expectedTotal = bcmul($expectedPerDay, (string) count($missedDates), 4);

            $rows[] = [
                'purchase_id' => (int) $purchase->id,
                'reference' => (string) $purchase->reference,
                'member_id' => (string) $purchase->member_id,
                'package_code' => (string) $purchase->package_code,
                'reviewed_at' => optional($purchase->reviewed_at)?->toDateTimeString(),
                'package_plan_version_id' => $purchase->package_plan_version_id,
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
                'runtime_level_eligible' => $eligible,
                'proposed_commission_pool' => $approved['commission_pool'],
                'proposed_commission_days' => $approved['commission_days'],
                'first_accrual_date' => $first?->toDateString(),
                'missed_accrual_dates' => $missedDates,
                'missed_day_count' => count($missedDates),
                'eligible_beneficiaries_sample_day' => $beneficiaries,
                'expected_commission_per_missed_day' => $expectedPerDay,
                'expected_commission_total_if_remediated' => $expectedTotal,
                'remediation_applied' => false,
            ];
        }

        return [
            'mutates' => false,
            'as_of' => $today->toDateString(),
            'affected_count' => count($rows),
            'purchases' => $rows,
            'note' => 'READ-ONLY. Does not rewrite immutable snapshots or credit wallets. Apply remediation only after separate written authorization.',
        ];
    }

    /**
     * @param  array{commission_pool: string, commission_days: int}  $approved
     * @return array<string, mixed>
     */
    private function correctedPayloadFromActivePlan(PackagePlanVersion $active, array $approved, string $code): array
    {
        return [
            'has_daily_roi' => true,
            'roi_daily' => bcadd((string) $active->roi_daily, '0', 4),
            'roi_days' => (int) $active->roi_days,
            'total_return_cap' => $active->total_return_cap !== null
                ? bcadd((string) $active->total_return_cap, '0', 4)
                : null,
            'rounding_policy' => $active->rounding_policy ?: PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY,
            'final_day_amount' => $active->final_day_amount !== null
                ? bcadd((string) $active->final_day_amount, '0', 4)
                : null,
            'display_daily' => $active->display_daily !== null
                ? bcadd((string) $active->display_daily, '0', 4)
                : null,
            'display_monthly' => $active->display_monthly !== null
                ? bcadd((string) $active->display_monthly, '0', 4)
                : null,
            'wait_days' => $active->wait_days !== null
                ? (int) $active->wait_days
                : (int) config('deltasupport.client_chart_plan.wait_days', 9),
            'commission_pool' => $approved['commission_pool'],
            'commission_days' => $approved['commission_days'],
            'level_commission_eligible' => true,
            'label' => 'client_chart_level_income_correction_v1',
            'change_note' => 'Restore approved Level Income pool/days for FUTURE '.$code.' purchases. ROI exact-return unchanged.',
            'accrual_authority' => true,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function previewBeneficiaries(PackagePurchase $purchase, string $pool, string $businessDate): array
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
                    ?? \App\Services\CommissionPlan::RATE_BY_LEVEL[$level]
                    ?? null;
                $amount = $rate !== null ? $this->policy->levelAmount($pool, $level, $rate) : null;
                if ($amount !== null && bccomp($amount, '0', 4) === 1) {
                    $lines[] = [
                        'member_id' => $sponsor->member_id,
                        'level' => $level,
                        'rate' => $rate,
                        'amount' => $amount,
                    ];
                }
            }
            $cursor = $sponsor->sponsor_id;
        }

        return $lines;
    }
}
