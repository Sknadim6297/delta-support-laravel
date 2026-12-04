<?php

namespace App\Services;

use App\Models\LevelCommissionTransaction;
use App\Models\LevelIncomeRuleVersion;
use App\Models\LevelIncomeUnlockGrandfatherSnapshot;
use App\Models\Member;
use App\Models\MemberPaymentBlock;
use App\Models\Package;
use App\Models\PackageLevelAccrual;
use App\Models\PackageLevelIncomeEntitlementCorrection;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\PackagePurchasePackageIdCorrection;
use App\Support\SevenPackageLevelIncome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read-only historical Level Income audit. It never writes accruals, ledgers,
 * entitlements, wallet balances, controls, or scheduler state.
 */
class GlobalLevelIncomeRecoveryPreview
{
    private const EXPLICIT_PURCHASE_IDS = [42, 47, 48, 49, 50, 51, 73];

    private const CHUNK_SIZE = 200;

    private string $asOfDate = '';

    private array $members = [];

    private array $packagesById = [];

    private array $purchases = [];

    private array $purchasesByMember = [];

    private array $plans = [];

    private array $corrections = [];

    private array $packageIdentityCorrections = [];

    private array $identityByPurchase = [];

    private array $entitlementByPurchase = [];

    private array $accrualsByLine = [];

    private array $reconciledAccrualKeys = [];

    private array $ledgerByReference = [];

    private array $ledgerByLine = [];

    private array $reconciledLedgerKeys = [];

    private array $legacyByCandidateLine = [];

    private array $legacyTransactions = [];

    private array $legacyLedgerByReference = [];

    private array $paymentBlocks = [];

    private array $grandfatherSnapshots = [];

    private array $eligibilitySnapshots = [];

    private ?LevelIncomeRuleVersion $authorizedRule = null;

    private bool $paymentIntegrationAuthorized = false;

    private bool $paymentBlocksAvailable = false;

    private bool $legacyTableAvailable = false;

