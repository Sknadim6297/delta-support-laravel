<?php

namespace App\Services;

use App\Support\WalletLedgerDirection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only inspection of posted ROI and level-commission days.
 * Never writes wallets, accruals, controls, or ledger rows.
 *
 * ROI day-ledger stats include historical `roi` credits and unified `working`
 * (and legacy `wallet`) credits with PROI references. Wallet-versus-ledger
 * gaps are explained from consolidation rows, first-ledger opening balances,
 * and full ledger nets; residual gaps stay unexplained.
 *
 * Ledger balance net: credit +, debit/reversal −. Non-moving hold/release
 * (opening_balance == closing_balance) contribute 0. Inconsistent or
 * unexpected directions are flagged in evidence, not silently treated as debits.
 */
class PostedFinancialCycleAudit
{
    /** @var list<string> */
    private const WORKING_LEDGER_WALLETS = ['working', SpendableWallet::WALLET];

    /** @var list<string> */
    private const ROI_LEDGER_WALLETS = ['roi', 'working', SpendableWallet::WALLET];

    /**
     * @param  list<string>  $businessDates
     * @return array{
     *   database: string,
     *   dates: list<array<string, mixed>>,
     *   rates: list<array{level: int, percentage: string, is_active: int, expected: string, matches: bool}>,
     *   package_income: array{DST-ROI-002: array<string, mixed>|null, DST-TOUR-003: mixed},
     *   unique_indexes: array{roi: bool, level: bool, ledger_reference: bool, ledger_idempotency: bool},
     *   premium_recovery: array<string, mixed>
     * }
     */
    public function inspect(array $businessDates): array
    {
        foreach ($businessDates as $date) {
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new RuntimeException('Business dates must be YYYY-MM-DD. No change was made.');
            }
        }

        foreach (['package_roi_accruals', 'package_level_accruals', 'wallet_ledger_entries', 'package_income_runs', 'commission_plan_levels'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException($table.' is missing. No change was made.');
            }
        }

        $dates = [];
        foreach ($businessDates as $date) {
            $dates[] = $this->inspectDate($date);
        }

