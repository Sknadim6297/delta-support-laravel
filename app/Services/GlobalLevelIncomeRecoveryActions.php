<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelAccrual;
use App\Models\PackageLevelIncomeEntitlementCorrection;
use App\Models\PackagePurchase;
use App\Models\User;
use App\Support\WalletLedgerDirection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Gated global Level Income entitlement correction and recovery posting.
 */
class GlobalLevelIncomeRecoveryActions
{
    public const ENTITLEMENT_CONFIRM = 'authorize-global-level-income-entitlement-corrections';

    public const POSTING_CONFIRM = 'post-global-level-income-recovery';

    public function __construct(
        private readonly GlobalLevelIncomeRecoveryPreview $preview,
        private readonly FinancialBusinessDateLock $dateLock,
        private readonly SpendableWallet $spendable,
        private readonly WalletLedgerPoster $ledger,
    ) {
    }

    public function entitlementAuthorized(): bool
    {
        return (bool) config('deltasupport.global_level_income_recovery.entitlement_correction_authorized', false);
    }

    public function postingAuthorized(): bool
    {
        return (bool) config('deltasupport.global_level_income_recovery.posting_authorized', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function correctionPreview(string $asOf): array
    {
        $report = $this->preview->preview($asOf);
        $candidates = array_values(array_filter(
            $report['purchases'],
            static fn (array $purchase): bool => $purchase['original_entitlement'] === 'missing'
                && $purchase['original_entitlement_resolution'] !== 'existing_entitlement_correction'
                && $purchase['blocked_reasons'] === []
                && $purchase['proposed_chart_pool'] !== null
                && $purchase['proposed_chart_days'] !== null
                && $purchase['proposed_retroactive_first_accrual_date'] !== null
        ));

        return [
            'mutates' => false,
            'as_of' => $report['as_of'],
            'preview_fingerprint' => $report['preview_fingerprint'],
            'entitlement_correction_authorized' => $this->entitlementAuthorized(),
            'confirm_token' => self::ENTITLEMENT_CONFIRM,
            'candidate_count' => count($candidates),
            'candidates' => array_map(static fn (array $purchase): array => [
                'source_purchase_id' => $purchase['source_purchase_id'],
                'source_member_id' => $purchase['source_member_id'],
                'package_code' => $purchase['package_code'],
                'purchase_price' => $purchase['purchase_price'],
                'commission_pool' => $purchase['proposed_chart_pool'],
                'commission_days' => $purchase['proposed_chart_days'],
                'effective_first_accrual_date' => $purchase['proposed_retroactive_first_accrual_date'],
                'recovery_class' => 'retroactive_policy',
            ], $candidates),
            'blocked_records' => $report['blocked_records'],
            'note' => 'Read-only proposal. Existing snapshots are preserved; overlays use approval date + 9 days and a 400-calendar-day Level Income window.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function postingPreview(string $asOf): array
    {
        $report = $this->preview->preview($asOf);
        $postable = $this->postableLines($report);
        $lines = $postable['lines'];
        $total = '0.0000';
        foreach ($lines as $line) {
            $total = bcadd($total, (string) $line['unpaid_difference'], 4);
        }

        return [
            'mutates' => false,
            'as_of' => $report['as_of'],
            'preview_fingerprint' => $report['preview_fingerprint'],
            'posting_authorized' => $this->postingAuthorized(),
            'confirm_token' => self::POSTING_CONFIRM,
            'candidate_line_count' => count($lines),
            'candidate_amount' => $total,
            'lines' => $lines,
            'retroactive_lines_waiting_for_entitlement_correction' => $postable['retroactive_lines_waiting_for_correction'],
            'blocked_records' => $report['blocked_records'],
            'wallet_reconciliation' => $report['existing_credits'],
            'note' => 'Read-only proposal. Recovery credits only verified unpaid differences; PLVL-REM references distinguish auditable adjustments from normal scheduler accruals.',
        ];
    }

    /**
     * @return array{created_purchase_ids: list<int>, preview_fingerprint: string}
     */
    public function applyEntitlementCorrections(
        User $admin,
        string $asOf,
        string $confirmToken,
        string $previewFingerprint
    ): array {
        $this->assertConfirmation($confirmToken, self::ENTITLEMENT_CONFIRM);
        if (! $this->entitlementAuthorized()) {
            throw new RuntimeException('Global Level Income entitlement correction gate is disabled. No changes were made.');
        }
        $this->assertCorrectionSchema();
        $this->assertFingerprint($previewFingerprint);
        $locks = $this->dateLock->acquireForRecovery([], 'apply global Level Income entitlement corrections');

        try {
            return DB::transaction(function () use ($admin, $asOf, $previewFingerprint): array {
                $report = $this->preview->preview($asOf);
                $this->assertFreshPreview($report, $previewFingerprint);

                $candidates = array_values(array_filter(
                    $report['purchases'],
                    static fn (array $purchase): bool => $purchase['original_entitlement'] === 'missing'
                        && $purchase['original_entitlement_resolution'] !== 'existing_entitlement_correction'
                        && $purchase['blocked_reasons'] === []
                        && $purchase['proposed_chart_pool'] !== null
                        && $purchase['proposed_chart_days'] !== null
                        && $purchase['proposed_retroactive_first_accrual_date'] !== null
                ));
                if ($candidates === []) {
                    return [
                        'created_purchase_ids' => [],
                        'preview_fingerprint' => $previewFingerprint,
                    ];
                }

                $purchaseIds = array_map(static fn (array $row): int => (int) $row['source_purchase_id'], $candidates);
                $purchases = PackagePurchase::query()
                    ->whereIn('id', $purchaseIds)
                    ->where('status', PackagePurchase::APPROVED)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                if ($purchases->count() !== count($purchaseIds)) {
                    throw new RuntimeException('A proposed source purchase changed or is no longer approved. Refresh the preview.');
                }

                $created = [];
                foreach ($candidates as $candidate) {
                    $purchaseId = (int) $candidate['source_purchase_id'];
                    if (PackageLevelIncomeEntitlementCorrection::query()
                        ->where('package_purchase_id', $purchaseId)
                        ->lockForUpdate()
                        ->exists()) {
                        throw new RuntimeException('An entitlement correction was added after the preview. Refresh before retrying.');
                    }

                    $purchase = $purchases->get($purchaseId);
                    if ((string) $purchase->member_id !== (string) $candidate['source_member_id']
                        || (string) $purchase->package_code !== (string) $candidate['package_code']) {
                        throw new RuntimeException('Source purchase identity changed after preview. No corrections were applied.');
                    }

                    $term = Schema::hasTable('package_income_terms')
                        ? PackageIncomeTerm::query()->where('package_purchase_id', $purchaseId)->first()
                        : null;
                    PackageLevelIncomeEntitlementCorrection::query()->create([
                        'package_purchase_id' => $purchaseId,
                        'member_id' => (string) $purchase->member_id,
                        'package_code' => (string) $purchase->package_code,
                        'commission_pool' => bcadd((string) $candidate['proposed_chart_pool'], '0', 4),
                        'commission_days' => (int) $candidate['proposed_chart_days'],
                        'effective_first_accrual_date' => $candidate['proposed_retroactive_first_accrual_date'],
                        'recovery_class' => 'retroactive_policy',
                        'original_term_commission_base' => $term?->commission_base,
                        'original_term_commission_days' => $term !== null
                            && Schema::hasColumn('package_income_terms', 'commission_days')
                            ? $term->commission_days
                            : null,
                        'original_plan_version_id' => $purchase->package_plan_version_id,
                        'idempotency_key' => sprintf(
                            'global-level-income-entitlement:%d:%s:%s:%d',
                            $purchaseId,
                            $candidate['proposed_retroactive_first_accrual_date'],
                            $candidate['proposed_chart_pool'],
                            $candidate['proposed_chart_days']
                        ),
                        'actor' => 'admin:'.$admin->id,
                        'reason' => 'Approved global historical Level Income overlay; immutable purchase snapshots preserved.',
                    ]);
                    $created[] = $purchaseId;
                }

                AdminActivityLog::query()->create([
                    'user_id' => $admin->id,
                    'action' => 'global_level_income_correction',
                    'subject' => 'global_level_income_recovery_v1',
                    'format' => null,
                    'scope' => 'admin',
                    'filters' => [
                        'as_of' => $report['as_of'],
                        'preview_fingerprint' => $previewFingerprint,
                        'created_purchase_ids' => $created,
                        'recovery_class' => 'retroactive_policy',
                    ],
                    'row_count' => count($created),
                ]);

                return [
                    'created_purchase_ids' => $created,
                    'preview_fingerprint' => $previewFingerprint,
                ];
            });
        } finally {
            $this->dateLock->releaseAll($locks);
        }
    }

    /**
     * @return array{posted_lines: int, total_credited: string, preview_fingerprint: string}
     */
    public function postMissedIncome(
        User $admin,
        string $asOf,
        string $confirmToken,
        string $previewFingerprint
    ): array {
        $this->assertConfirmation($confirmToken, self::POSTING_CONFIRM);
        if (! $this->postingAuthorized()) {
            throw new RuntimeException('Global Level Income recovery posting gate is disabled. No wallet was credited.');
        }
        $this->assertCorrectionSchema();
        if (! Schema::hasTable('package_level_accruals') || ! Schema::hasTable('wallet_ledger_entries')) {
            throw new RuntimeException('Package Level Income accrual or wallet ledger storage is unavailable. No wallet was credited.');
        }
        $this->assertFingerprint($previewFingerprint);

        $initial = $this->preview->preview($asOf);
        $dates = [];
        foreach ($initial['recovery_lines'] as $line) {
            if (bccomp((string) $line['unpaid_difference'], '0.0000', 4) === 1
                && $line['recovery_status'] === 'unpaid_preview'
                && in_array($line['credit_reconciliation'], [null, 'matched'], true)) {
                $dates[] = (string) $line['business_date'];
            }
        }
        $locks = $this->dateLock->acquireForRecovery($dates, 'post global Level Income recovery');

        try {
            return DB::transaction(function () use ($admin, $asOf, $previewFingerprint, $locks): array {
                $report = $this->preview->preview($asOf);
                $this->assertFreshPreview($report, $previewFingerprint);
                $this->assertWalletReconciled($report);

                $lines = $this->postableLines($report)['lines'];
                if ($lines === []) {
                    return [
                        'posted_lines' => 0,
                        'total_credited' => '0.0000',
                        'preview_fingerprint' => $previewFingerprint,
                    ];
                }

                $purchaseIds = array_values(array_unique(array_map(
                    static fn (array $line): int => (int) $line['source_purchase_id'],
                    $lines
                )));
                $purchases = PackagePurchase::query()
                    ->whereIn('id', $purchaseIds)
                    ->where('status', PackagePurchase::APPROVED)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                if ($purchases->count() !== count($purchaseIds)) {
                    throw new RuntimeException('A source purchase changed or is no longer approved. Refresh the preview.');
                }

                $memberIds = array_values(array_unique(array_map(
                    static fn (array $line): string => (string) $line['recipient_member_id'],
                    $lines
                )));
                $members = Member::query()
                    ->whereIn('member_id', $memberIds)
                    ->orderBy('member_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('member_id');
                if ($members->count() !== count($memberIds)) {
                    throw new RuntimeException('A recovery recipient no longer exists. No recovery was posted.');
                }

                $posted = 0;
                $total = '0.0000';
                $details = [];
                foreach ($lines as $index => $line) {
                    if ($index > 0 && $index % 100 === 0) {
                        $this->dateLock->refreshOwned($locks);
                    }

                    $purchaseId = (int) $line['source_purchase_id'];
                    $purchase = $purchases->get($purchaseId);
                    $memberId = (string) $line['recipient_member_id'];
                    $member = $members->get($memberId);
                    $correction = PackageLevelIncomeEntitlementCorrection::query()
                        ->where('package_purchase_id', $purchaseId)
                        ->lockForUpdate()
                        ->first();
                    if ($line['entitlement_class'] === 'retroactive_policy'
                        && ($correction === null || (string) $correction->recovery_class !== 'retroactive_policy')) {
                        throw new RuntimeException('Retroactive recovery requires its separately authorized entitlement overlay.');
                    }

                    $this->lockAndRecheckLineEvidence($line);
                    $amount = bcadd((string) $line['unpaid_difference'], '0', 4);
                    $reference = sprintf(
                        'PLVL-REM-%d-%s-%s',
                        $purchaseId,
                        $memberId,
                        str_replace('-', '', (string) $line['business_date'])
                    );
                    $idempotencyKey = sprintf(
                        'global-level-income-recovery:%d:%s:%d:%s',
                        $purchaseId,
                        $memberId,
                        (int) $line['level'],
                        (string) $line['business_date']
                    );

                    if (PackageLevelAccrual::query()->where('reference', $reference)->exists()
                        || PackageLevelAccrual::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                        throw new RuntimeException('A recovery accrual already exists for a previewed line. Refresh and reconcile before retrying.');
                    }
                    if (DB::table('wallet_ledger_entries')
                        ->where(function ($query) use ($reference, $idempotencyKey): void {
                            $query->where('reference', $reference)->orWhere('idempotency_key', $idempotencyKey);
                        })
                        ->exists()) {
                        throw new RuntimeException('A recovery wallet credit already exists for a previewed line. Refresh and reconcile before retrying.');
                    }

                    $accrual = PackageLevelAccrual::query()->create([
                        'reference' => $reference,
                        'idempotency_key' => $idempotencyKey,
                        'accrual_type' => 'recovery_adjustment',
                        'package_purchase_id' => $purchaseId,
                        'member_id' => $memberId,
                        'member_name' => (string) $member->member_name,
                        'from_member_id' => (string) $purchase->member_id,
                        'from_member_name' => (string) (Member::query()
                            ->where('member_id', $purchase->member_id)
                            ->value('member_name') ?? $purchase->member_id),
                        'level' => (int) $line['level'],
                        'package_code' => (string) $purchase->package_code,
                        'package_name' => (string) $purchase->package_name,
                        'business_date' => (string) $line['business_date'],
                        'pool_amount' => bcadd((string) $line['commission_pool'], '0', 4),
                        'rate_percentage' => bcadd((string) $line['commission_rate_percentage'], '0', 4),
                        'amount' => $amount,
                        'status' => 'calculated',
                    ]);

                    $movement = $this->spendable->credit($member, $amount);
                    $member->save();
                    $accrual->forceFill(['status' => 'accrued'])->save();
                    $this->ledger->append(
                        WalletLedgerDirection::CREDIT,
                        $memberId,
                        'working',
                        $amount,
                        $reference,
                        $reference,
                        'Global Level Income recovery difference adjustment.',
                        $purchaseId,
                        $movement['opening'],
                        $movement['closing'],
                        null,
                        'admin:'.$admin->id
                    );

                    $posted++;
                    $total = bcadd($total, $amount, 4);
                    $details[] = [
                        'source_purchase_id' => $purchaseId,
                        'recipient_member_id' => $memberId,
                        'business_date' => (string) $line['business_date'],
                        'level' => (int) $line['level'],
                        'amount' => $amount,
                        'entitlement_class' => $line['entitlement_class'],
                        'reference' => $reference,
                    ];
                }

                AdminActivityLog::query()->create([
                    'user_id' => $admin->id,
                    'action' => 'global_level_income_recovery_posted',
                    'subject' => 'global_level_income_recovery_v1',
                    'format' => null,
                    'scope' => 'admin',
                    'filters' => [
                        'as_of' => $report['as_of'],
                        'preview_fingerprint' => $previewFingerprint,
                        'posted_lines' => $posted,
                        'total_credited' => $total,
                        'details' => $details,
                    ],
                    'row_count' => $posted,
                ]);

                $after = $this->preview->preview($asOf);
                $this->assertWalletReconciled($after);
                $afterByKey = [];
                foreach ($after['recovery_lines'] as $line) {
                    $afterByKey[$this->lineKey($line)] = $line;
                }
                foreach ($details as $postedLine) {
                    $line = $afterByKey[$this->lineKey($postedLine)] ?? null;
                    if ($line === null
                        || $line['credit_reconciliation'] !== 'matched'
                        || bccomp((string) $line['unpaid_difference'], '0.0000', 4) !== 0) {
                        throw new RuntimeException('Post-recovery line reconciliation failed; the posting transaction was rolled back.');
                    }
                }

                return [
                    'posted_lines' => $posted,
                    'total_credited' => $total,
                    'preview_fingerprint' => $previewFingerprint,
                ];
            });
        } finally {
            $this->dateLock->releaseAll($locks);
        }
    }

    private function assertConfirmation(string $provided, string $expected): void
    {
        if (! hash_equals($expected, $provided)) {
            throw new RuntimeException('Confirmation token mismatch. No financial changes were made.');
        }
    }

    private function assertFingerprint(string $fingerprint): void
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
            throw new RuntimeException('A valid SHA-256 preview fingerprint is required.');
        }
    }

    private function assertFreshPreview(array $report, string $expectedFingerprint): void
    {
        if (! hash_equals($expectedFingerprint, (string) $report['preview_fingerprint'])) {
            throw new RuntimeException('The production preview changed. No changes were made; run a fresh preview and obtain approval for its fingerprint.');
        }
    }

    private function assertWalletReconciled(array $report): void
    {
        $credits = $report['existing_credits'];
        if ((string) $credits['package_accrual_minus_wallet_ledger_difference'] !== '0.0000'
            || (string) $credits['legacy_transaction_minus_wallet_ledger_difference'] !== '0.0000') {
            throw new RuntimeException('Fresh package accrual or legacy commission reconciliation has a non-zero wallet ledger variance. No posting was performed.');
        }

        foreach (['unmatched', 'ambiguous', 'duplicate'] as $classification) {
            if ((int) $report['existing_credit_reconciliation'][$classification]['line_count'] !== 0) {
                throw new RuntimeException('Fresh recovery reconciliation contains '.$classification.' credit evidence. No posting was performed.');
            }
        }
    }

    private function assertCorrectionSchema(): void
    {
        if (! Schema::hasTable('package_level_income_entitlement_corrections')
            || ! Schema::hasColumn('package_level_income_entitlement_corrections', 'effective_first_accrual_date')
            || ! Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')) {
            throw new RuntimeException('Global Level Income correction schema is not deployed. No financial changes were made.');
        }
    }

    /**
     * Lock all existing line evidence and fail if it changed after the fingerprinted preview.
     *
     * @param  array<string, mixed>  $line
     */
    private function lockAndRecheckLineEvidence(array $line): void
    {
        $purchaseId = (int) $line['source_purchase_id'];
        $memberId = (string) $line['recipient_member_id'];
        $businessDate = (string) $line['business_date'];
        $accrualRows = PackageLevelAccrual::query()
            ->where('package_purchase_id', $purchaseId)
            ->where('member_id', $memberId)
            ->whereDate('business_date', $businessDate)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $accrualAmount = '0.0000';
        foreach ($accrualRows as $row) {
            if ($row->status === 'accrued') {
                $accrualAmount = bcadd($accrualAmount, (string) $row->amount, 4);
            }
        }

        $compactDate = str_replace('-', '', $businessDate);
        $references = [];
        foreach (['PLVL-', 'PLVL-REM-', 'PLVL-PREM-'] as $prefix) {
            foreach ([$compactDate, $businessDate] as $datePart) {
                $references[] = $prefix.$purchaseId.'-'.$memberId.'-'.$datePart;
            }
        }
        $ledgerRows = DB::table('wallet_ledger_entries')
            ->where('member_id', $memberId)
            ->whereIn('reference', $references)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $ledgerAmount = '0.0000';
        foreach ($ledgerRows as $row) {
            if ($row->wallet === 'working' && $row->direction === 'credit') {
                $ledgerAmount = bcadd($ledgerAmount, bcadd((string) $row->amount, '0', 4), 4);
            }
        }

        if (bccomp($accrualAmount, (string) $line['accrual_amount'], 4) !== 0
            || bccomp($ledgerAmount, (string) $line['wallet_ledger_amount'], 4) !== 0) {
            throw new RuntimeException('A package accrual or wallet credit changed after preview. No recovery was posted.');
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function lineKey(array $line): string
    {
        return implode('|', [
            (string) $line['source_purchase_id'],
            (string) ($line['recipient_member_id'] ?? $line['member_id']),
            (string) $line['level'],
            (string) $line['business_date'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{lines: list<array<string, mixed>>, retroactive_lines_waiting_for_correction: list<array<string, mixed>>}
     */
    private function postableLines(array $report): array
    {
        $unpaid = array_values(array_filter(
            $report['recovery_lines'],
            static fn (array $line): bool => bccomp((string) $line['unpaid_difference'], '0.0000', 4) === 1
                && $line['recovery_status'] === 'unpaid_preview'
                && in_array($line['credit_reconciliation'], [null, 'matched'], true)
        ));
        $retroactivePurchaseIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['source_purchase_id'],
            array_filter($unpaid, static fn (array $line): bool => $line['entitlement_class'] === 'retroactive_policy')
        )));
        $authorizedRetroactiveIds = [];
        if ($retroactivePurchaseIds !== []
            && Schema::hasTable('package_level_income_entitlement_corrections')
            && Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')) {
            $authorizedRetroactiveIds = PackageLevelIncomeEntitlementCorrection::query()
                ->whereIn('package_purchase_id', $retroactivePurchaseIds)
                ->where('recovery_class', 'retroactive_policy')
                ->pluck('package_purchase_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
        }
        $authorizedLookup = array_fill_keys($authorizedRetroactiveIds, true);
        $postable = [];
        $waiting = [];
        foreach ($unpaid as $line) {
            if ($line['entitlement_class'] === 'retroactive_policy'
                && ! isset($authorizedLookup[(int) $line['source_purchase_id']])) {
                $waiting[] = $line;
                continue;
            }
            $postable[] = $line;
        }

        return [
            'lines' => $postable,
            'retroactive_lines_waiting_for_correction' => $waiting,
        ];
    }
}