    public function __construct(
        private readonly LevelIncomeRuleResolver $rules,
        private readonly LevelIncomeDirectQualification $qualification,
        private readonly PackageIncomeActivationGate $activation,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(string $asOf): array
    {
        $asOfDate = $this->parseAsOf($asOf);
        $this->loadData($asOfDate);

        $lineTotals = [];
        $packageTotals = [];
        $businessDateTotals = [];
        $blocked = [];
        $warnings = [];
        $purchaseRows = [];
        $recoveryLines = [];
        $excludedCredits = $this->emptyExcludedCreditSummary();
        $creditReconciliation = $this->emptyCreditReconciliation();
        $futureLiability = ['originally_authorized' => '0.0000', 'retroactive_policy' => '0.0000'];
        $summary = [
            'members_audited' => count($this->members),
            'approved_purchases_audited' => count($this->purchases),
            'valid_original_entitlements' => 0,
            'missing_original_entitlements' => 0,
            'retroactive_entitlement_corrections' => 0,
            'purchases_with_existing_corrections' => count($this->corrections),
            'package_identity_correction_rows' => count($this->packageIdentityCorrections),
            'package_level_accrual_rows' => $this->accrualCount(),
            'orphaned_package_level_accrual_rows' => 0,
            'legacy_commission_rows_for_source_members' => count($this->legacyTransactions),
            'wallet_ledger_rows_for_audited_purchases' => $this->ledgerCount(),
            'orphaned_wallet_ledger_rows' => 0,
        ];

        foreach ($this->purchases as $purchase) {
            $identity = $this->resolveIdentity($purchase);
            $this->identityByPurchase[(int) $purchase->id] = $identity;
            $entitlement = $this->resolveOriginalEntitlement($purchase, $identity);
            $this->entitlementByPurchase[(int) $purchase->id] = $entitlement;
            $purchaseBlocked = [];

            if ($identity['blocked_reason'] !== null) {
                $purchaseBlocked[] = $identity['blocked_reason'];
            }
            if ($entitlement['blocked_reason'] !== null) {
                $purchaseBlocked[] = $entitlement['blocked_reason'];
            }
            if (($entitlement['warning'] ?? null) !== null) {
                $warnings[] = [
                    'source_purchase_id' => (int) $purchase->id,
                    'reason' => $entitlement['warning'],
                ];
            }
            if ($entitlement['kind'] === 'original'
                && ! isset($this->corrections[(int) $purchase->id])
                && ! (bool) ($this->packagesById[(int) $purchase->package_id]?->level_commission_eligible ?? false)) {
                $purchaseBlocked[] = 'Source package is not Level Income eligible under its preserved purchase policy.';
            }
            if ($this->activation->requiresActivation((string) $purchase->package_code)) {
                if ($this->activation->activationBusinessDate((string) $purchase->package_code) === null) {
                    $purchaseBlocked[] = 'Source package requires an activation business date; historical Level Income is fail-closed.';
                }
                if (! $this->activation->tourPostingAuthorized()) {
                    $purchaseBlocked[] = $this->activation->tourPostingAuthorizationMessage();
                }
            }

            if ($entitlement['kind'] === 'original'
                && ($entitlement['recovery_class'] ?? 'originally_authorized') !== 'retroactive_policy') {
                $summary['valid_original_entitlements']++;
            } elseif ($entitlement['kind'] === 'missing' || ($entitlement['origin_kind'] ?? null) === 'missing') {
                $summary['missing_original_entitlements']++;
            }
            if (($entitlement['recovery_class'] ?? null) === 'retroactive_policy') {
                $summary['retroactive_entitlement_corrections']++;
            }
            $poolIdentity = $identity['identity'];
            $packageCode = $purchase->package_code ?: '(blank)';
            $packageTotals[$poolIdentity] ??= $this->emptyPackageTotal($poolIdentity, $packageCode);

            $baseRow = [
                'source_purchase_id' => (int) $purchase->id,
                'source_member_id' => (string) $purchase->member_id,
                'package_code' => (string) $purchase->package_code,
                'package_identity' => $poolIdentity,
                'purchase_price' => bcadd((string) $purchase->price_usd, '0', 4),
                'approval_timestamp' => $purchase->reviewed_at?->timezone($this->timezone())->toIso8601String(),
                'original_entitlement' => $entitlement['origin_kind'] ?? $entitlement['kind'],
                'original_entitlement_resolution' => $entitlement['resolution_basis'] ?? null,
                'entitlement_warning' => $entitlement['warning'] ?? null,
                'original_pool' => ($entitlement['origin_kind'] ?? $entitlement['kind']) === 'missing'
                    ? null
                    : $entitlement['pool'],
                'original_days' => ($entitlement['origin_kind'] ?? $entitlement['kind']) === 'missing'
                    ? null
                    : $entitlement['days'],
                'original_first_accrual_date' => $entitlement['original_first_date'] ?? $entitlement['first_date'],
                'historical_wait_days' => $this->waitDays($purchase),
                'approval_based_first_accrual_date' => $this->proposedRetroactiveFirstDate($purchase),
                'first_accrual_date_validation' => $this->firstAccrualDateValidation($purchase),
                'effective_level_income_first_accrual_date' => $entitlement['first_date'],
                'entitlement_correction_class' => $entitlement['recovery_class'] ?? null,
                'proposed_retroactive_first_accrual_date' => $entitlement['kind'] === 'missing'
                    ? $this->proposedRetroactiveFirstDate($purchase)
                    : null,
                'proposed_chart_pool' => $identity['chart']['commission_pool'] ?? null,
                'proposed_chart_days' => $identity['chart']['commission_days'] ?? null,
                'original_vs_chart' => $this->entitlementChartComparison($entitlement, $identity['chart']),
                'effective_commission_pool' => $entitlement['pool'],
                'effective_commission_days' => $entitlement['days'],
                'identity_warning' => $identity['identity_warning'] ?? null,
                'identity_evidence' => $identity['identity_evidence'] ?? null,
                'blocked_reasons' => $purchaseBlocked,
            ];

            $purchaseRows[] = $baseRow;
            foreach ($purchaseBlocked as $reason) {
                $blocked[] = $baseRow + ['reason' => $reason];
            }

            if ($purchase->reviewed_at === null) {
                $blocked[] = $baseRow + ['reason' => 'Approved purchase is missing reviewed_at; historical waiting-period start is unknown.'];
                continue;
            }

            if ($purchaseBlocked !== []) {
                continue;
            }

            if ($entitlement['kind'] === 'original') {
                $entitlementClass = ($entitlement['recovery_class'] ?? 'originally_authorized') === 'retroactive_policy'
                    ? 'retroactive_policy'
                    : 'originally_authorized';
                $this->previewEntitlement(
                    $purchase,
                    $poolIdentity,
                    $entitlement['pool'],
                    $entitlement['days'],
                    $entitlement['first_date'],
                    $entitlementClass,
                    $asOfDate,
                    $lineTotals,
                    $packageTotals[$poolIdentity],
                    $businessDateTotals,
                    $blocked,
                    $creditReconciliation,
                    $excludedCredits,
                    $recoveryLines,
                    $futureLiability
                );
            } elseif ($identity['chart'] !== null) {
                $firstDate = $this->proposedRetroactiveFirstDate($purchase);
                $this->previewEntitlement(
                    $purchase,
                    $poolIdentity,
                    $identity['chart']['commission_pool'],
                    $identity['chart']['commission_days'],
                    $firstDate,
                    'retroactive_policy',
                    $asOfDate,
                    $lineTotals,
                    $packageTotals[$poolIdentity],
                    $businessDateTotals,
                    $blocked,
                    $creditReconciliation,
                    $excludedCredits,
                    $recoveryLines,
                    $futureLiability
                );
            }
        }
        $this->auditUnmatchedEvidence($blocked, $summary, $creditReconciliation, $excludedCredits);
        $blockedReasonSummary = $this->blockedReasonSummary($blocked);
        $summary['blocked_records'] = count($blocked);
        $summary['blocked_records_by_reason'] = $blockedReasonSummary;
        $eligibleLineMatchedAmount = '0.0000';
        foreach ($recoveryLines as $line) {
            if ($line['credit_reconciliation'] === 'matched') {
                $eligibleLineMatchedAmount = bcadd($eligibleLineMatchedAmount, $line['wallet_ledger_amount'], 4);
            }
        }
        $matchedAmount = $creditReconciliation['matched']['verified_matched_credit_amount'];
        $excludedCredits['eligible_line_matched_amount'] = $eligibleLineMatchedAmount;
        $excludedCredits['matched_credit_outside_eligible_lines_amount'] = bccomp($matchedAmount, $eligibleLineMatchedAmount, 4) >= 0
            ? bcsub($matchedAmount, $eligibleLineMatchedAmount, 4)
            : '0.0000';
        foreach ($excludedCredits['by_reason'] as &$reasonTotals) {
            $reasonTotals['source_purchase_ids'] = array_values(array_map('intval', array_keys($reasonTotals['source_purchase_ids'])));
        }
        unset($reasonTotals);
        foreach ($excludedCredits['by_source_purchase'] as &$purchaseTotals) {
            $purchaseTotals['categories'] = array_values(array_keys($purchaseTotals['categories']));
        }
        unset($purchaseTotals);
        ksort($excludedCredits['by_source_purchase']);
        $summary['entitlement_warnings'] = count($warnings);
        $summary['purchases_requiring_correction'] = count(array_filter(
            $purchaseRows,
            fn (array $row): bool => ($row['original_entitlement_resolution'] !== 'existing_entitlement_correction'
                    && $row['original_entitlement'] !== 'original')
                || $row['blocked_reasons'] !== []
        ));

        $memberTotals = [];
        foreach ($lineTotals as $key => $totals) {
            $memberTotals[$key] = $totals;
        }
        $totals = [
            'originally_authorized_unpaid' => '0.0000',
            'retroactive_policy_unpaid' => '0.0000',
            'already_credited' => '0.0000',
        ];
        foreach ($memberTotals as $memberTotal) {
            $totals['originally_authorized_unpaid'] = bcadd($totals['originally_authorized_unpaid'], $memberTotal['originally_authorized_unpaid'], 4);
            $totals['retroactive_policy_unpaid'] = bcadd($totals['retroactive_policy_unpaid'], $memberTotal['retroactive_policy_unpaid'], 4);
            $totals['already_credited'] = bcadd($totals['already_credited'], $memberTotal['already_credited'], 4);
        }
        $summary['affected_recipients'] = count($memberTotals);
        ksort($businessDateTotals);

        $explicitPurchases = [];
        foreach (self::EXPLICIT_PURCHASE_IDS as $purchaseId) {
            $explicitPurchases[$purchaseId] = collect($purchaseRows)
                ->firstWhere('source_purchase_id', $purchaseId)
                ?? [
                    'source_purchase_id' => $purchaseId,
                    'found' => false,
                    'status' => 'not_present_in_connected_database',
                ];
        }

        $fingerprintPayload = [
            'as_of' => $asOfDate,
            'source_counts' => $summary,
            'purchases' => $purchaseRows,
            'recovery_lines' => $recoveryLines,
            'blocked_records' => $blocked,
            'totals' => $totals,
            'existing_credits' => [
                'package_accrual_amount' => $this->sumAccruedAmounts(),
                'working_wallet_ledger_amount' => $this->sumLedgerCredits(),
                'legacy_commission_amount' => $this->sumLegacyAmounts(),
                'legacy_working_wallet_ledger_amount' => $this->sumLegacyLedgerCredits(),
            ],
        ];
        $previewFingerprint = hash('sha256', json_encode($fingerprintPayload, JSON_THROW_ON_ERROR));

        return [
            'mutates' => false,
            'as_of' => $asOfDate,
            'preview_fingerprint' => $previewFingerprint,
            'timezone' => (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata'),
            'source_counts' => $summary,
            'entitlement_corrections_available' => Schema::hasTable('package_level_income_entitlement_corrections'),
            'payment_control_integration_authorized' => $this->paymentIntegrationAuthorized,
            'commission_rates' => CommissionPlan::RATE_BY_LEVEL,
            'purchases' => $purchaseRows,
            'explicit_purchases' => $explicitPurchases,
            'recovery_lines' => $recoveryLines,
            'member_totals' => $memberTotals,
            'business_date_totals' => array_values($businessDateTotals),
            'package_totals' => array_values($packageTotals),
            'blocked_records' => $blocked,
            'blocked_reason_summary' => $blockedReasonSummary,
            'excluded_credit_reconciliation' => $excludedCredits,
            'warnings' => $warnings,
            'totals' => $totals,
            'existing_credit_reconciliation' => $creditReconciliation + [
                'note' => 'Matched requires one exact normal accrual/credit pair, or one normal pair plus one exact PLVL-REM/PLVL-PREM difference-adjustment pair, for the same purchase, recipient, level, and business date. Duplicate base rows, duplicate adjustments, or unmatched references remain blocked.',
            ],
            'existing_credits' => [
                'package_level_accrual_amount' => $this->sumAccruedAmounts(),
                'legacy_commission_transaction_amount' => $this->sumLegacyAmounts(),
                'legacy_working_wallet_ledger_credit_amount' => $this->sumLegacyLedgerCredits(),
                'working_wallet_ledger_credit_amount' => $this->sumLedgerCredits(),
                'package_accrual_minus_wallet_ledger_difference' => bcsub($this->sumAccruedAmounts(), $this->sumLedgerCredits(), 4),
                'legacy_transaction_minus_wallet_ledger_difference' => bcsub($this->sumLegacyAmounts(), $this->sumLegacyLedgerCredits(), 4),
                'legacy_transactions_without_matching_wallet_credit' => $this->unmatchedLegacyTransactions(),
            ],
            'remaining_future_liability' => [
                'maximum_potential_originally_authorized' => $futureLiability['originally_authorized'],
                'maximum_potential_retroactive_policy' => $futureLiability['retroactive_policy'],
                'note' => 'Maximum pool potential over remaining entitlement days; actual future recipient eligibility can change and is evaluated by the existing daily scheduler.',
            ],
            'notes' => [
                'Original snapshots and corrections are read without modification; existing valid terms take precedence over the proposed chart.',
                'The additional retroactive chart preview applies only where no original commission entitlement or correction exists.',
                'The three DST-TOUR-003 purchases at $1,000 are classified as historical Premium $1,000 and use the preserved $2.4000 pool when identity is verified.',
                'Premium identity may use a validated package_id correction audit plus its original dependency snapshot; immutable package_code, price, purchase type, corrected catalog target, and legacy commission definition must agree.',
                'Legacy commission transactions lack a package_purchase_id. Any source, beneficiary, level, and date match is treated as ambiguous and blocked rather than credited to a package.',
                'No recovery line is marked payable when its accrual/ledger reconciliation or historical eligibility is ambiguous.',
                'Matched wallet credits outside reconstructed eligible lines remain visible in excluded_credit_reconciliation and are grouped by source purchase and evidence reason; they are not treated as payable.',
                'Historical sponsor hierarchy uses the registration-time sponsor_id; the application does not expose a sponsor-change history, so outside-chain classification is based on available sponsor_id data.',
            ],
        ];
    }

    private function parseAsOf(string $asOf): string
    {
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $asOf, $timezone);
        if ($date === false || $date->format('Y-m-d') !== $asOf) {
            throw new InvalidArgumentException('--as-of must be a valid YYYY-MM-DD business date.');
        }
        if ($date->greaterThan(CarbonImmutable::now($timezone)->startOfDay())) {
            throw new InvalidArgumentException('--as-of cannot be in the future.');
        }

        return $date->toDateString();
    }

    private function loadData(string $asOfDate): void
    {
        $this->resetData();
        $this->asOfDate = $asOfDate;

        Package::query()->orderBy('id')->chunkById(self::CHUNK_SIZE, function ($rows): void {
            foreach ($rows as $package) {
                $this->packagesById[(int) $package->id] = $package;
            }
        });

        Member::query()
            ->select(['id', 'member_id', 'sponsor_id', 'member_name', 'email', 'created_at'])
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ($rows): void {
                foreach ($rows as $member) {
                    $this->members[(string) $member->member_id] = $member;
                }
            });

        PackagePurchase::query()
            ->where('status', PackagePurchase::APPROVED)
            ->orderBy('id')
            ->with(['package', 'incomeTerm', 'planVersion'])
            ->chunkById(self::CHUNK_SIZE, function ($rows): void {
                foreach ($rows as $purchase) {
                    $this->purchases[(int) $purchase->id] = $purchase;
                    $this->purchasesByMember[(string) $purchase->member_id][] = $purchase;
                }
            });

        $allPlanIds = [];
        foreach ($this->purchases as $purchase) {
            if ($purchase->package_plan_version_id) {
                $allPlanIds[] = (int) $purchase->package_plan_version_id;
            }
            if ($purchase->incomeTerm?->package_plan_version_id) {
                $allPlanIds[] = (int) $purchase->incomeTerm->package_plan_version_id;
            }
        }
        if ($allPlanIds !== []) {
            PackagePlanVersion::query()
                ->whereIn('id', array_values(array_unique($allPlanIds)))
                ->with('package')
                ->get()
                ->each(fn (PackagePlanVersion $plan) => $this->plans[(int) $plan->id] = $plan);
        }

        $purchaseIds = array_keys($this->purchases);
        if ($purchaseIds !== [] && Schema::hasTable('package_level_income_entitlement_corrections')) {
            PackageLevelIncomeEntitlementCorrection::query()
                ->whereIn('package_purchase_id', $purchaseIds)
                ->orderBy('id')
                ->get()
                ->each(fn (PackageLevelIncomeEntitlementCorrection $row) => $this->corrections[(int) $row->package_purchase_id] = $row);
        }
        if ($purchaseIds !== [] && Schema::hasTable('package_purchase_package_id_corrections')) {
            PackagePurchasePackageIdCorrection::query()
                ->whereIn('package_purchase_id', $purchaseIds)
                ->orderBy('id')
                ->get()
                ->each(fn (PackagePurchasePackageIdCorrection $row) => $this->packageIdentityCorrections[(int) $row->package_purchase_id] = $row);
        }

        if ($purchaseIds !== [] && Schema::hasTable('package_level_accruals')) {
            PackageLevelAccrual::query()
                ->whereIn('package_purchase_id', $purchaseIds)
                ->whereDate('business_date', '<=', $asOfDate)
                ->orderBy('id')
                ->chunkById(1000, function ($rows): void {
                    foreach ($rows as $row) {
                        $key = $this->lineKey(
                            (int) $row->package_purchase_id,
                            (string) $row->member_id,
                            (int) $row->level,
                            (string) $row->business_date->toDateString()
                        );
                        $this->accrualsByLine[$key][] = $row;
                    }
                });
        }

        if ($purchaseIds !== [] && Schema::hasTable('wallet_ledger_entries')) {
            foreach (array_chunk($purchaseIds, self::CHUNK_SIZE) as $ids) {
                DB::table('wallet_ledger_entries')
                    ->where(function ($query) use ($ids): void {
                        $query->where(function ($linked) use ($ids): void {
                            $linked->whereIn('package_purchase_id', $ids)
                                ->where('reference', 'like', 'PLVL-%');
                        });
                        foreach ($ids as $id) {
                            $query->orWhere('reference', 'like', 'PLVL-'.$id.'-%')
                                ->orWhere('reference', 'like', 'PLVL-REM-'.$id.'-%')
                                ->orWhere('reference', 'like', 'PLVL-PREM-'.$id.'-%');
                        }
                    })
                    ->orderBy('id')
                    ->chunkById(1000, function ($rows): void {
                        foreach ($rows as $row) {
                            $reference = (string) $row->reference;
                            $parsed = $this->packageLevelLineFromReference($reference);
                            if ($parsed !== null && $parsed['business_date'] > $this->asOfDate) {
                                continue;
                            }
                            if ($parsed === null
                                && (string) $row->created_at > $this->databaseAsOfCut($this->asOfDate)) {
                                continue;
                            }
                            $this->ledgerByReference[$reference][] = $row;
                            if ($parsed !== null) {
                                $this->ledgerByLine[$this->ledgerLineKey(
                                    $parsed['purchase_id'],
                                    $parsed['member_id'],
                                    $parsed['business_date']
                                )][] = $row;
                            }
                        }
                    });
            }
        }

        $this->legacyTableAvailable = Schema::hasTable('level_commission_transactions');
        $this->paymentIntegrationAuthorized = (bool) config('deltasupport.member_payment_controls.financial_integration_authorized', false);
        $this->paymentBlocksAvailable = Schema::hasTable('member_payment_blocks');
        if ($this->paymentIntegrationAuthorized && $this->paymentBlocksAvailable) {
            MemberPaymentBlock::query()->orderBy('id')->chunkById(1000, function ($rows): void {
                foreach ($rows as $row) {
                    $this->paymentBlocks[(string) $row->member_id][] = $row;
                }
            });
        }

        if ($this->legacyTableAvailable && $this->purchasesByMember !== []) {
            $sourceIds = array_keys($this->purchasesByMember);
            LevelCommissionTransaction::query()
                ->whereIn('from_member_id', $sourceIds)
                ->where(function ($query) use ($asOfDate): void {
                    $query->whereDate('business_date', '<=', $asOfDate)
                        ->orWhere(function ($withoutDate) use ($asOfDate): void {
                            $withoutDate->whereNull('business_date')
                                ->whereDate('created_at', '<=', $asOfDate);
                        });
                })
                ->orderBy('id')
                ->chunkById(1000, function ($rows): void {
                    foreach ($rows as $row) {
                        $this->legacyTransactions[(int) $row->id] = $row;
                    }
                });
            $this->indexLegacyRows();
        }

        $this->authorizedRule = $this->rules->authorizedVersion();
        if ($this->authorizedRule !== null
            && $this->authorizedRule->grandfather_existing_unlock
            && Schema::hasTable('level_income_unlock_grandfather_snapshots')) {
            LevelIncomeUnlockGrandfatherSnapshot::query()
                ->where('level_income_rule_version_id', $this->authorizedRule->id)
                ->orderBy('id')
                ->chunkById(1000, function ($rows): void {
                    foreach ($rows as $row) {
                        $this->grandfatherSnapshots[(string) $row->member_id] = (int) $row->legacy_unlocked_levels;
                    }
                });
        }
    }

    private function resetData(): void
    {
        $this->asOfDate = '';
        $this->members = $this->packagesById = [];
        $this->purchases = $this->purchasesByMember = $this->plans = [];
        $this->corrections = $this->packageIdentityCorrections = $this->identityByPurchase = $this->entitlementByPurchase = [];
        $this->accrualsByLine = $this->reconciledAccrualKeys = [];
        $this->ledgerByReference = $this->ledgerByLine = $this->reconciledLedgerKeys = $this->legacyByCandidateLine = [];
        $this->legacyTransactions = $this->legacyLedgerByReference = $this->paymentBlocks = [];
        $this->eligibilitySnapshots = [];
        $this->grandfatherSnapshots = [];
        $this->authorizedRule = null;
    }