        return [
            'database' => (string) DB::connection()->getDatabaseName(),
            'dates' => $dates,
            'rates' => $this->rates(),
            'package_income' => [
                'DST-ROI-002' => config('deltasupport.package_income.packages.DST-ROI-002'),
                'DST-TOUR-003' => config('deltasupport.package_income.packages.DST-TOUR-003'),
            ],
            'unique_indexes' => [
                'roi' => $this->hasUniqueIndex('package_roi_accruals', 'package_roi_purchase_date_unique'),
                'level' => $this->hasUniqueIndex('package_level_accruals', 'package_level_purchase_member_date_type_unique'),
                'ledger_reference' => $this->hasUniqueIndex('wallet_ledger_entries', 'wallet_ledger_entries_reference_unique'),
                'ledger_idempotency' => $this->hasUniqueIndex('wallet_ledger_entries', 'wallet_ledger_entries_idempotency_key_unique'),
            ],
            'premium_recovery' => $this->premiumRecovery(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectDate(string $date): array
    {
        $ymd = str_replace('-', '', $date);
        $runs = DB::table('package_income_runs')
            ->whereDate('business_date', $date)
            ->orderBy('id')
            ->get(['id', 'status', 'credited_roi', 'credited_commissions', 'message', 'created_at']);

        $roi = DB::table('package_roi_accruals')->whereDate('business_date', $date);
        $level = DB::table('package_level_accruals')->whereDate('business_date', $date);

        $roiColumns = ['reference', 'amount', 'status', 'member_id', 'package_purchase_id'];
        if (Schema::hasColumn('package_roi_accruals', 'credited_wallet')) {
            $roiColumns[] = 'credited_wallet';
        }
        $roiRows = (clone $roi)->get($roiColumns);
        $levelRows = (clone $level)->get(['reference', 'amount', 'status', 'member_id', 'package_purchase_id', 'level', 'rate_percentage']);

        $roiMissingLedger = $roiRows
            ->where('status', 'accrued')
            ->filter(fn ($row): bool => ! DB::table('wallet_ledger_entries')->where('reference', $row->reference)->exists())
            ->values()
            ->all();
        $levelMissingLedger = $levelRows
            ->where('status', 'accrued')
            ->filter(fn ($row): bool => ! DB::table('wallet_ledger_entries')->where('reference', $row->reference)->exists())
            ->values()
            ->all();

        $dupRoi = DB::table('package_roi_accruals')
            ->select('package_purchase_id', DB::raw('COUNT(*) as c'))
            ->whereDate('business_date', $date)
            ->groupBy('package_purchase_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        $duplicateLevelColumns = ['package_purchase_id', 'member_id'];
        if (Schema::hasColumn('package_level_accruals', 'accrual_type')) {
            $duplicateLevelColumns[] = 'accrual_type';
        }
        $dupLevel = DB::table('package_level_accruals')
            ->select([...$duplicateLevelColumns, DB::raw('COUNT(*) as c')])
            ->whereDate('business_date', $date)
            ->groupBy(...$duplicateLevelColumns)
            ->havingRaw('COUNT(*) > 1')
            ->get();
        $dupLedger = DB::table('wallet_ledger_entries')
            ->select('reference', DB::raw('COUNT(*) as c'))
            ->where('reference', 'like', '%-'.$ymd)
            ->groupBy('reference')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $ledgerRoiRows = DB::table('wallet_ledger_entries')
            ->where('direction', 'credit')
            ->where('reference', 'like', 'PROI-%-'.$ymd)
            ->whereIn('wallet', self::ROI_LEDGER_WALLETS)
            ->get(['wallet', 'amount']);
        $ledgerRoiByWallet = $this->sumByWallet($ledgerRoiRows);
        $ledgerRoiAmount = $this->sumCollectionAmounts($ledgerRoiRows);

        $ledgerLevelRows = DB::table('wallet_ledger_entries')
            ->where('direction', 'credit')
            ->where('reference', 'like', 'PLVL-%-'.$ymd)
            ->whereIn('wallet', self::WORKING_LEDGER_WALLETS)
            ->get(['wallet', 'amount']);
        $ledgerLevelByWallet = $this->sumByWallet($ledgerLevelRows);
        $ledgerLevelAmount = $this->sumCollectionAmounts($ledgerLevelRows);

        $roiAdjustments = collect();
        $roiAdjustmentMissingLedger = [];
        if (Schema::hasTable('package_roi_day_adjustments')) {
            $roiAdjustments = DB::table('package_roi_day_adjustments')
                ->whereDate('business_date', $date)
                ->get(['id', 'reference', 'adjustment_amount', 'status', 'member_id', 'package_purchase_id']);
            $roiAdjustmentMissingLedger = $roiAdjustments
                ->where('status', 'accrued')
                ->filter(fn ($row): bool => ! DB::table('wallet_ledger_entries')->where('reference', $row->reference)->exists())
                ->values()
                ->all();
        }
        $roiAdjustmentAmount = '0.0000';
        foreach ($roiAdjustments as $adjustment) {
            $roiAdjustmentAmount = bcadd($roiAdjustmentAmount, (string) $adjustment->adjustment_amount, 4);
        }

        $memberIds = $roiRows->pluck('member_id')
            ->merge($levelRows->pluck('member_id'))
            ->merge($roiAdjustments->pluck('member_id'))
            ->unique()
            ->values()
            ->all();

        $explained = [];
        $unexplained = [];
        foreach ($memberIds as $memberId) {
            $row = $this->reconcileMemberWallets((string) $memberId);
            if ($row === null) {
                continue;
            }
            if ($row['explained']) {
                $explained[] = $row;
            } else {
                $unexplained[] = $row;
            }
        }

        return [
            'business_date' => $date,
            'runs' => $runs->map(fn ($run): array => (array) $run)->all(),
            'roi' => [
                'rows' => $roiRows->count(),
                'accrued' => $roiRows->where('status', 'accrued')->count(),
                'calculated' => $roiRows->where('status', 'calculated')->count(),
                'amount' => $this->sumAmounts($roiRows),
                'adjustment_rows' => $roiAdjustments->count(),
                'adjustment_amount' => $roiAdjustmentAmount,
                'effective_amount' => bcadd($this->sumAmounts($roiRows), $roiAdjustmentAmount, 4),
                'ledger_rows' => $ledgerRoiRows->count(),
                'ledger_amount' => $ledgerRoiAmount,
                'ledger_by_wallet' => $ledgerRoiByWallet,
                'credited_wallet_breakdown' => $this->creditedWalletBreakdown($roiRows),
                'missing_ledger' => count($roiMissingLedger),
                'missing_adjustment_ledger' => count($roiAdjustmentMissingLedger),
                'duplicate_keys' => $dupRoi->count(),
            ],
            'commissions' => [
                'rows' => $levelRows->count(),
                'accrued' => $levelRows->where('status', 'accrued')->count(),
                'calculated' => $levelRows->where('status', 'calculated')->count(),
                'amount' => $this->sumAmounts($levelRows),
                'ledger_rows' => $ledgerLevelRows->count(),
                'ledger_amount' => $ledgerLevelAmount,
                'ledger_by_wallet' => $ledgerLevelByWallet,
                'missing_ledger' => count($levelMissingLedger),
                'duplicate_keys' => $dupLevel->count(),
            ],
            'duplicate_ledger_references' => $dupLedger->count(),
            'wallet_variances_explained' => $explained,
            'wallet_variances_unexplained' => $unexplained,
            // Backward-compatible alias: only genuine residuals fail the day.
            'wallet_variances' => $unexplained,
            'ok' => $roiMissingLedger === []
                && $roiAdjustmentMissingLedger === []
                && $levelMissingLedger === []
                && $dupRoi->isEmpty()
                && $dupLevel->isEmpty()
                && $dupLedger->isEmpty()
                && $unexplained === []
                && $roiRows->where('status', 'calculated')->isEmpty()
                && $levelRows->where('status', 'calculated')->isEmpty(),
        ];
    }

    /**
     * Match every PLVL-PREM recovery accrual to its exact ledger credit.
     *
     * @return array<string, mixed>
     */
    private function premiumRecovery(): array
    {
        $accruals = DB::table('package_level_accruals')
            ->where('reference', 'like', 'PLVL-PREM-%')
            ->orderBy('id')
            ->get(['id', 'reference', 'amount', 'status', 'member_id', 'package_purchase_id', 'business_date']);

        $missing = [];
        $mismatches = [];
        $ledgerAmount = '0.0000';
        $ledgerRows = 0;

        foreach ($accruals as $accrual) {
            $entries = DB::table('wallet_ledger_entries')
                ->where('reference', $accrual->reference)
                ->get(['id', 'member_id', 'wallet', 'direction', 'amount']);

            if ($entries->isEmpty()) {
                if ($accrual->status === 'accrued') {
                    $missing[] = [
                        'reference' => (string) $accrual->reference,
                        'member_id' => (string) $accrual->member_id,
                        'amount' => bcadd((string) $accrual->amount, '0', 4),
                        'business_date' => (string) $accrual->business_date,
                    ];
                }

                continue;
            }

            $ledgerRows += $entries->count();
            foreach ($entries as $entry) {
                $ledgerAmount = bcadd($ledgerAmount, (string) $entry->amount, 4);
                $entryAmount = bcadd((string) $entry->amount, '0', 4);
                $accrualAmount = bcadd((string) $accrual->amount, '0', 4);
                $problems = [];
                if ($entry->direction !== 'credit') {
                    $problems[] = 'direction';
                }
                if (! in_array((string) $entry->wallet, self::WORKING_LEDGER_WALLETS, true)) {
                    $problems[] = 'wallet';
                }
                if ((string) $entry->member_id !== (string) $accrual->member_id) {
                    $problems[] = 'member_id';
                }
                if (bccomp($entryAmount, $accrualAmount, 4) !== 0) {
                    $problems[] = 'amount';
                }
                if ($problems !== []) {
                    $mismatches[] = [
                        'reference' => (string) $accrual->reference,
                        'accrual_amount' => $accrualAmount,
                        'ledger_amount' => $entryAmount,
                        'ledger_id' => (int) $entry->id,
                        'problems' => $problems,
                    ];
                }
            }
        }

        return [
            'accrual_rows' => $accruals->count(),
            'accrued_rows' => $accruals->where('status', 'accrued')->count(),
            'accrual_amount' => $this->sumAmounts($accruals),
            'ledger_rows' => $ledgerRows,
            'ledger_amount' => $ledgerAmount,
            'missing_ledger' => $missing,
            'amount_mismatches' => $mismatches,
            'ok' => $missing === [] && $mismatches === []
                && $accruals->where('status', 'accrued')->count() === $ledgerRows
                && bccomp($this->sumAmounts($accruals->where('status', 'accrued')), $ledgerAmount, 4) === 0,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reconcileMemberWallets(string $memberId): ?array
    {
        $member = DB::table('members')->where('member_id', $memberId)->first();
        if ($member === null) {
            return null;
        }

        $roiWallet = bcadd((string) $member->roi_wallet_amount, '0', 4);
        $workingWallet = bcadd((string) $member->working_wallet_amount, '0', 4);

        $consolidation = null;
        if (Schema::hasTable('wallet_consolidations')) {
            $row = DB::table('wallet_consolidations')->where('member_id', $memberId)->first();
            if ($row !== null) {
                $consolidation = [
                    'id' => (int) $row->id,
                    'working_before' => bcadd((string) $row->working_before, '0', 4),
                    'roi_before' => bcadd((string) $row->roi_before, '0', 4),
                    'unified_after' => bcadd((string) $row->unified_after, '0', 4),
                    'created_at' => (string) $row->created_at,
                ];
            }
        }

        $consolidateLedgerId = DB::table('wallet_ledger_entries')
            ->where('member_id', $memberId)
            ->where('idempotency_key', 'consolidate:'.$memberId)
            ->value('id');

        $roiEffect = $consolidation !== null
            ? $this->ledgerBalanceEffectAfter($memberId, ['roi'], $consolidateLedgerId, $consolidation['created_at'])
            : $this->ledgerBalanceEffect($memberId, ['roi']);
        $workingEffect = $consolidation !== null
            ? $this->ledgerBalanceEffectAfter($memberId, self::WORKING_LEDGER_WALLETS, $consolidateLedgerId, $consolidation['created_at'])
            : $this->ledgerBalanceEffect($memberId, self::WORKING_LEDGER_WALLETS);
        $fullRoiEffect = $this->ledgerBalanceEffect($memberId, ['roi']);
        $fullWorkingEffect = $this->ledgerBalanceEffect($memberId, self::WORKING_LEDGER_WALLETS);
        $anomalies = array_values(array_merge($roiEffect['anomalies'], $workingEffect['anomalies']));

        if ($consolidation !== null) {
            $roiNet = $roiEffect['net'];
            $workingNet = $workingEffect['net'];
            $expectedRoi = $roiNet;
            $expectedWorking = bcadd($consolidation['unified_after'], $workingNet, 4);
            $openingRoi = '0.0000';
            $openingWorking = $consolidation['working_before'];
            $explanation = ['wallet_consolidation', 'post_consolidation_ledger'];
        } else {
            $openingRoi = $this->firstOpeningBalance($memberId, ['roi']);
            $openingWorking = $this->firstOpeningBalance($memberId, self::WORKING_LEDGER_WALLETS);
            $roiNet = $roiEffect['net'];
            $workingNet = $workingEffect['net'];
            $expectedRoi = bcadd($openingRoi, $roiNet, 4);
            $expectedWorking = bcadd($openingWorking, $workingNet, 4);
            $explanation = [];
            if (bccomp($openingRoi, '0', 4) !== 0 || bccomp($openingWorking, '0', 4) !== 0) {
                $explanation[] = 'ledger_opening_balance';
            }
            if ($explanation === []) {
                $explanation[] = 'ledger_net';
            }
        }

        $roiResidual = bcsub($roiWallet, $expectedRoi, 4);
        $workingResidual = bcsub($workingWallet, $expectedWorking, 4);
        $residualClear = bccomp($roiResidual, '0', 4) === 0 && bccomp($workingResidual, '0', 4) === 0;
        $explained = $residualClear && $anomalies === [];

        $rawRoiGap = bcsub($roiWallet, $fullRoiEffect['net'], 4);
        $rawWorkingGap = bcsub($workingWallet, $fullWorkingEffect['net'], 4);
        $naiveMismatch = bccomp($rawRoiGap, '0', 4) !== 0 || bccomp($rawWorkingGap, '0', 4) !== 0;

        if ($explained && ! $naiveMismatch) {
            return null;
        }

        $transfers = $this->transferEvidence($memberId);
        $failureReasons = [];
        if (! $residualClear) {
            $failureReasons[] = 'unexplained_residual';
        }
        if ($anomalies !== []) {
            $failureReasons[] = 'ledger_direction_anomaly';
        }

        return [
            'member_id' => $memberId,
            'roi_wallet' => $roiWallet,
            'roi_ledger' => $fullRoiEffect['net'],
            'roi_expected' => $expectedRoi,
            'roi_residual' => $roiResidual,
            'working_wallet' => $workingWallet,
            'working_ledger' => $fullWorkingEffect['net'],
            'working_expected' => $expectedWorking,
            'working_residual' => $workingResidual,
            'explained' => $explained,
            'explanation' => $explained ? $explanation : ($failureReasons !== [] ? $failureReasons : ['unexplained_residual']),
            'evidence' => [
                'consolidation' => $consolidation,
                'opening_balance_roi' => $openingRoi,
                'opening_balance_working' => $openingWorking,
                'post_cutoff_roi_ledger_net' => $consolidation !== null ? $roiNet : null,
                'post_cutoff_working_ledger_net' => $consolidation !== null ? $workingNet : null,
                'raw_roi_gap_without_adjustments' => $rawRoiGap,
                'raw_working_gap_without_adjustments' => $rawWorkingGap,
                'transfers' => $transfers,
                'ledger_direction_anomalies' => $anomalies,
            ],
        ];
    }

    /**
     * @param  list<string>  $wallets
     */
    private function ledgerNet(string $memberId, array $wallets): string
    {
        return $this->ledgerBalanceEffect($memberId, $wallets)['net'];
    }

    /**
     * @param  list<string>  $wallets
     */
    private function ledgerNetAfter(string $memberId, array $wallets, mixed $afterId, string $createdAt): string
    {
        return $this->ledgerBalanceEffectAfter($memberId, $wallets, $afterId, $createdAt)['net'];
    }

    /**
     * @param  list<string>  $wallets
     * @return array{net: string, anomalies: list<array<string, mixed>>}
     */
    private function ledgerBalanceEffect(string $memberId, array $wallets): array
    {
        return $this->sumLedgerBalanceEffect(
            DB::table('wallet_ledger_entries')
                ->where('member_id', $memberId)
                ->whereIn('wallet', $wallets)
                ->orderBy('id')
                ->get(['id', 'direction', 'amount', 'opening_balance', 'closing_balance', 'reference', 'wallet'])
        );
    }

    /**
     * @param  list<string>  $wallets
     * @return array{net: string, anomalies: list<array<string, mixed>>}
     */
    private function ledgerBalanceEffectAfter(
        string $memberId,
        array $wallets,
        mixed $afterId,
        string $createdAt
    ): array {
        $query = DB::table('wallet_ledger_entries')
            ->where('member_id', $memberId)
            ->whereIn('wallet', $wallets);

        if ($afterId !== null) {
            $query->where('id', '>', (int) $afterId);
        } else {
            $query->where('created_at', '>', $createdAt);
        }

        return $this->sumLedgerBalanceEffect(
            $query->orderBy('id')->get(['id', 'direction', 'amount', 'opening_balance', 'closing_balance', 'reference', 'wallet'])
        );
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return array{net: string, anomalies: list<array<string, mixed>>}
     */
    private function sumLedgerBalanceEffect($rows): array
    {
        $net = '0.0000';
        $anomalies = [];
        foreach ($rows as $row) {
            $net = bcadd($net, $this->directionBalanceContribution($row, $anomalies), 4);
        }

        return ['net' => $net, 'anomalies' => $anomalies];
    }

    /**
     * @param  list<array<string, mixed>>  $anomalies
     */
    private function directionBalanceContribution(object $row, array &$anomalies): string
    {
        $amount = bcadd((string) $row->amount, '0', 4);
        $direction = (string) $row->direction;
        $opening = $row->opening_balance;
        $closing = $row->closing_balance;
        $hasBalances = $opening !== null && $closing !== null;
        $delta = $hasBalances ? bcsub((string) $closing, (string) $opening, 4) : null;
        $moved = $delta !== null && bccomp($delta, '0', 4) !== 0;

        $base = [
            'ledger_id' => (int) $row->id,
            'direction' => $direction,
            'wallet' => (string) $row->wallet,
            'amount' => $amount,
            'reference' => (string) $row->reference,
            'opening_balance' => $hasBalances ? bcadd((string) $opening, '0', 4) : null,
            'closing_balance' => $hasBalances ? bcadd((string) $closing, '0', 4) : null,
        ];

        return match ($direction) {
            WalletLedgerDirection::CREDIT => $this->signedContribution(
                $amount,
                $delta,
                $amount,
                $anomalies,
                $base,
                'inconsistent_credit_balances'
            ),
            WalletLedgerDirection::DEBIT, WalletLedgerDirection::REVERSAL => $this->signedContribution(
                bcmul($amount, '-1', 4),
                $delta,
                bcmul($amount, '-1', 4),
                $anomalies,
                $base,
                'inconsistent_debit_balances'
            ),
            WalletLedgerDirection::HOLD, WalletLedgerDirection::RELEASE => $this->holdReleaseContribution(
                $moved,
                $delta,
                $anomalies,
                $base
            ),
            WalletLedgerDirection::ADJUSTMENT => $this->adjustmentContribution($amount, $delta, $anomalies, $base),
            default => $this->unexpectedDirectionContribution($delta, $anomalies, $base),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $anomalies
     * @param  array<string, mixed>  $base
     */
    private function signedContribution(
        string $expectedDelta,
        ?string $recordedDelta,
        string $fallback,
        array &$anomalies,
        array $base,
        string $problem
    ): string {
        if ($recordedDelta !== null && bccomp($recordedDelta, $expectedDelta, 4) !== 0) {
            $anomalies[] = $base + [
                'problem' => $problem,
                'expected_balance_delta' => $expectedDelta,
                'recorded_balance_delta' => $recordedDelta,
            ];

            return $recordedDelta;
        }

        return $fallback;
    }

    /**
     * @param  list<array<string, mixed>>  $anomalies
     * @param  array<string, mixed>  $base
     */
    private function holdReleaseContribution(
        bool $moved,
        ?string $delta,
        array &$anomalies,
        array $base
    ): string {
        if (! $moved) {
            return '0.0000';
        }

        $anomalies[] = $base + [
            'problem' => 'hold_release_changed_balance',
            'recorded_balance_delta' => $delta,
        ];

        return $delta ?? '0.0000';
    }

    /**
     * @param  list<array<string, mixed>>  $anomalies
     * @param  array<string, mixed>  $base
     */
    private function adjustmentContribution(
        string $amount,
        ?string $delta,
        array &$anomalies,
        array $base
    ): string {
        if ($delta !== null) {
            return $delta;
        }

        $anomalies[] = $base + [
            'problem' => 'adjustment_missing_balances',
            'note' => 'Adjustment rows without opening/closing balances are not assumed to move the wallet.',
        ];

        return '0.0000';
    }

    /**
     * @param  list<array<string, mixed>>  $anomalies
     * @param  array<string, mixed>  $base
     */
    private function unexpectedDirectionContribution(
        ?string $delta,
        array &$anomalies,
        array $base
    ): string {
        $anomalies[] = $base + [
            'problem' => 'unexpected_direction',
            'recorded_balance_delta' => $delta,
        ];

        return $delta ?? '0.0000';
    }

    /**
     * @param  list<string>  $wallets
     */
    private function firstOpeningBalance(string $memberId, array $wallets): string
    {
        $opening = DB::table('wallet_ledger_entries')
            ->where('member_id', $memberId)
            ->whereIn('wallet', $wallets)
            ->orderBy('id')
            ->value('opening_balance');

        if ($opening === null) {
            return '0.0000';
        }

        return bcadd((string) $opening, '0', 4);
    }

    /**
     * @return array<string, mixed>
     */
    private function transferEvidence(string $memberId): array
    {
        if (! Schema::hasTable('member_transfers')) {
            return [
                'available' => false,
                'sent_count' => 0,
                'received_count' => 0,
                'sent_amount' => '0.0000',
                'sent_fees' => '0.0000',
                'received_amount' => '0.0000',
            ];
        }

        $sent = DB::table('member_transfers')->where('sender_member_id', $memberId);
        $received = DB::table('member_transfers')->where('receiver_member_id', $memberId);

        return [
            'available' => true,
            'sent_count' => (clone $sent)->count(),
            'received_count' => (clone $received)->count(),
            'sent_amount' => bcadd((string) ((clone $sent)->sum('amount') ?? '0'), '0', 4),
            'sent_fees' => bcadd((string) ((clone $sent)->sum('fee_amount') ?? '0'), '0', 4),
            'received_amount' => bcadd((string) ((clone $received)->sum('amount') ?? '0'), '0', 4),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return array<string, array{rows: int, amount: string}>
     */
    private function sumByWallet($rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $wallet = (string) $row->wallet;
            if (! isset($out[$wallet])) {
                $out[$wallet] = ['rows' => 0, 'amount' => '0.0000'];
            }
            $out[$wallet]['rows']++;
            $out[$wallet]['amount'] = bcadd($out[$wallet]['amount'], (string) $row->amount, 4);
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return array<string, array{rows: int, amount: string}>
     */
    private function creditedWalletBreakdown($rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $first = $rows->first();
        if (! property_exists($first, 'credited_wallet')) {
            return [];
        }

        $out = [];
        foreach ($rows->where('status', 'accrued') as $row) {
            $wallet = $row->credited_wallet === null || $row->credited_wallet === ''
                ? 'roi_historical_null'
                : (string) $row->credited_wallet;
            if (! isset($out[$wallet])) {
                $out[$wallet] = ['rows' => 0, 'amount' => '0.0000'];
            }
            $out[$wallet]['rows']++;
            $out[$wallet]['amount'] = bcadd($out[$wallet]['amount'], (string) $row->amount, 4);
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     */
    private function sumCollectionAmounts($rows): string
    {
        $total = '0.0000';
        foreach ($rows as $row) {
            $total = bcadd($total, (string) $row->amount, 4);
        }

        return $total;
    }

    /**
     * @return list<array{level: int, percentage: string, is_active: int, expected: string, matches: bool}>
     */
    private function rates(): array
    {
        $rows = DB::table('commission_plan_levels')->orderBy('level')->get();
        $out = [];
        foreach (CommissionPlan::RATE_BY_LEVEL as $level => $expected) {
            $row = $rows->firstWhere('level', $level);
            $percentage = $row ? bcadd((string) $row->percentage, '0', 4) : '';
            $out[] = [
                'level' => $level,
                'percentage' => $percentage,
                'is_active' => $row ? (int) $row->is_active : -1,
                'expected' => $expected,
                'matches' => $row !== null && bccomp($percentage, $expected, 4) === 0 && (int) $row->is_active === 0,
            ];
        }

        return $out;
    }

    private function hasUniqueIndex(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? '') === $name && ($index['unique'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     */
    private function sumAmounts($rows): string
    {
        $total = '0.0000';
        foreach ($rows as $row) {
            $total = bcadd($total, (string) $row->amount, 4);
        }

        return $total;
    }
}