    /**
     * @return array{identity: string, chart: ?array, blocked_reason: ?string, identity_warning: ?string, identity_evidence?: array<string, mixed>}
     */
    private function resolveIdentity(PackagePurchase $purchase): array
    {
        $code = (string) $purchase->package_code;
        $price = bcadd((string) $purchase->price_usd, '0', 4);
        $chart = SevenPackageLevelIncome::packages()[$code] ?? null;
        $catalogPackage = $purchase->package_id !== null
            ? ($this->packagesById[(int) $purchase->package_id] ?? null)
            : null;
        $identityWarning = null;
        $premiumCorrection = $this->verifiedPremiumIdentityCorrection($purchase);
        $legacyPremium = config('deltasupport.package_income.packages.'.$code);
        $legacyPremiumTermsValid = is_array($legacyPremium)
            && isset($legacyPremium['commission_pool'], $legacyPremium['commission_days'])
            && bccomp((string) $legacyPremium['commission_pool'], '2.4000', 4) === 0
            && (int) $legacyPremium['commission_days'] === 400;

        if ($code === 'DST-TOUR-003'
            && bccomp($price, '1000.0000', 4) === 0
            && $legacyPremiumTermsValid) {
            $purchaseName = strtoupper((string) $purchase->package_name);
            $purchaseType = strtoupper((string) $purchase->package_type);
            $purchaseEvidence = str_contains($purchaseName, 'PREMIUM')
                && (($catalogPackage !== null && (string) $catalogPackage->code === $code)
                    || str_contains($purchaseType, 'PREMIUM')
                    || str_contains($purchaseType, 'PREM'));
            if ($premiumCorrection !== null || $purchaseEvidence) {
                if ($catalogPackage === null || (string) $catalogPackage->code !== $code) {
                    $identityWarning = $premiumCorrection !== null
                        ? 'Current package_id differs from the verified Premium identity correction target; the correction audit and immutable purchase evidence establish Premium identity.'
                        : 'Catalog package_id does not match the purchase code; purchase type, name, price, and immutable legacy terms verify Premium identity.';
                }

                return [
                    'identity' => 'historical-premium-1000',
                    'chart' => [
                        'commission_pool' => bcadd((string) $legacyPremium['commission_pool'], '0', 4),
                        'commission_days' => (int) $legacyPremium['commission_days'],
                    ],
                    'blocked_reason' => null,
                    'identity_warning' => $identityWarning,
                    'identity_evidence' => $premiumCorrection !== null
                        ? [
                            'source' => 'package_identity_correction_audit',
                            'correction_id' => (int) $premiumCorrection->id,
                            'legacy_definition' => 'DST-TOUR-003',
                            'purchase_evidence' => 'member/code/price/type validated against correction snapshot',
                        ]
                        : [
                            'source' => 'verified_purchase_and_immutable_legacy_definition',
                            'legacy_definition' => 'DST-TOUR-003',
                            'purchase_evidence' => 'package_code/price/name/type',
                        ],
                ];
            }

            return [
                'identity' => 'ambiguous-DST-TOUR-003-1000',
                'chart' => null,
                'blocked_reason' => 'DST-TOUR-003 at $1,000 lacks a valid package identity correction or matching Premium purchase evidence; refusing to classify it as Premium or VIP.',
                'identity_warning' => null,
            ];
        }

        if ($catalogPackage === null) {
            return [
                'identity' => $code === '' ? 'unknown-package' : $code,
                'chart' => null,
                'blocked_reason' => 'Purchase package_id does not resolve to a catalog identity.',
                'identity_warning' => null,
            ];
        }

        if ($chart === null) {
            return [
                'identity' => $code === '' ? 'unknown-package' : $code,
                'chart' => null,
                'blocked_reason' => 'Package code is not in the approved seven-package Level Income chart.',
                'identity_warning' => null,
            ];
        }

        if ((string) $catalogPackage->code !== $code) {
            return [
                'identity' => $code.'-catalog-identity-mismatch',
                'chart' => null,
                'blocked_reason' => sprintf('Purchase package code %s does not match catalog package_id code %s.', $code, $catalogPackage->code),
                'identity_warning' => null,
            ];
        }

        if (bccomp($price, (string) $chart['price'], 4) !== 0) {
            return [
                'identity' => $code.'-price-mismatch',
                'chart' => null,
                'blocked_reason' => sprintf(
                    'Historical package price %s does not match the approved %s price %s.',
                    $price,
                    $code,
                    $chart['price']
                ),
                'identity_warning' => null,
            ];
        }

        return [
            'identity' => $code,
            'chart' => [
                'commission_pool' => bcadd((string) $chart['commission_pool'], '0', 4),
                'commission_days' => (int) $chart['commission_days'],
            ],
            'blocked_reason' => null,
            'identity_warning' => null,
        ];
    }

    private function verifiedPremiumIdentityCorrection(PackagePurchase $purchase): ?PackagePurchasePackageIdCorrection
    {
        $correction = $this->packageIdentityCorrections[(int) $purchase->id] ?? null;
        if ($correction === null
            || (string) $purchase->package_code !== 'DST-TOUR-003'
            || bccomp((string) $purchase->price_usd, '1000.0000', 4) !== 0
            || (string) $correction->member_id !== (string) $purchase->member_id
            || (string) $correction->package_code !== (string) $purchase->package_code
            || (string) $correction->to_package_code !== (string) $purchase->package_code
            || (int) $correction->to_package_id !== (int) $purchase->package_id
            || (string) $correction->purchase_type_preserved !== (string) $purchase->package_type) {
            return null;
        }

        $fromPackage = $this->packagesById[(int) $correction->from_package_id] ?? null;
        $toPackage = $this->packagesById[(int) $correction->to_package_id] ?? null;
        $snapshot = $correction->dependency_snapshot;
        if ($fromPackage === null
            || $toPackage === null
            || (string) $fromPackage->code !== (string) $correction->from_package_code
            || (string) $toPackage->code !== (string) $correction->to_package_code
            || ! is_array($snapshot)
            || (string) ($snapshot['member_id'] ?? '') !== (string) $purchase->member_id
            || (string) ($snapshot['package_code'] ?? '') !== (string) $purchase->package_code
            || (string) ($snapshot['package_type'] ?? '') !== (string) $purchase->package_type
            || bccomp((string) ($snapshot['price_usd'] ?? '0'), '1000.0000', 4) !== 0
            || (int) ($snapshot['package_id'] ?? 0) !== (int) $correction->from_package_id
            || (string) ($snapshot['joined_code'] ?? '') !== (string) $correction->from_package_code) {
            return null;
        }

        return $correction;
    }

    /**
     * @return array{kind: string, pool: ?string, days: ?int, first_date: ?string, blocked_reason: ?string, resolution_basis?: string, warning?: ?string}
     */
    private function resolveOriginalEntitlement(PackagePurchase $purchase, array $identity): array
    {
        $correction = $this->corrections[(int) $purchase->id] ?? null;
        if ($correction !== null) {
            if ((string) $correction->member_id !== (string) $purchase->member_id
                || (string) $correction->package_code !== (string) $purchase->package_code
                || bccomp((string) $correction->commission_pool, '0', 4) <= 0
                || (int) $correction->commission_days < 1) {
                return [
                    'kind' => 'blocked',
                    'pool' => null,
                    'days' => null,
                    'first_date' => null,
                    'blocked_reason' => 'Existing entitlement correction does not match the source purchase or has invalid terms.',
                ];
            }
            if ($identity['identity'] === 'historical-premium-1000'
                && (bccomp((string) $correction->commission_pool, '2.4000', 4) !== 0
                    || (int) $correction->commission_days !== 400)) {
                return [
                    'kind' => 'blocked',
                    'pool' => bcadd((string) $correction->commission_pool, '0', 4),
                    'days' => (int) $correction->commission_days,
                    'first_date' => null,
                    'blocked_reason' => 'Existing entitlement correction conflicts with the verified historical Premium $1,000 commission terms; review the correction before recovery.',
                ];
            }

            return [
                'kind' => 'original',
                'pool' => bcadd((string) $correction->commission_pool, '0', 4),
                'days' => (int) $correction->commission_days,
                'first_date' => $correction->effective_first_accrual_date?->toDateString()
                    ?? $this->firstAccrualDate($purchase),
                'original_first_date' => $this->firstAccrualDate($purchase),
                'recovery_class' => (string) ($correction->recovery_class ?: 'originally_authorized'),
                'origin_kind' => (string) ($correction->recovery_class ?: 'originally_authorized') === 'retroactive_policy'
                    ? 'missing'
                    : 'original',
                'resolution_basis' => 'existing_entitlement_correction',
                'blocked_reason' => null,
            ];
        }

        $term = $purchase->incomeTerm;
        $linkedPlanId = $term !== null
            ? $term->package_plan_version_id
            : $purchase->package_plan_version_id;
        $plan = $linkedPlanId ? ($this->plans[(int) $linkedPlanId] ?? null) : null;
        $pool = $term?->commission_base !== null && $term->commission_base !== ''
            ? bcadd((string) $term->commission_base, '0', 4)
            : ($plan?->commission_pool !== null ? bcadd((string) $plan->commission_pool, '0', 4) : null);
        $days = $term?->commission_days !== null && (int) $term->commission_days > 0
            ? (int) $term->commission_days
            : ($plan?->commission_days !== null && (int) $plan->commission_days > 0
                ? (int) $plan->commission_days
                : null);

        $entitlementWarning = null;
        if ($identity['identity'] === 'historical-premium-1000') {
            $snapshotPoolPresent = $term?->commission_base !== null && $term->commission_base !== '';
            $snapshotDaysPresent = $term?->commission_days !== null;
            if (($pool !== null && bccomp((string) $pool, '2.4000', 4) !== 0)
                || ($days !== null && (int) $days !== 400)) {
                $entitlementWarning = sprintf(
                    'Linked purchase terms resolve to %s per day for %s days; verified historical Premium $1,000 identity uses $2.4000 per day for 400 days. The preview uses the verified historical identity without changing stored terms.',
                    $pool ?? '(missing pool)',
                    $days ?? '(missing duration)'
                );
            }

            $pool = '2.4000';
            $days = 400;
        }

        if ($term === null && $plan === null && ($pool === null || $days === null)) {
            $legacy = config('deltasupport.package_income.packages.'.$purchase->package_code);
            if (is_array($legacy)
                && isset($legacy['commission_pool'], $legacy['commission_days'])
                && $legacy['commission_pool'] !== null
                && $legacy['commission_days'] !== null) {
                $pool = bcadd((string) $legacy['commission_pool'], '0', 4);
                $days = (int) $legacy['commission_days'];
            }
        }

        $snapshotHasCommissionTerms = $term !== null
            && ($term->commission_base !== null && $term->commission_base !== ''
                || $term->commission_days !== null);
        $planHasPartialCommissionTerms = $plan !== null
            && (($plan->commission_pool !== null && ($plan->commission_days === null || (int) $plan->commission_days < 1))
                || ($plan->commission_pool === null && $plan->commission_days !== null));
        if (($snapshotHasCommissionTerms || $planHasPartialCommissionTerms)
            && ($pool === null || $days === null)) {
            return [
                'kind' => 'blocked',
                'pool' => $pool,
                'days' => $days,
                'first_date' => null,
                'blocked_reason' => 'Original commission snapshot or linked plan contains partial terms; refusing to replace them with a retroactive chart entitlement.',
            ];
        }

        if ($pool !== null && $days !== null && bccomp($pool, '0', 4) > 0) {
            return [
                'kind' => 'original',
                'pool' => $pool,
                'days' => $days,
                'first_date' => $this->firstAccrualDate($purchase),
                'resolution_basis' => $identity['identity'] === 'historical-premium-1000'
                    ? 'verified_historical_premium_identity'
                    : ($term === null && $plan === null
                        ? 'immutable_legacy_package_definition'
                        : 'immutable_purchase_snapshot_or_linked_plan'),
                'warning' => $entitlementWarning,
                'blocked_reason' => null,
            ];
        }

        if (($pool !== null && bccomp($pool, '0', 4) <= 0)
            || ($term?->commission_days !== null && (int) $term->commission_days < 1)) {
            return [
                'kind' => 'blocked',
                'pool' => $pool,
                'days' => $days,
                'first_date' => null,
                'blocked_reason' => 'Commission snapshot contains invalid partial or non-positive terms.',
            ];
        }

        return [
            'kind' => 'missing',
            'pool' => null,
            'days' => null,
            'first_date' => null,
            'original_first_date' => $this->firstAccrualDate($purchase),
            'blocked_reason' => null,
        ];
    }

    private function firstAccrualDate(PackagePurchase $purchase): ?string
    {
        $term = $purchase->incomeTerm;
        if ($term?->first_accrual_date !== null) {
            return CarbonImmutable::parse($term->first_accrual_date, $this->timezone())->toDateString();
        }
        $approved = $this->approvalDate($purchase);

        return $approved?->addDays($this->waitDays($purchase))->toDateString();
    }

    private function proposedRetroactiveFirstDate(PackagePurchase $purchase): ?string
    {
        $approved = $this->approvalDate($purchase);
        if ($approved === null) {
            return null;
        }
        return $approved->addDays((int) config('deltasupport.global_level_income_recovery.historical_wait_days', 9))->toDateString();
    }

    private function waitDays(PackagePurchase $purchase): int
    {
        $term = $purchase->incomeTerm;
        if ($term?->wait_days !== null) {
            return max(0, (int) $term->wait_days);
        }
        if ($purchase->planVersion?->wait_days !== null) {
            return max(0, (int) $purchase->planVersion->wait_days);
        }

        return max(0, (int) config('deltasupport.package_income.wait_days', 10));
    }

    private function firstAccrualDateValidation(PackagePurchase $purchase): string
    {
        $stored = $purchase->incomeTerm?->first_accrual_date;
        if ($stored === null) {
            return 'derived_from_approval_timestamp_and_wait_days';
        }
        $storedDate = CarbonImmutable::parse($stored, $this->timezone())->toDateString();
        $derivedDate = $this->firstAccrualDate($purchase);

        return $storedDate === $derivedDate
            ? 'snapshot_matches_approval_timestamp_and_wait_days'
            : 'snapshot_differs_from_approval_timestamp_and_wait_days_review';
    }

    /**
     * @param  array<string, string>  $lineTotals
     * @param  array<string, mixed>  $packageTotal
     * @param  array<string, mixed>  $futureLiability
     * @param  list<array<string, mixed>>  $blocked
     * @param  array<string, mixed>  $creditReconciliation
     * @param  array<string, mixed>  $excludedCredits
     * @param  list<array<string, mixed>>  $recoveryLines
     */
    private function previewEntitlement(
        PackagePurchase $purchase,
        string $packageIdentity,
        string $pool,
        int $days,
        ?string $firstDate,
        string $entitlementClass,
        string $asOfDate,
        array &$lineTotals,
        array &$packageTotal,
        array &$businessDateTotals,
        array &$blocked,
        array &$creditReconciliation,
        array &$excludedCredits,
        array &$recoveryLines,
        array &$futureLiability
    ): void {
        if ($firstDate === null || $days < 1 || bccomp($pool, '0', 4) <= 0) {
            $blocked[] = [
                'source_purchase_id' => (int) $purchase->id,
                'source_member_id' => (string) $purchase->member_id,
                'reason' => 'Commission first date, pool, or duration could not be established.',
            ];

            return;
        }

        $first = CarbonImmutable::parse($firstDate, $this->timezone())->startOfDay();
        $last = $first->addDays($days - 1);
        $futureStart = CarbonImmutable::parse($asOfDate, $this->timezone())->startOfDay()->addDay();
        if ($first->greaterThan($futureStart)) {
            $futureStart = $first;
        }
        $maximumFutureDays = $last->greaterThanOrEqualTo($futureStart)
            ? (int) $futureStart->diffInDays($last) + 1
            : 0;
        $futurePool = bcmul($pool, (string) $maximumFutureDays, 4);
        $futureLiability[$entitlementClass] = bcadd($futureLiability[$entitlementClass], $futurePool, 4);
        $packageTotal['remaining_future_maximum_pool'] = bcadd(
            (string) $packageTotal['remaining_future_maximum_pool'],
            $futurePool,
            4
        );

        $end = $last->lessThan(CarbonImmutable::parse($asOfDate, $this->timezone()))
            ? $last
            : CarbonImmutable::parse($asOfDate, $this->timezone())->startOfDay();
        if ($end->lessThan($first)) {
            return;
        }

        for ($date = $first; $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
            $businessDate = $date->toDateString();
            if ($this->activation->requiresActivation((string) $purchase->package_code)) {
                $activationDate = $this->activation->activationBusinessDate((string) $purchase->package_code);
                if ($activationDate === null) {
                    return;
                }
                if ($date->lessThan($activationDate)) {
                    $blocked[] = [
                        'source_purchase_id' => (int) $purchase->id,
                        'source_member_id' => (string) $purchase->member_id,
                        'business_date' => $businessDate,
                        'reason' => 'Package source activation floor was not reached; this scheduled business date is intentionally excluded.',
                    ];
                    continue;
                }
            }
            $dayIndex = (int) $first->diffInDays($date);
            $chain = $this->sponsorChain((string) $purchase->member_id);
            foreach ($chain['blocked'] as $reason) {
                $blocked[] = [
                    'source_purchase_id' => (int) $purchase->id,
                    'business_date' => $businessDate,
                    'reason' => $reason,
                ];
            }
            foreach ($chain['recipients'] as $recipient) {
                $memberId = $recipient['member_id'];
                $eligibility = $this->recipientEligibility(
                    $memberId,
                    $purchase,
                    $businessDate,
                    $recipient['level']
                );
                if ($eligibility['status'] === 'ineligible') {
                    $existing = $this->reconcileLine(
                        $purchase,
                        $memberId,
                        $recipient['level'],
                        $businessDate,
                        $pool,
                        '0.0000',
                        '0.0000'
                    );
                    $this->recordCreditReconciliation($creditReconciliation, $existing);
                    if ($existing['evidence_present']) {
                        $exclusion = $this->excludedEvidenceContext(
                            (int) $purchase->id,
                            $memberId,
                            $recipient['level'],
                            $businessDate
                        );
                        $this->recordExcludedEvidence(
                            $excludedCredits,
                            $exclusion['category'],
                            (int) $purchase->id,
                            (string) $purchase->package_code,
                            $existing['accrual_row_count'],
                            $existing['ledger_row_count'],
                            $existing['accrual_amount'],
                            $existing['ledger_amount']
                        );
                        $blocked[] = [
                            'source_purchase_id' => (int) $purchase->id,
                            'source_member_id' => (string) $purchase->member_id,
                            'recipient_member_id' => $memberId,
                            'level' => $recipient['level'],
                            'business_date' => $businessDate,
                            'existing_accrual_amount' => $existing['accrual_amount'],
                            'existing_wallet_ledger_amount' => $existing['ledger_amount'],
                            'existing_legacy_transaction_amount' => $existing['legacy_amount'],
                            'credit_reconciliation' => $existing['credit_classification'],
                            'exclusion_category' => $exclusion['category'],
                            'reason' => 'Existing commission evidence is present although the recipient was historically ineligible: '.$eligibility['reason'],
                        ];
                    }

                    continue;
                }
                if ($eligibility['status'] === 'blocked') {
                    $blocked[] = [
                        'source_purchase_id' => (int) $purchase->id,
                        'source_member_id' => (string) $purchase->member_id,
                        'recipient_member_id' => $memberId,
                        'level' => $recipient['level'],
                        'business_date' => $businessDate,
                        'reason' => $eligibility['reason'],
                    ];

                    continue;
                }

                $ruleContext = $this->rules->postingContextFor($purchase, $businessDate);
                $rate = $this->rules->rateForLevelForPurchase($purchase, $businessDate, $recipient['level']);
                if ($rate === null || ! $this->rateChartIsApproved($purchase, $businessDate)) {
                    $blocked[] = [
                        'source_purchase_id' => (int) $purchase->id,
                        'recipient_member_id' => $memberId,
                        'level' => $recipient['level'],
                        'business_date' => $businessDate,
                        'reason' => 'Applicable commission rate chart is missing, invalid, or differs from the authorized 20-level chart.',
                    ];

                    continue;
                }

                $expected = $this->commissionAmount($purchase, $pool, $rate, $dayIndex, $recipient['level']);
                $reconciliation = $this->reconcileLine(
                    $purchase,
                    $memberId,
                    $recipient['level'],
                    $businessDate,
                    $pool,
                    $rate,
                    $expected
                );
                $this->recordCreditReconciliation($creditReconciliation, $reconciliation);
                $row = [
                    'source_purchase_id' => (int) $purchase->id,
                    'source_member_id' => (string) $purchase->member_id,
                    'recipient_member_id' => $memberId,
                    'package_code' => (string) $purchase->package_code,
                    'purchase_price' => bcadd((string) $purchase->price_usd, '0', 4),
                    'package_identity' => $packageIdentity,
                    'business_date' => $businessDate,
                    'level' => $recipient['level'],
                    'commission_pool' => bcadd($pool, '0', 4),
                    'entitlement_class' => $entitlementClass,
                    'commission_rate_percentage' => bcadd($rate, '0', 4),
                    'commission_rule_mode' => $ruleContext['mode'],
                    'commission_rule_version_id' => $ruleContext['version']?->id,
                    'commission_rule_applicability' => $ruleContext['applicability'],
                    'commission_rule_effective_from' => $ruleContext['effective_from'],
                    'commission_rule_reason' => $ruleContext['reason'],
                    'expected_commission' => $expected,
                    'already_credited' => $reconciliation['credited'],
                    'unpaid_difference' => $reconciliation['blocked'] ? '0.0000' : $reconciliation['unpaid'],
                    'eligibility_evidence' => $eligibility['evidence'],
                    'recovery_status' => $reconciliation['status'],
                    'credit_reconciliation' => $reconciliation['credit_classification'],
                    'accrual_amount' => $reconciliation['accrual_amount'],
                    'wallet_ledger_amount' => $reconciliation['ledger_amount'],
                    'legacy_transaction_amount' => $reconciliation['legacy_amount'],
                ];
                $recoveryLines[] = $row;
                $this->addMemberTotal($lineTotals, $memberId, $row);
                $this->addBusinessDateTotal($businessDateTotals, $businessDate, $row);
                $packageTotal['expected_eligible'] = bcadd($packageTotal['expected_eligible'], $expected, 4);
                $packageTotal['already_credited'] = bcadd($packageTotal['already_credited'], $reconciliation['credited'], 4);
                $packageTotal['unpaid_difference'] = bcadd($packageTotal['unpaid_difference'], $row['unpaid_difference'], 4);
                $packageTotal[$entitlementClass.'_unpaid'] = bcadd($packageTotal[$entitlementClass.'_unpaid'], $row['unpaid_difference'], 4);

                if ($reconciliation['blocked']) {
                    $blocked[] = [
                        'source_purchase_id' => (int) $purchase->id,
                        'recipient_member_id' => $memberId,
                        'level' => $recipient['level'],
                        'business_date' => $businessDate,
                        'reason' => $reconciliation['reason'],
                    ];
                }
            }
        }
    }

    /**
     * @return array{recipients: list<array{member_id: string, level: int}>, blocked: list<string>}
     */
    private function sponsorChain(string $sourceMemberId): array
    {
        $source = $this->members[$sourceMemberId] ?? null;
        if ($source === null) {
            return ['recipients' => [], 'blocked' => ['Source member record is missing.']];
        }

        $recipients = [];
        $blocked = [];
        $seen = [$sourceMemberId => true];
        $cursor = (string) $source->sponsor_id;
        for ($level = 1; $level <= ReferralLevelEligibility::MAX_LEVELS; $level++) {
            if ($cursor === '') {
                break;
            }
            if (isset($seen[$cursor])) {
                $blocked[] = 'Sponsor hierarchy cycle detected before level '.$level.'.';

                break;
            }
            $seen[$cursor] = true;
            if ($cursor === (string) config('deltasupport.package_income.admin_root_id', 'ST666666')) {
                break;
            }
            $member = $this->members[$cursor] ?? null;
            if ($member === null) {
                $blocked[] = 'Sponsor '.$cursor.' has no member record before level '.$level.'.';

                break;
            }
            $recipients[] = ['member_id' => $cursor, 'level' => $level];
            $cursor = (string) $member->sponsor_id;
        }

        return ['recipients' => $recipients, 'blocked' => $blocked];
    }

    /**
     * @return array{status: string, reason: ?string, evidence: array<string, mixed>}
     */
    private function recipientEligibility(
        string $memberId,
        PackagePurchase $sourcePurchase,
        string $businessDate,
        int $level
    ): array {
        $member = $this->members[$memberId] ?? null;
        if ($member === null) {
            return ['status' => 'blocked', 'reason' => 'Recipient member record is missing.', 'evidence' => []];
        }
        if ($memberId === (string) config('deltasupport.package_income.admin_root_id', 'ST666666')) {
            return ['status' => 'ineligible', 'reason' => null, 'evidence' => ['admin_root_excluded' => true]];
        }
        if ($this->paymentIntegrationAuthorized && ! $this->paymentBlocksAvailable) {
            return ['status' => 'blocked', 'reason' => 'Payment control integration is enabled but member_payment_blocks is missing.', 'evidence' => []];
        }
        if ($this->paymentIntegrationAuthorized && $this->isPaymentBlocked($memberId, $businessDate)) {
            return ['status' => 'ineligible', 'reason' => 'Level Income payment was blocked on this business date.', 'evidence' => ['payment_control' => 'blocked']];
        }

        $snapshot = $this->eligibilitySnapshot($businessDate);
        $directCount = (int) ($snapshot['legacy_qualifying_directs'][$memberId] ?? 0);
        $ruleMode = $this->rules->usesAuthorizedConfiguration($sourcePurchase, $businessDate)
            ? LevelIncomeRuleResolver::MODE_AUTHORIZED
            : LevelIncomeRuleResolver::MODE_LEGACY;
        if ($ruleMode === LevelIncomeRuleResolver::MODE_AUTHORIZED) {
            $version = $this->authorizedRule;
            if ($version === null) {
                return ['status' => 'blocked', 'reason' => 'Applicable authorized Level Income rule version is unavailable.', 'evidence' => []];
            }
            $metric = $this->authorizedMetric($memberId, $version, $snapshot);
            $activated = $this->authorizedPersonalActivation($memberId, $version, $snapshot);
            if (! $activated) {
                return ['status' => 'ineligible', 'reason' => 'Recipient did not have personal activation under the applicable authorized rule.', 'evidence' => [
                    'personal_activation' => false,
                    'rule_mode' => $ruleMode,
                    'business_date' => $businessDate,
                ]];
            }
            $unlocked = $this->rules->unlockedLevelsForPurchase($sourcePurchase, $businessDate, $metric, $activated);
            if ($version->grandfather_existing_unlock) {
                if ($version->grandfather_captured_at !== null && ! Schema::hasTable('level_income_unlock_grandfather_snapshots')) {
                    return ['status' => 'blocked', 'reason' => 'Grandfathering was captured but its snapshot table is missing.', 'evidence' => []];
                }
                $snapshotLevels = $this->grandfatherSnapshots[$memberId] ?? null;
                if ($snapshotLevels !== null) {
                    $legacyUnlock = $this->rules->legacyLevelsForCount($directCount);
                    $unlocked = max($unlocked, min($snapshotLevels, $legacyUnlock));
                }
            }
        } else {
            $activated = (bool) ($snapshot['qualified_members'][$memberId] ?? false);
            if (! $activated) {
                return ['status' => 'ineligible', 'reason' => 'Recipient did not have personal activation on this business date.', 'evidence' => [
                    'personal_activation' => false,
                    'rule_mode' => $ruleMode,
                    'business_date' => $businessDate,
                ]];
            }
            $unlocked = $this->rules->unlockedLevelsForPurchase($sourcePurchase, $businessDate, $directCount, $activated);
        }

        if ($unlocked < $level) {
            return ['status' => 'ineligible', 'reason' => 'Recipient had fewer unlocked levels than this referral level.', 'evidence' => [
                'rule_mode' => $ruleMode,
                'unlocked_levels' => $unlocked,
                'business_date' => $businessDate,
            ]];
        }

        return ['status' => 'eligible', 'reason' => null, 'evidence' => [
            'personal_activation' => true,
            'rule_mode' => $ruleMode,
            'qualifying_direct_count' => $directCount,
            'unlocked_levels' => $unlocked,
            'business_date' => $businessDate,
            'payment_control' => $this->paymentIntegrationAuthorized ? 'allowed' : 'integration_not_authorized',
        ]];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function authorizedMetric(string $memberId, LevelIncomeRuleVersion $version, array $snapshot): int
    {
        $basis = $this->qualification->normalizeBasis($version->direct_qualification_basis);
        $tourOnly = (bool) $version->tour_only_qualifies_for_unlock;
        $directIds = $snapshot['direct_ids'][$memberId] ?? [];
        $registered = count($directIds);

        if ($basis === LevelIncomeDirectQualification::BASIS_REGISTERED_DIRECTS) {
            return $registered;
        }
        if ($basis === LevelIncomeDirectQualification::BASIS_APPROVED_PACKAGE_DIRECTS) {
            return $this->countPurchasingDirects($directIds, $snapshot, false, $tourOnly);
        }
        if ($basis === LevelIncomeDirectQualification::BASIS_APPROVED_PACKAGE_PURCHASE_COUNT) {
            return $this->countDirectPurchases($directIds, $snapshot, false, $tourOnly);
        }
        if ($basis === LevelIncomeDirectQualification::BASIS_INCOME_ELIGIBLE_DIRECTS) {
            return $this->countPurchasingDirects($directIds, $snapshot, true, $tourOnly);
        }

        return $this->combinedMetric($memberId, $version, $snapshot, $registered, $directIds, $tourOnly);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function authorizedPersonalActivation(string $memberId, LevelIncomeRuleVersion $version, array $snapshot): bool
    {
        $basis = $this->qualification->normalizeBasis($version->direct_qualification_basis);
        $incomeOnly = $basis === LevelIncomeDirectQualification::BASIS_INCOME_ELIGIBLE_DIRECTS;
        if ($basis === LevelIncomeDirectQualification::BASIS_COMBINED_JOINING_AND_PURCHASE) {
            $incomeOnly = $this->qualification->normalizePurchaseScope($version->combined_purchase_scope)
                === LevelIncomeDirectQualification::BASIS_INCOME_ELIGIBLE_DIRECTS;
        }

        return $this->hasQualifyingPurchase(
            $snapshot['approved_by_member'][$memberId] ?? [],
            $incomeOnly,
            (bool) $version->tour_only_qualifies_for_unlock
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  list<string>  $directIds
     */
    private function combinedMetric(
        string $memberId,
        LevelIncomeRuleVersion $version,
        array $snapshot,
        int $registered,
        array $directIds,
        bool $tourOnly
    ): int {
        $joiningEnabled = (bool) $version->combined_joining_enabled;
        $purchaseEnabled = (bool) $version->combined_purchase_enabled;
        $scope = $this->qualification->normalizePurchaseScope($version->combined_purchase_scope);
        $repeat = $this->qualification->normalizeRepeatMode($version->combined_repeat_purchase_mode);
        $doublePolicy = $this->qualification->normalizeDoubleCreditPolicy($version->combined_double_credit_policy);
        $joinUnit = max(0, (int) $version->combined_joining_unit_value);
        $purchaseUnit = max(0, (int) $version->combined_purchase_unit_value);

        if ($scope === LevelIncomeDirectQualification::BASIS_PERSONAL_APPROVED_PURCHASES) {
            $purchaseRows = $this->countMemberPurchases(
                $snapshot['approved_by_member'][$memberId] ?? [],
                false,
                $tourOnly
            );
            $purchasingUnique = $purchaseRows > 0 ? 1 : 0;
        } else {
            $incomeOnly = $scope === LevelIncomeDirectQualification::BASIS_INCOME_ELIGIBLE_DIRECTS;
            $purchasingUnique = $this->countPurchasingDirects($directIds, $snapshot, $incomeOnly, $tourOnly);
            $purchaseRows = $this->countDirectPurchases($directIds, $snapshot, $incomeOnly, $tourOnly);
        }

        $purchaseRaw = 0;
        if ($purchaseEnabled) {
            if ($scope === LevelIncomeDirectQualification::BASIS_PERSONAL_APPROVED_PURCHASES) {
                $purchaseRaw = $repeat === LevelIncomeDirectQualification::REPEAT_EACH_PURCHASE
                    ? $purchaseRows
                    : $purchasingUnique;
            } elseif ($scope === LevelIncomeDirectQualification::BASIS_APPROVED_PACKAGE_PURCHASE_COUNT
                || $repeat === LevelIncomeDirectQualification::REPEAT_EACH_PURCHASE) {
                $purchaseRaw = $purchaseRows;
            } else {
                $purchaseRaw = $purchasingUnique;
            }
        }

        $joiningRaw = $joiningEnabled ? $registered : 0;
        $joiningForPolicy = $joiningRaw;
        if ($doublePolicy === LevelIncomeDirectQualification::DOUBLE_PREVENT_OVERLAP
            && $joiningEnabled
            && $purchaseEnabled
            && $scope !== LevelIncomeDirectQualification::BASIS_PERSONAL_APPROVED_PURCHASES) {
            $joiningForPolicy = max(0, $registered - $purchasingUnique);
        }
        $joiningWeighted = $joiningEnabled ? $joiningForPolicy * $joinUnit : 0;
        $purchaseWeighted = $purchaseEnabled ? $purchaseRaw * $purchaseUnit : 0;

        return match ($doublePolicy) {
            LevelIncomeDirectQualification::DOUBLE_MAX_ONLY => max($joiningWeighted, $purchaseWeighted),
            default => $joiningWeighted + $purchaseWeighted,
        };
    }

    /**
     * @param  list<string>  $directIds
     * @param  array<string, mixed>  $snapshot
     */
    private function countPurchasingDirects(array $directIds, array $snapshot, bool $incomeOnly, bool $tourOnly): int
    {
        $count = 0;
        foreach ($directIds as $directId) {
            if ($this->countMemberPurchases($snapshot['approved_by_member'][$directId] ?? [], $incomeOnly, $tourOnly) > 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<string>  $directIds
     * @param  array<string, mixed>  $snapshot
     */
    private function countDirectPurchases(array $directIds, array $snapshot, bool $incomeOnly, bool $tourOnly): int
    {
        $count = 0;
        foreach ($directIds as $directId) {
            $count += $this->countMemberPurchases(
                $snapshot['approved_by_member'][$directId] ?? [],
                $incomeOnly,
                $tourOnly
            );
        }

        return $count;
    }

    /**
     * @param  list<PackagePurchase>  $purchases
     */
    private function countMemberPurchases(array $purchases, bool $incomeOnly, bool $tourOnly): int
    {
        $count = 0;
        foreach ($purchases as $purchase) {
            if ($this->matchesVersionPurchaseFilter($purchase, $incomeOnly, $tourOnly)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<PackagePurchase>  $purchases
     */
    private function hasQualifyingPurchase(array $purchases, bool $incomeOnly, bool $tourOnly): bool
    {
        foreach ($purchases as $purchase) {
            if ($this->matchesVersionPurchaseFilter($purchase, $incomeOnly, $tourOnly)) {
                return true;
            }
        }

        return false;
    }

    private function matchesVersionPurchaseFilter(PackagePurchase $purchase, bool $incomeOnly, bool $tourOnly): bool
    {
        if ($incomeOnly) {
            $types = ReferralLevelEligibility::QUALIFYING_PACKAGE_TYPES;
            if ($tourOnly) {
                $types = array_values(array_unique(array_merge($types, [Package::TYPE_TOUR])));
            }
            $configuredCodes = array_keys((array) config('deltasupport.package_income.packages', []));
            $package = $this->packagesById[(int) $purchase->package_id] ?? null;

            return in_array($purchase->package_type, $types, true)
                || (in_array($purchase->package_code, $configuredCodes, true) && (bool) $package?->level_commission_eligible);
        }

        $types = PackageBusinessVolumeEligibility::BUSINESS_VOLUME_PACKAGE_TYPES;
        if (! $tourOnly) {
            $types = array_values(array_filter($types, fn (string $type): bool => $type !== Package::TYPE_TOUR));
        }

        return in_array($purchase->package_type, $types, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function eligibilitySnapshot(string $businessDate): array
    {
        if (isset($this->eligibilitySnapshots[$businessDate])) {
            return $this->eligibilitySnapshots[$businessDate];
        }

        $databaseCut = $this->scheduleInstant($businessDate)
            ->timezone((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
        $directIds = [];
        foreach ($this->members as $memberId => $member) {
            if ($member->created_at !== null && $member->created_at->toDateTimeString() <= $databaseCut) {
                $sponsor = (string) $member->sponsor_id;
                if ($sponsor !== '' && $sponsor !== $memberId) {
                    $directIds[$sponsor][] = $memberId;
                }
            }
        }

        $approvedByMember = [];
        $qualifiedMembers = [];
        foreach ($this->purchases as $purchase) {
            if ($purchase->reviewed_at === null || $purchase->reviewed_at->toDateTimeString() > $databaseCut) {
                continue;
            }
            $approvedByMember[(string) $purchase->member_id][] = $purchase;
            if ($this->isLegacyQualifyingPurchase($purchase)) {
                $qualifiedMembers[(string) $purchase->member_id] = true;
            }
        }

        $legacyQualifyingDirects = [];
        foreach ($directIds as $sponsorId => $ids) {
            $count = 0;
            foreach ($ids as $directId) {
                if (isset($qualifiedMembers[$directId])) {
                    $count++;
                }
            }
            $legacyQualifyingDirects[$sponsorId] = $count;
        }

        return $this->eligibilitySnapshots[$businessDate] = [
            'direct_ids' => $directIds,
            'approved_by_member' => $approvedByMember,
            'qualified_members' => $qualifiedMembers,
            'legacy_qualifying_directs' => $legacyQualifyingDirects,
        ];
    }

    private function isLegacyQualifyingPurchase(PackagePurchase $purchase): bool
    {
        if ($purchase->status !== PackagePurchase::APPROVED) {
            return false;
        }
        if (in_array($purchase->package_type, ReferralLevelEligibility::QUALIFYING_PACKAGE_TYPES, true)) {
            return true;
        }

        $package = $this->packagesById[(int) $purchase->package_id] ?? null;
        $configuredCodes = array_keys((array) config('deltasupport.package_income.packages', []));
        if (in_array($purchase->package_code, $configuredCodes, true) && (bool) $package?->level_commission_eligible) {
            return true;
        }

        return $purchase->package_type === Package::TYPE_TOUR && (bool) $package?->level_commission_eligible;
    }

    private function isPaymentBlocked(string $memberId, string $businessDate): bool
    {
        foreach ($this->paymentBlocks[$memberId] ?? [] as $block) {
            if ($block->income_type !== MemberPaymentBlock::TYPE_LEVEL) {
                continue;
            }
            $start = $block->start_date?->toDateString();
            $end = $block->end_date?->toDateString();
            if ($start !== null && $start <= $businessDate && ($end === null || $end > $businessDate)) {
                return true;
            }
        }

        return false;
    }

    private function rateChartIsApproved(PackagePurchase $purchase, string $businessDate): bool
    {
        $rates = $this->rules->rateChartForPurchase($purchase, $businessDate);
        if (count($rates) !== count(CommissionPlan::RATE_BY_LEVEL)) {
            return false;
        }
        foreach (CommissionPlan::RATE_BY_LEVEL as $level => $rate) {
            if (! isset($rates[$level]) || bccomp((string) $rates[$level], $rate, 4) !== 0) {
                return false;
            }
        }

        return true;
    }

    private function commissionAmount(PackagePurchase $purchase, string $pool, string $rate, int $dayIndex, int $level): string
    {
        if ((string) $purchase->package_code === SevenPackageLevelIncome::SHARE_10_CODE) {
            $allocation = SevenPackageLevelIncome::share10DailyAllocationForDay($dayIndex);

            return bcadd((string) ($allocation[$level] ?? '0.0000'), '0', 4);
        }

        return bcdiv(bcmul($pool, $rate, 4), '100', 4);
    }

    /**
     * @return array{credited: string, unpaid: string, blocked: bool, status: string, reason: ?string, credit_classification: ?string, accrual_amount: string, calculated_amount: string, ledger_amount: string, legacy_amount: string, evidence_present: bool, accrual_row_count: int, ledger_row_count: int}
     */
    private function reconcileLine(
        PackagePurchase $purchase,
        string $memberId,
        int $level,
        string $businessDate,
        string $pool,
        string $rate,
        string $expected
    ): array {
        $key = $this->lineKey((int) $purchase->id, $memberId, $level, $businessDate);
        $this->reconciledAccrualKeys[$key] = true;
        $ledgerLineKey = $this->ledgerLineKey((int) $purchase->id, $memberId, $businessDate);
        $this->reconciledLedgerKeys[$ledgerLineKey] = true;
        $accrualRows = $this->accrualsByLine[$key] ?? [];
        $reference = 'PLVL-'.(int) $purchase->id.'-'.$memberId.'-'.str_replace('-', '', $businessDate);
        $ledgerRows = $this->ledgerByLine[$ledgerLineKey] ?? [];
        if ($ledgerRows === []) {
            $ledgerRows = $this->ledgerByReference[$reference] ?? [];
        }
        $legacyKey = $this->legacyCandidateKey((string) $purchase->member_id, $memberId, $level, $businessDate);
        $legacyRows = $this->legacyByCandidateLine[$legacyKey] ?? [];
        $accrued = '0.0000';
        $calculated = '0.0000';
        $baseAccrualRows = [];
        $adjustmentAccrualRows = [];
        foreach ($accrualRows as $row) {
            $parsed = $this->packageLevelLineFromReference((string) $row->reference);
            if ($parsed !== null
                && $parsed['purchase_id'] === (int) $purchase->id
                && $parsed['member_id'] === $memberId
                && $parsed['business_date'] === $businessDate
                && (
                    ($row->accrual_type ?? null) === 'recovery_adjustment'
                    || str_starts_with((string) $row->reference, 'PLVL-REM-')
                    || str_starts_with((string) $row->reference, 'PLVL-PREM-')
                )) {
                $adjustmentAccrualRows[] = $row;
            } else {
                $baseAccrualRows[] = $row;
            }
            if ($row->status === 'accrued') {
                $accrued = bcadd($accrued, (string) $row->amount, 4);
            } elseif ($row->status === 'calculated') {
                $calculated = bcadd($calculated, (string) $row->amount, 4);
            }
        }

        $ledgerAmount = '0.0000';
        foreach ($ledgerRows as $row) {
            if ($row->wallet === 'working' && $row->direction === 'credit') {
                $ledgerAmount = bcadd($ledgerAmount, (string) $row->amount, 4);
            }
        }

        $legacyAmount = '0.0000';
        foreach ($legacyRows as $row) {
            $legacyAmount = bcadd($legacyAmount, bcadd((string) $row->income_amount, '0', 4), 4);
        }

        $credited = bccomp($accrued, $ledgerAmount, 4) >= 0 ? $accrued : $ledgerAmount;
        $invalidAccrual = false;
        foreach ($accrualRows as $row) {
            $parsed = $this->packageLevelLineFromReference((string) $row->reference);
            if ((int) $row->package_purchase_id !== (int) $purchase->id
                || (string) $row->member_id !== $memberId
                || (string) $row->from_member_id !== (string) $purchase->member_id
                || (int) $row->level !== $level
                || $row->business_date->toDateString() !== $businessDate
                || (string) $row->package_code !== (string) $purchase->package_code
                || $parsed === null
                || $parsed['purchase_id'] !== (int) $purchase->id
                || $parsed['member_id'] !== $memberId
                || $parsed['business_date'] !== $businessDate
                || bccomp((string) $row->amount, '0', 4) <= 0) {
                $invalidAccrual = true;
                break;
            }
        }
        $invalidLedger = false;
        foreach ($ledgerRows as $row) {
            $parsed = $this->packageLevelLineFromReference((string) $row->reference);
            if ($row->wallet !== 'working'
                || $row->direction !== 'credit'
                || $row->denomination !== 'USDT'
                || (string) $row->member_id !== $memberId
                || ($row->package_purchase_id !== null
                    && (int) $row->package_purchase_id !== (int) $purchase->id)
                || $parsed === null
                || $parsed['purchase_id'] !== (int) $purchase->id
                || $parsed['member_id'] !== $memberId
                || $parsed['business_date'] !== $businessDate
                || bccomp((string) $row->amount, '0', 4) <= 0) {
                $invalidLedger = true;
                break;
            }
        }

        $ledgerReferences = [];
        foreach ($ledgerRows as $row) {
            $ledgerReferences[(string) $row->reference][] = $row;
        }
        $duplicateLedgerReference = collect($ledgerReferences)->contains(
            static fn (array $rows): bool => count($rows) > 1
        );
        $duplicate = count($baseAccrualRows) > 1
            || count($adjustmentAccrualRows) > 1
            || (count($ledgerRows) > count($accrualRows) && count($ledgerRows) > 1)
            || $duplicateLedgerReference;
        $exactPair = $accrualRows !== []
            && $calculated === '0.0000'
            && count($accrualRows) === count($ledgerRows)
            && ! $invalidAccrual
            && ! $invalidLedger
            && bccomp($accrued, $ledgerAmount, 4) === 0;
        if ($exactPair) {
            foreach ($accrualRows as $row) {
                $matchingLedger = $ledgerReferences[(string) $row->reference] ?? [];
                if ($row->status !== 'accrued'
                    || count($matchingLedger) !== 1
                    || bccomp((string) $row->amount, (string) $matchingLedger[0]->amount, 4) !== 0) {
                    $exactPair = false;
                    break;
                }
            }
        }
        $evidencePresent = $accrualRows !== [] || $ledgerRows !== [] || $legacyRows !== [];
        $creditClassification = $duplicate
            ? 'duplicate'
            : ($legacyRows !== []
                || ! Schema::hasTable('package_level_accruals')
                || ! Schema::hasTable('wallet_ledger_entries')
                || ! $this->legacyTableAvailable
                || $invalidAccrual
                || $invalidLedger
                ? 'ambiguous'
                : ($exactPair ? 'matched' : ($evidencePresent ? 'unmatched' : null)));

        $blockedReason = null;
        if ($legacyRows !== []) {
            $blockedReason = 'A legacy commission transaction matches this source, recipient, level, and date but cannot be safely assigned to this package purchase.';
        } elseif (! Schema::hasTable('package_level_accruals') || ! Schema::hasTable('wallet_ledger_entries')) {
            $blockedReason = 'Package accrual or wallet ledger table is missing; existing credits cannot be reconciled.';
        } elseif (! $this->legacyTableAvailable) {
            $blockedReason = 'Legacy commission transaction table is missing; prior credits cannot be ruled out.';
        } elseif ($duplicate) {
            $blockedReason = 'Duplicate package accrual or Working Wallet ledger credit exists for this line.';
        } elseif ($invalidAccrual || $invalidLedger) {
            $blockedReason = 'Existing accrual or ledger attributes do not match the source purchase, recipient, level, date, Working Wallet, or USDT denomination.';
        } elseif ($ledgerAmount !== '0.0000' && $accrued === '0.0000') {
            $blockedReason = 'Working Wallet credit exists without a matching accrued package Level Income record.';
        } elseif ($accrued !== '0.0000' && bccomp($accrued, $ledgerAmount, 4) !== 0) {
            $blockedReason = 'Accrued package amount does not reconcile to matching Working Wallet ledger credits.';
        } elseif ($calculated !== '0.0000') {
            $blockedReason = 'A calculated but unposted package accrual exists; reconcile it before recovery posting.';
        } elseif (bccomp($credited, $expected, 4) === 1) {
            $blockedReason = 'Existing credits exceed the applicable expected commission; no debit or recovery is proposed.';
        }

        $unpaid = bccomp($expected, $credited, 4) === 1 ? bcsub($expected, $credited, 4) : '0.0000';

        return [
            'credited' => $credited,
            'unpaid' => $unpaid,
            'blocked' => $blockedReason !== null,
            'status' => $blockedReason !== null
                ? 'blocked_for_reconciliation'
                : ($unpaid === '0.0000' ? 'fully_credited' : 'unpaid_preview'),
            'reason' => $blockedReason,
            'credit_classification' => $creditClassification,
            'accrual_amount' => $accrued,
            'calculated_amount' => $calculated,
            'ledger_amount' => $ledgerAmount,
            'legacy_amount' => $legacyAmount,
            'evidence_present' => $evidencePresent,
            'accrual_row_count' => count($accrualRows),
            'ledger_row_count' => count($ledgerRows),
        ];
    }

    private function emptyCreditReconciliation(): array
    {
        $categories = [];
        foreach (['matched', 'unmatched', 'ambiguous', 'duplicate'] as $name) {
            $categories[$name] = [
                'line_count' => 0,
                'package_accrual_amount' => '0.0000',
                'wallet_ledger_credit_amount' => '0.0000',
                'legacy_commission_amount' => '0.0000',
                'verified_matched_credit_amount' => '0.0000',
            ];
        }

        return $categories;
    }

    /**
     * @param  array<string, mixed>  $totals
     * @param  array<string, mixed>  $line
     */
    private function recordCreditReconciliation(array &$totals, array $line): void
    {
        $classification = $line['credit_classification'] ?? null;
        if ($classification === null || ! isset($totals[$classification])) {
            return;
        }

        $totals[$classification]['line_count']++;
        $totals[$classification]['package_accrual_amount'] = bcadd(
            $totals[$classification]['package_accrual_amount'],
            (string) ($line['accrual_amount'] ?? '0.0000'),
            4
        );
        $totals[$classification]['wallet_ledger_credit_amount'] = bcadd(
            $totals[$classification]['wallet_ledger_credit_amount'],
            (string) ($line['ledger_amount'] ?? '0.0000'),
            4
        );
        $totals[$classification]['legacy_commission_amount'] = bcadd(
            $totals[$classification]['legacy_commission_amount'],
            (string) ($line['legacy_amount'] ?? '0.0000'),
            4
        );
        if ($classification === 'matched') {
            $totals[$classification]['verified_matched_credit_amount'] = bcadd(
                $totals[$classification]['verified_matched_credit_amount'],
                (string) ($line['ledger_amount'] ?? '0.0000'),
                4
            );
        }
    }

    /**
     * Report package evidence outside the reconstructed eligible sponsor-chain lines.
     *
     * @param  list<array<string, mixed>>  $blocked
     * @param  array<string, int>  $summary
     * @param  array<string, mixed>  $creditReconciliation
     * @param  array<string, mixed>  $excludedCredits
     */
    private function auditUnmatchedEvidence(
        array &$blocked,
        array &$summary,
        array &$creditReconciliation,
        array &$excludedCredits
    ): void {
        $orphanLedgerKeys = [];
        foreach ($this->accrualsByLine as $key => $rows) {
            if (isset($this->reconciledAccrualKeys[$key])) {
                continue;
            }
            $first = $rows[0];
            $purchaseId = (int) $first->package_purchase_id;
            $memberId = (string) $first->member_id;
            $level = (int) $first->level;
            $businessDate = $first->business_date->toDateString();
            $ledgerKey = $this->ledgerLineKey($purchaseId, $memberId, $businessDate);
            $ledgerRows = isset($this->reconciledLedgerKeys[$ledgerKey])
                ? []
                : ($this->ledgerByLine[$ledgerKey] ?? []);
            $accrualAmount = '0.0000';
            foreach ($rows as $row) {
                if ($row->status === 'accrued') {
                    $accrualAmount = bcadd($accrualAmount, (string) $row->amount, 4);
                }
            }
            $ledgerAmount = '0.0000';
            foreach ($ledgerRows as $row) {
                if ($row->wallet === 'working' && $row->direction === 'credit') {
                    $ledgerAmount = bcadd($ledgerAmount, (string) $row->amount, 4);
                }
            }
            $purchase = $this->purchases[$purchaseId] ?? null;
            $invalidAccrual = $purchase === null;
            foreach ($rows as $row) {
                if ($purchase === null
                    || (string) $row->from_member_id !== (string) $purchase->member_id
                    || (string) $row->package_code !== (string) $purchase->package_code
                    || bccomp((string) $row->amount, '0', 4) <= 0) {
                    $invalidAccrual = true;
                }
            }
            $invalidLedger = false;
            foreach ($ledgerRows as $row) {
                $parsed = $this->packageLevelLineFromReference((string) $row->reference);
                if ($parsed === null
                    || $parsed['purchase_id'] !== $purchaseId
                    || $parsed['member_id'] !== $memberId
                    || $parsed['business_date'] !== $businessDate
                    || (string) $row->member_id !== $memberId
                    || ($row->package_purchase_id !== null && (int) $row->package_purchase_id !== $purchaseId)
                    || $row->wallet !== 'working'
                    || $row->direction !== 'credit'
                    || $row->denomination !== 'USDT'
                    || bccomp((string) $row->amount, '0', 4) <= 0) {
                    $invalidLedger = true;
                }
            }
            $exactPair = count($rows) === 1
                && $rows[0]->status === 'accrued'
                && count($ledgerRows) === 1
                && ! $invalidAccrual
                && ! $invalidLedger
                && bccomp($accrualAmount, $ledgerAmount, 4) === 0;
            $classification = count($rows) > 1 || count($ledgerRows) > 1
                ? 'duplicate'
                : ($invalidAccrual || $invalidLedger
                    ? 'ambiguous'
                    : ($exactPair ? 'matched' : 'unmatched'));
            $this->recordCreditReconciliation($creditReconciliation, [
                'credit_classification' => $classification,
                'accrual_amount' => $accrualAmount,
                'ledger_amount' => $ledgerAmount,
                'legacy_amount' => '0.0000',
            ]);
            $exclusion = $this->excludedEvidenceContext($purchaseId, $memberId, $level, $businessDate);
            $this->recordExcludedEvidence(
                $excludedCredits,
                $exclusion['category'],
                $purchaseId,
                (string) ($purchase?->package_code ?? ''),
                count($rows),
                count($ledgerRows),
                $accrualAmount,
                $ledgerAmount
            );
            $orphanLedgerKeys[$ledgerKey] = true;

            foreach ($rows as $row) {
                $blocked[] = [
                    'source_purchase_id' => (int) $row->package_purchase_id,
                    'source_member_id' => (string) ($this->purchases[(int) $row->package_purchase_id]->member_id ?? ''),
                    'recipient_member_id' => (string) $row->member_id,
                    'level' => (int) $row->level,
                    'business_date' => $row->business_date->toDateString(),
                    'existing_accrual_amount' => bcadd((string) $row->amount, '0', 4),
                    'existing_wallet_ledger_amount' => $ledgerAmount,
                    'credit_reconciliation' => $classification,
                    'exclusion_category' => $exclusion['category'],
                    'reason' => $exclusion['reason'],
                ];
                $summary['orphaned_package_level_accrual_rows']++;
            }
        }

        $orphanLedgerRows = [];
        foreach ($this->ledgerByReference as $reference => $rows) {
            $parsed = $this->packageLevelLineFromReference((string) $reference);
            foreach ($rows as $row) {
                $purchaseId = $parsed['purchase_id'] ?? (int) ($row->package_purchase_id ?? 0);
                $memberId = $parsed['member_id'] ?? (string) $row->member_id;
                $businessDate = $parsed['business_date'] ?? null;
                $ledgerKey = $businessDate !== null
                    ? $this->ledgerLineKey($purchaseId, $memberId, $businessDate)
                    : 'reference|'.(string) $reference;
                if (isset($this->reconciledLedgerKeys[$ledgerKey]) || isset($orphanLedgerKeys[$ledgerKey])) {
                    continue;
                }
                $orphanLedgerRows[$ledgerKey][] = [
                    'parsed' => $parsed,
                    'reference' => (string) $reference,
                    'row' => $row,
                    'purchase_id' => $purchaseId,
                    'member_id' => $memberId,
                    'business_date' => $businessDate,
                ];
            }
        }

        foreach ($orphanLedgerRows as $ledgerKey => $items) {
            $ledgerAmount = '0.0000';
            $invalid = false;
            foreach ($items as $item) {
                $row = $item['row'];
                $ledgerAmount = $row->wallet === 'working' && $row->direction === 'credit'
                    ? bcadd($ledgerAmount, (string) $row->amount, 4)
                    : $ledgerAmount;
                if ($item['parsed'] === null
                    || (string) $row->member_id !== $item['member_id']
                    || ($row->package_purchase_id !== null
                        && (int) $row->package_purchase_id !== $item['purchase_id'])
                    || $row->wallet !== 'working'
                    || $row->direction !== 'credit'
                    || $row->denomination !== 'USDT') {
                    $invalid = true;
                }
            }
            $classification = count($items) > 1
                ? 'duplicate'
                : ($invalid
                    ? 'ambiguous'
                    : (isset($this->purchases[$items[0]['purchase_id']])
                        ? 'unmatched'
                        : 'ambiguous'));
            $this->recordCreditReconciliation($creditReconciliation, [
                'credit_classification' => $classification,
                'accrual_amount' => '0.0000',
                'ledger_amount' => $ledgerAmount,
                'legacy_amount' => '0.0000',
            ]);
            $firstItem = $items[0];
            $exclusion = $this->excludedEvidenceContext(
                $firstItem['purchase_id'],
                $firstItem['member_id'],
                null,
                $firstItem['business_date']
            );
            $this->recordExcludedEvidence(
                $excludedCredits,
                $exclusion['category'],
                $firstItem['purchase_id'],
                (string) ($this->purchases[$firstItem['purchase_id']]->package_code ?? ''),
                0,
                count($items),
                '0.0000',
                $ledgerAmount
            );
            foreach ($items as $item) {
                $row = $item['row'];
                $blocked[] = [
                    'source_purchase_id' => $item['purchase_id'] > 0 ? $item['purchase_id'] : null,
                    'source_member_id' => (string) ($this->purchases[$item['purchase_id']]->member_id ?? ''),
                    'recipient_member_id' => (string) $row->member_id,
                    'business_date' => $item['business_date'],
                    'reference' => $item['reference'],
                    'existing_wallet_ledger_amount' => bcadd((string) $row->amount, '0', 4),
                    'credit_reconciliation' => $classification,
                    'exclusion_category' => $exclusion['category'],
                    'reason' => $exclusion['reason'],
                ];
                $summary['orphaned_wallet_ledger_rows']++;
            }
        }
    }

    /**
     * @return array{category: string, reason: string}
     */
    private function excludedEvidenceContext(
        int $purchaseId,
        string $recipientId,
        ?int $level,
        ?string $businessDate
    ): array {
        $purchase = $this->purchases[$purchaseId] ?? null;
        if ($purchase === null) {
            return ['category' => 'source_purchase_missing', 'reason' => 'Credit evidence references no approved source purchase.'];
        }

        $identity = $this->identityByPurchase[$purchaseId] ?? null;
        if ($identity === null || $identity['blocked_reason'] !== null) {
            return [
                'category' => 'source_package_identity_blocked',
                'reason' => (string) ($identity['blocked_reason'] ?? 'Source package identity was not resolved.'),
            ];
        }

        $entitlement = $this->entitlementByPurchase[$purchaseId] ?? null;
        if ($entitlement === null || $entitlement['kind'] === 'blocked') {
            return [
                'category' => 'source_entitlement_blocked',
                'reason' => (string) ($entitlement['blocked_reason'] ?? 'Source Level Income entitlement was not resolved.'),
            ];
        }
        if ($entitlement['kind'] === 'missing') {
            return [
                'category' => 'source_entitlement_proposed_only',
                'reason' => 'Credit evidence exists for a purchase without an original entitlement; retroactive policy is not original authorization.',
            ];
        }

        $package = $this->packagesById[(int) $purchase->package_id] ?? null;
        if (! isset($this->corrections[$purchaseId])
            && ! (bool) ($package?->level_commission_eligible ?? false)) {
            return [
                'category' => 'source_purchase_policy_blocked',
                'reason' => 'Preserved source package policy does not authorize Level Income.',
            ];
        }

        $firstDate = $entitlement['kind'] === 'original'
            ? $entitlement['first_date']
            : $this->proposedRetroactiveFirstDate($purchase);
        $days = $entitlement['kind'] === 'original'
            ? (int) $entitlement['days']
            : (int) ($identity['chart']['commission_days'] ?? 0);
        if ($businessDate !== null && $firstDate !== null && $days > 0) {
            $first = CarbonImmutable::parse($firstDate, $this->timezone())->startOfDay();
            $last = $first->addDays($days - 1);
            $date = CarbonImmutable::parse($businessDate, $this->timezone())->startOfDay();
            if ($date->lessThan($first) || $date->greaterThan($last)) {
                return [
                    'category' => 'outside_entitlement_window',
                    'reason' => 'Credit evidence falls outside the source purchase entitlement accrual window.',
                ];
            }
        }

        if ($level !== null) {
            $chain = $this->sponsorChain((string) $purchase->member_id);
            $expectedRecipient = collect($chain['recipients'])->first(
                fn (array $row): bool => $row['member_id'] === $recipientId && $row['level'] === $level
            );
            if ($expectedRecipient === null) {
                return [
                    'category' => 'outside_reconstructed_sponsor_chain',
                    'reason' => 'Recipient and level do not match the sponsor chain reconstructed from the available registration sponsor_id.',
                ];
            }
            if ($businessDate === null) {
                return ['category' => 'business_date_unavailable', 'reason' => 'Credit evidence has no verifiable business date.'];
            }

            $eligibility = $this->recipientEligibility($recipientId, $purchase, $businessDate, $level);
            if ($eligibility['status'] === 'ineligible') {
                $reason = (string) $eligibility['reason'];
                $category = str_contains($reason, 'personal activation')
                    ? 'personal_activation_mismatch'
                    : (str_contains($reason, 'fewer unlocked levels')
                        ? 'level_unlock_mismatch'
                        : (str_contains($reason, 'payment was blocked')
                            ? 'payment_control_block'
                            : 'historical_recipient_ineligible'));

                return ['category' => $category, 'reason' => $reason];
            }
            if ($eligibility['status'] === 'blocked') {
                return ['category' => 'historical_eligibility_unverifiable', 'reason' => (string) $eligibility['reason']];
            }
        }

        return [
            'category' => 'eligible_evidence_without_reconstructed_line',
            'reason' => 'Credit evidence is not represented by a reconstructed eligible line; review source data and rule history.',
        ];
    }

    /**
     * @param  array<string, mixed>  $excludedCredits
     */
    private function recordExcludedEvidence(
        array &$excludedCredits,
        string $category,
        int $purchaseId,
        string $packageCode,
        int $accrualRows,
        int $ledgerRows,
        string $accrualAmount,
        string $ledgerAmount
    ): void {
        $excludedCredits['evidence_group_count']++;
        $excludedCredits['package_accrual_row_count'] += $accrualRows;
        $excludedCredits['wallet_ledger_row_count'] += $ledgerRows;
        $excludedCredits['package_accrual_amount'] = bcadd($excludedCredits['package_accrual_amount'], $accrualAmount, 4);
        $excludedCredits['wallet_ledger_credit_amount'] = bcadd($excludedCredits['wallet_ledger_credit_amount'], $ledgerAmount, 4);

        $excludedCredits['by_reason'][$category] ??= [
            'evidence_group_count' => 0,
            'package_accrual_row_count' => 0,
            'wallet_ledger_row_count' => 0,
            'package_accrual_amount' => '0.0000',
            'wallet_ledger_credit_amount' => '0.0000',
            'source_purchase_ids' => [],
        ];
        $reason =& $excludedCredits['by_reason'][$category];
        $reason['evidence_group_count']++;
        $reason['package_accrual_row_count'] += $accrualRows;
        $reason['wallet_ledger_row_count'] += $ledgerRows;
        $reason['package_accrual_amount'] = bcadd($reason['package_accrual_amount'], $accrualAmount, 4);
        $reason['wallet_ledger_credit_amount'] = bcadd($reason['wallet_ledger_credit_amount'], $ledgerAmount, 4);
        $reason['source_purchase_ids'][$purchaseId] = true;
        unset($reason);

        $excludedCredits['by_source_purchase'][$purchaseId] ??= [
            'source_purchase_id' => $purchaseId,
            'package_code' => $packageCode,
            'package_identity' => $this->identityByPurchase[$purchaseId]['identity'] ?? 'unknown',
            'evidence_group_count' => 0,
            'package_accrual_row_count' => 0,
            'wallet_ledger_row_count' => 0,
            'package_accrual_amount' => '0.0000',
            'wallet_ledger_credit_amount' => '0.0000',
            'categories' => [],
        ];
        $source =& $excludedCredits['by_source_purchase'][$purchaseId];
        $source['evidence_group_count']++;
        $source['package_accrual_row_count'] += $accrualRows;
        $source['wallet_ledger_row_count'] += $ledgerRows;
        $source['package_accrual_amount'] = bcadd($source['package_accrual_amount'], $accrualAmount, 4);
        $source['wallet_ledger_credit_amount'] = bcadd($source['wallet_ledger_credit_amount'], $ledgerAmount, 4);
        $source['categories'][$category] = true;
        unset($source);
    }

    private function emptyExcludedCreditSummary(): array
    {
        return [
            'evidence_group_count' => 0,
            'package_accrual_row_count' => 0,
            'wallet_ledger_row_count' => 0,
            'package_accrual_amount' => '0.0000',
            'wallet_ledger_credit_amount' => '0.0000',
            'eligible_line_matched_amount' => '0.0000',
            'matched_credit_outside_eligible_lines_amount' => '0.0000',
            'by_reason' => [],
            'by_source_purchase' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $blocked
     * @return array<string, array{record_count: int, source_purchase_ids: list<int>, recipient_member_ids: list<string>}>
     */
    private function blockedReasonSummary(array $blocked): array
    {
        $summary = [];
        foreach ($blocked as $row) {
            $reason = (string) ($row['reason'] ?? 'Unspecified blocked record.');
            $summary[$reason] ??= [
                'record_count' => 0,
                'source_purchase_ids' => [],
                'recipient_member_ids' => [],
            ];
            $summary[$reason]['record_count']++;
            if (isset($row['source_purchase_id'])) {
                $summary[$reason]['source_purchase_ids'][(int) $row['source_purchase_id']] = true;
            }
            if (isset($row['recipient_member_id'])) {
                $summary[$reason]['recipient_member_ids'][(string) $row['recipient_member_id']] = true;
            }
        }
        foreach ($summary as &$row) {
            $row['source_purchase_ids'] = array_values(array_map('intval', array_keys($row['source_purchase_ids'])));
            $row['recipient_member_ids'] = array_values(array_map('strval', array_keys($row['recipient_member_ids'])));
        }
        unset($row);

        return $summary;
    }

    private function indexLegacyRows(): void
    {
        foreach ($this->legacyTransactions as $row) {
            $date = $row->business_date?->toDateString() ?? $row->created_at?->toDateString();
            if ($date === null) {
                continue;
            }
            $key = $this->legacyCandidateKey(
                (string) $row->from_member_id,
                (string) $row->member_id,
                (int) $row->level,
                $date
            );
            $this->legacyByCandidateLine[$key][] = $row;
        }

        if ($this->legacyTransactions !== [] && Schema::hasTable('wallet_ledger_entries')) {
            foreach (array_chunk(array_values(array_unique(array_map(
                fn ($row): string => (string) $row->reference,
                $this->legacyTransactions
            ))), 500) as $references) {
                DB::table('wallet_ledger_entries')
                    ->whereIn('reference', $references)
                    ->orderBy('id')
                    ->get()
                    ->each(function ($row): void {
                        $this->legacyLedgerByReference[(string) $row->reference][] = $row;
                    });
            }
        }
    }

    private function legacyCandidateKey(string $sourceMemberId, string $recipientId, int $level, string $date): string
    {
        return $sourceMemberId.'|'.$recipientId.'|'.$level.'|'.$date;
    }

    private function lineKey(int $purchaseId, string $memberId, int $level, string $date): string
    {
        return $purchaseId.'|'.$memberId.'|'.$level.'|'.$date;
    }

    private function ledgerLineKey(int $purchaseId, string $memberId, string $date): string
    {
        return $purchaseId.'|'.$memberId.'|'.$date;
    }

    /**
     * @return array{purchase_id: int, member_id: string, business_date: string}|null
     */
    private function packageLevelLineFromReference(string $reference): ?array
    {
        if (! preg_match('/^PLVL-(?:(?:REM|PREM)-)?(\d+)-(.+)-(\d{4}-\d{2}-\d{2}|\d{8})$/', $reference, $matches)) {
            return null;
        }

        $rawDate = $matches[3];
        $businessDate = str_contains($rawDate, '-')
            ? $rawDate
            : substr($rawDate, 0, 4).'-'.substr($rawDate, 4, 2).'-'.substr($rawDate, 6, 2);
        [$year, $month, $day] = array_map('intval', explode('-', $businessDate));
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return [
            'purchase_id' => (int) $matches[1],
            'member_id' => $matches[2],
            'business_date' => $businessDate,
        ];
    }

    private function addMemberTotal(array &$totals, string $memberId, array $line): void
    {
        $totals[$memberId] ??= [
            'member_id' => $memberId,
            'member_name' => (string) ($this->members[$memberId]->member_name ?? ''),
            'originally_authorized_unpaid' => '0.0000',
            'retroactive_policy_unpaid' => '0.0000',
            'already_credited' => '0.0000',
            'line_count' => 0,
        ];
        $key = $line['entitlement_class'] === 'originally_authorized'
            ? 'originally_authorized_unpaid'
            : 'retroactive_policy_unpaid';
        $totals[$memberId][$key] = bcadd($totals[$memberId][$key], $line['unpaid_difference'], 4);
        $totals[$memberId]['already_credited'] = bcadd($totals[$memberId]['already_credited'], $line['already_credited'], 4);
        $totals[$memberId]['line_count']++;
    }

    private function addBusinessDateTotal(array &$totals, string $businessDate, array $line): void
    {
        $totals[$businessDate] ??= [
            'business_date' => $businessDate,
            'originally_authorized_unpaid' => '0.0000',
            'retroactive_policy_unpaid' => '0.0000',
            'already_credited' => '0.0000',
            'line_count' => 0,
        ];
        $key = $line['entitlement_class'] === 'originally_authorized'
            ? 'originally_authorized_unpaid'
            : 'retroactive_policy_unpaid';
        $totals[$businessDate][$key] = bcadd($totals[$businessDate][$key], $line['unpaid_difference'], 4);
        $totals[$businessDate]['already_credited'] = bcadd(
            $totals[$businessDate]['already_credited'],
            $line['already_credited'],
            4
        );
        $totals[$businessDate]['line_count']++;
    }

    private function emptyPackageTotal(string $identity, string $code): array
    {
        return [
            'package_identity' => $identity,
            'package_code' => $code,
            'expected_eligible' => '0.0000',
            'already_credited' => '0.0000',
            'unpaid_difference' => '0.0000',
            'originally_authorized_unpaid' => '0.0000',
            'retroactive_policy_unpaid' => '0.0000',
            'remaining_future_maximum_pool' => '0.0000',
        ];
    }

    /**
     * @param  array{kind: string, pool: ?string, days: ?int}  $entitlement
     * @param  array{commission_pool: string, commission_days: int}|null  $chart
     */
    private function entitlementChartComparison(array $entitlement, ?array $chart): string
    {
        if (($entitlement['recovery_class'] ?? null) === 'retroactive_policy') {
            return 'retroactive_policy_overlay';
        }
        if ($entitlement['kind'] !== 'original' || $chart === null) {
            return 'not_comparable';
        }

        if (bccomp((string) $entitlement['pool'], (string) $chart['commission_pool'], 4) !== 0
            || (int) $entitlement['days'] !== (int) $chart['commission_days']) {
            return 'original_snapshot_differs_from_current_chart_preserve_and_review';
        }

        return 'matches_current_chart';
    }

    private function approvalDate(PackagePurchase $purchase): ?CarbonImmutable
    {
        if ($purchase->reviewed_at === null) {
            return null;
        }

        return CarbonImmutable::parse($purchase->reviewed_at)
            ->timezone($this->timezone())
            ->startOfDay();
    }

    private function scheduleInstant(string $businessDate): CarbonImmutable
    {
        $today = CarbonImmutable::now($this->timezone())->toDateString();
        if ($businessDate === $today) {
            return CarbonImmutable::now($this->timezone());
        }

        $time = (string) config('deltasupport.package_income.schedule_time', '00:10');
        if (! preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $time)) {
            throw new RuntimeException('Configured financial schedule time is invalid; historical eligibility cannot be established.');
        }

        return CarbonImmutable::parse($businessDate.' '.$time, $this->timezone());
    }

    private function databaseAsOfCut(string $businessDate): string
    {
        return CarbonImmutable::parse($businessDate, $this->timezone())
            ->endOfDay()
            ->timezone((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function timezone(): string
    {
        return (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
    }

    private function sumAccruedAmounts(): string
    {
        $total = '0.0000';
        foreach ($this->accrualsByLine as $rows) {
            foreach ($rows as $row) {
                if ($row->status === 'accrued') {
                    $total = bcadd($total, (string) $row->amount, 4);
                }
            }
        }

        return $total;
    }

    private function sumLedgerCredits(): string
    {
        $total = '0.0000';
        foreach ($this->ledgerByReference as $rows) {
            foreach ($rows as $row) {
                if ($row->wallet === 'working' && $row->direction === 'credit') {
                    $total = bcadd($total, (string) $row->amount, 4);
                }
            }
        }

        return $total;
    }

    private function sumLegacyAmounts(): string
    {
        $total = '0.0000';
        foreach ($this->legacyTransactions as $row) {
            $total = bcadd($total, (string) $row->income_amount, 4);
        }

        return $total;
    }

    private function sumLegacyLedgerCredits(): string
    {
        $total = '0.0000';
        foreach ($this->legacyLedgerByReference as $rows) {
            foreach ($rows as $row) {
                if ($row->wallet === 'working' && $row->direction === 'credit') {
                    $total = bcadd($total, (string) $row->amount, 4);
                }
            }
        }

        return $total;
    }

    private function accrualCount(): int
    {
        return array_sum(array_map('count', $this->accrualsByLine));
    }

    private function ledgerCount(): int
    {
        return array_sum(array_map('count', $this->ledgerByReference));
    }

    private function unmatchedLegacyTransactions(): int
    {
        $unmatched = 0;
        foreach ($this->legacyTransactions as $row) {
            $credits = array_filter(
                $this->legacyLedgerByReference[(string) $row->reference] ?? [],
                fn ($ledger): bool => $ledger->wallet === 'working'
                    && $ledger->direction === 'credit'
                    && bccomp((string) $ledger->amount, (string) $row->income_amount, 4) === 0
            );
            if ($credits === []) {
                $unmatched++;
            }
        }

        return $unmatched;
    }
}
