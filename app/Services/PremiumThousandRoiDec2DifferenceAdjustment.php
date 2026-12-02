<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PackageRoiDayAdjustment;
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
 * One-time Dec 2 ROI difference for Premium 1000 purchases 8/12/25.
 * Credits 0.8333 into Working Wallet beside the preserved 2.5000 accrual/ledger.
 * Does not alter the prospective overlay effective 2026-12-03.
 */
class PremiumThousandRoiDec2DifferenceAdjustment
{
    public const CONFIRM = 'apply-premium-1000-roi-dec2-difference';

    public const AUDIT_ACTION = 'premium_1000_roi_dec2_difference_posted';

    public const LOCK_KEY = 'premium-1000-roi-dec2-difference';

    public const BUSINESS_DATE = '2026-12-02';

    public const BASE_AMOUNT = '2.5000';

    public const ADJUSTMENT_AMOUNT = '0.8333';

    public const EFFECTIVE_TOTAL = '3.3333';

    public const COMBINED_ADDITIONAL = '2.4999';

    public const BASIS = 'premium_1000_dec2_difference_v1';

    /** @var list<int> */
    public const PURCHASE_IDS = [8, 12, 25];

    /** @var array<int, string> */
    public const EXPECTED_MEMBERS = [
        8 => 'ST100017',
        12 => 'ST100005',
        25 => 'ST100044',
    ];

    public function __construct(
        private readonly SpendableWallet $spendable,
        private readonly WalletLedgerPoster $ledger,
        private readonly MemberPaymentControlService $paymentControls,
        private readonly FinancialBusinessDateLock $businessDateLock,
    ) {
    }

    public function authorized(): bool
    {
        return (bool) config(
            'deltasupport.client_chart_plan.premium_1000_roi_dec2_difference_authorized',
            false
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $rows = [];
        $combined = '0.0000';
        $blocking = [];
        foreach (self::PURCHASE_IDS as $id) {
            $row = $this->detailForPurchase($id);
            $rows[] = $row;
            if (! ($row['eligible'] ?? false)) {
                $blocking[] = $id;
            }
            if (($row['adjustment_amount'] ?? null) !== null && ($row['already_posted'] ?? false) === false) {
                $combined = bcadd($combined, (string) $row['adjustment_amount'], 4);
            } elseif (($row['already_posted'] ?? false) === true) {
                $combined = bcadd($combined, self::ADJUSTMENT_AMOUNT, 4);
            }
        }

        return [
            'mutates' => false,
            'database' => DB::connection()->getDatabaseName(),
            'authorized' => $this->authorized(),
            'business_date' => self::BUSINESS_DATE,
            'base_amount' => self::BASE_AMOUNT,
            'adjustment_amount' => self::ADJUSTMENT_AMOUNT,
            'effective_total' => self::EFFECTIVE_TOTAL,
            'combined_additional_expected' => self::COMBINED_ADDITIONAL,
            'combined_additional_preview' => $combined,
            'prospective_from' => PremiumThousandRoiProspectiveCorrection::EFFECTIVE_FROM,
            'prospective_note' => 'Dec 3+ remains on the gated prospective overlay; this adjustment is Dec 2 only.',
            'blocking_purchase_ids' => $blocking,
            'activation_blocked' => $blocking !== [] || ! Schema::hasTable('package_roi_day_adjustments'),
            'rows' => $rows,
        ];
    }

    /**
     * @return array{posted: list<int>, skipped: list<int>, total_credited: string}
     */
    public function apply(User $admin, string $confirmToken): array
    {
        if ($confirmToken !== self::CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No Dec 2 ROI difference was posted.');
        }
        if (! $this->authorized()) {
            throw new RuntimeException(
                'Premium 1000 Dec 2 ROI difference posting is not authorized. No wallet was credited.'
            );
        }
        if (! Schema::hasTable('package_roi_day_adjustments')) {
            throw new RuntimeException('package_roi_day_adjustments is missing. No wallet was credited.');
        }

        $preview = $this->preview();
        if ($preview['activation_blocked']) {
            throw new RuntimeException(
                'Preview reported blocking issues for purchase IDs: '
                .implode(', ', $preview['blocking_purchase_ids'] ?: ['unknown'])
                .'. No wallet was credited.'
            );
        }

        $cacheLock = Cache::lock(self::LOCK_KEY, 180);
        if (! $cacheLock->get()) {
            throw new RuntimeException('Dec 2 ROI difference lock is held. No wallet was credited.');
        }

        $dateLocks = [];
        $posted = [];
        $skipped = [];
        $totalCredited = '0.0000';
        $walletBefore = $this->spendableFingerprint();
        $ledgerBefore = WalletLedgerEntry::query()->count();

        try {
            $dateLocks = $this->businessDateLock->acquireForExecution(self::BUSINESS_DATE);
            $this->businessDateLock->refreshOwned($dateLocks);

            DB::transaction(function () use ($admin, &$posted, &$skipped, &$totalCredited, $dateLocks): void {
                foreach (self::PURCHASE_IDS as $id) {
                    $this->businessDateLock->refreshOwned($dateLocks);
                    $detail = $this->detailForPurchase($id);
                    if (! ($detail['eligible'] ?? false)) {
                        throw new RuntimeException(
                            'Purchase '.$id.' is not eligible for Dec 2 difference. No change was kept.'
                        );
                    }

                    $purchase = PackagePurchase::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                    $this->assertIdentity($purchase);

                    $existing = PackageRoiDayAdjustment::query()
                        ->where('package_purchase_id', $id)
                        ->whereDate('business_date', self::BUSINESS_DATE)
                        ->where('basis', self::BASIS)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null) {
                        $skipped[] = $id;
                        continue;
                    }

                    $reference = $this->adjustmentReference($id);
                    if (WalletLedgerEntry::query()->where('reference', $reference)->lockForUpdate()->exists()) {
                        throw new RuntimeException(
                            'Ledger reference '.$reference.' already exists without an adjustment row. No change was kept.'
                        );
                    }

                    $member = Member::query()->where('member_id', $purchase->member_id)->lockForUpdate()->firstOrFail();
                    if (! $this->paymentControls->allowsRoi($member->member_id, self::BUSINESS_DATE)) {
                        throw new RuntimeException(
                            $member->member_id.' ROI payment is stopped for '.self::BUSINESS_DATE.'. No change was kept.'
                        );
                    }

                    PackageRoiDayAdjustment::query()->create([
                        'package_purchase_id' => $purchase->id,
                        'member_id' => $member->member_id,
                        'business_date' => self::BUSINESS_DATE,
                        'base_amount' => self::BASE_AMOUNT,
                        'adjustment_amount' => self::ADJUSTMENT_AMOUNT,
                        'effective_total' => self::EFFECTIVE_TOTAL,
                        'reference' => $reference,
                        'idempotency_key' => 'premium-1000-dec2-diff:'.$purchase->id,
                        'basis' => self::BASIS,
                        'status' => 'accrued',
                        'credited_wallet' => 'working',
                        'actor' => 'admin:'.$admin->id,
                        'reason' => 'One-time Dec 2 ROI difference 0.8333 so effective daily totals 3.3333. Original 2.5000 accrual/ledger preserved.',
                    ]);

                    $movement = $this->spendable->credit($member, self::ADJUSTMENT_AMOUNT);
                    $member->save();
                    $this->ledger->append(
                        WalletLedgerDirection::CREDIT,
                        $member->member_id,
                        'working',
                        self::ADJUSTMENT_AMOUNT,
                        $reference,
                        $reference,
                        'Premium 1000 Dec 2 ROI difference into Unified Wallet. Base PROI-'.$purchase->id.'-20261202 preserved.',
                        (int) $purchase->id,
                        $movement['opening'],
                        $movement['closing'],
                        null,
                        'admin:'.$admin->id
                    );

                    $posted[] = $id;
                    $totalCredited = bcadd($totalCredited, self::ADJUSTMENT_AMOUNT, 4);
                }

                if ($posted === [] && $skipped === []) {
                    throw new RuntimeException('No Dec 2 ROI differences were posted.');
                }

                if (bccomp($totalCredited, '0', 4) === 1
                    && bccomp($totalCredited, self::COMBINED_ADDITIONAL, 4) !== 0
                    && count($posted) === 3) {
                    throw new RuntimeException(
                        'Combined credit '.$totalCredited.' does not equal '.self::COMBINED_ADDITIONAL.'. No change was kept.'
                    );
                }

                if ($posted !== []) {
                    AdminActivityLog::query()->create([
                        'user_id' => $admin->id,
                        'action' => self::AUDIT_ACTION,
                        'subject' => self::BASIS,
                        'format' => null,
                        'scope' => 'admin',
                        'filters' => [
                            'business_date' => self::BUSINESS_DATE,
                            'posted_purchase_ids' => $posted,
                            'skipped_purchase_ids' => $skipped,
                            'adjustment_amount' => self::ADJUSTMENT_AMOUNT,
                            'total_credited' => $totalCredited,
                            'note' => 'Original Dec 2 accruals/ledgers preserved. Prospective overlay from 2026-12-03 unchanged.',
                        ],
                        'row_count' => count($posted),
                    ]);
                }
            });
        } catch (Throwable $e) {
            Log::error('Premium 1000 Dec 2 ROI difference failed: '.$e->getMessage());
            throw $e;
        } finally {
            $this->businessDateLock->releaseAll($dateLocks);
            $cacheLock->release();
        }

        $expectedWallet = bcadd($walletBefore, $totalCredited, 4);
        if (bccomp($this->spendableFingerprint(), $expectedWallet, 4) !== 0) {
            throw new RuntimeException('Wallet fingerprint drift after Dec 2 ROI difference. Investigate immediately.');
        }
        if (WalletLedgerEntry::query()->count() !== $ledgerBefore + count($posted)) {
            throw new RuntimeException('Ledger row count drift after Dec 2 ROI difference. Investigate immediately.');
        }

        return [
            'posted' => $posted,
            'skipped' => $skipped,
            'total_credited' => $totalCredited,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailForPurchase(int $id): array
    {
        $purchase = PackagePurchase::query()->find($id);
        if ($purchase === null) {
            return [
                'purchase_id' => $id,
                'found' => false,
                'eligible' => false,
                'reason' => 'Purchase not found.',
            ];
        }

        $expectedMember = self::EXPECTED_MEMBERS[$id] ?? null;
        $catalog = Package::query()->find($purchase->package_id);
        $identityOk = $expectedMember !== null
            && $purchase->member_id === $expectedMember
            && $purchase->status === PackagePurchase::APPROVED
            && $purchase->package_code === 'DST-TOUR-003'
            && $catalog !== null
            && $catalog->code === 'DST-TOUR-003'
            && bccomp((string) $purchase->price_usd, '1000.0000', 4) === 0;

        $ymd = str_replace('-', '', self::BUSINESS_DATE);
        $baseRef = 'PROI-'.$id.'-'.$ymd;
        $adjRef = $this->adjustmentReference($id);

        $baseAccrual = PackageRoiAccrual::query()
            ->where('package_purchase_id', $id)
            ->whereDate('business_date', self::BUSINESS_DATE)
            ->first();
        $baseLedger = WalletLedgerEntry::query()->where('reference', $baseRef)->first();
        $existingAdj = Schema::hasTable('package_roi_day_adjustments')
            ? PackageRoiDayAdjustment::query()
                ->where('package_purchase_id', $id)
                ->whereDate('business_date', self::BUSINESS_DATE)
                ->where('basis', self::BASIS)
                ->first()
            : null;
        $adjLedger = WalletLedgerEntry::query()->where('reference', $adjRef)->first();

        $baseOk = $baseAccrual !== null
            && $baseAccrual->status === 'accrued'
            && bccomp((string) $baseAccrual->amount, self::BASE_AMOUNT, 4) === 0
            && $baseLedger !== null
            && $baseLedger->direction === 'credit'
            && bccomp((string) $baseLedger->amount, self::BASE_AMOUNT, 4) === 0
            && in_array((string) $baseLedger->wallet, ['working', 'roi', SpendableWallet::WALLET], true);

        $paymentOk = $this->paymentControls->allowsRoi($purchase->member_id, self::BUSINESS_DATE);
        $alreadyPosted = $existingAdj !== null
            && bccomp((string) $existingAdj->adjustment_amount, self::ADJUSTMENT_AMOUNT, 4) === 0
            && $adjLedger !== null
            && bccomp((string) $adjLedger->amount, self::ADJUSTMENT_AMOUNT, 4) === 0;

        $eligible = $identityOk && ($baseOk || $alreadyPosted) && ($paymentOk || $alreadyPosted)
            && ($existingAdj === null || $alreadyPosted);

        $reason = 'Ready for Dec 2 difference credit.';
        if ($alreadyPosted) {
            $reason = 'Already posted; idempotent skip.';
            $eligible = true;
        } elseif (! $identityOk) {
            $reason = 'Purchase identity mismatch (expect DST-TOUR-003 package_id/code, member, 1000.0000).';
        } elseif (! $baseOk) {
            $reason = 'Missing or mismatched Dec 2 base accrual/ledger of 2.5000 ('.$baseRef.').';
        } elseif (! $paymentOk) {
            $reason = 'ROI payment control blocks '.$purchase->member_id.' on '.self::BUSINESS_DATE.'.';
        }

        $dayRoiTotal = '0.0000';
        if ($baseAccrual) {
            $dayRoiTotal = bcadd($dayRoiTotal, (string) $baseAccrual->amount, 4);
        }
        if ($existingAdj) {
            $dayRoiTotal = bcadd($dayRoiTotal, (string) $existingAdj->adjustment_amount, 4);
        } elseif ($eligible && ! $alreadyPosted) {
            $dayRoiTotal = bcadd($dayRoiTotal, self::ADJUSTMENT_AMOUNT, 4);
        }

        return [
            'purchase_id' => $id,
            'found' => true,
            'eligible' => $eligible,
            'already_posted' => $alreadyPosted,
            'reason' => $reason,
            'member_id' => $purchase->member_id,
            'package_id' => $purchase->package_id,
            'package_code' => $purchase->package_code,
            'price_usd' => bcadd((string) $purchase->price_usd, '0', 4),
            'base_reference' => $baseRef,
            'base_accrual_amount' => $baseAccrual ? bcadd((string) $baseAccrual->amount, '0', 4) : null,
            'base_ledger' => $baseLedger ? [
                'id' => $baseLedger->id,
                'wallet' => $baseLedger->wallet,
                'amount' => bcadd((string) $baseLedger->amount, '0', 4),
            ] : null,
            'adjustment_reference' => $adjRef,
            'adjustment_amount' => self::ADJUSTMENT_AMOUNT,
            'effective_total' => self::EFFECTIVE_TOTAL,
            'day_roi_total_after' => bcadd($dayRoiTotal, '0', 4),
            'existing_adjustment_id' => $existingAdj?->id,
        ];
    }

    private function adjustmentReference(int $purchaseId): string
    {
        return 'PROI-ADJ-'.$purchaseId.'-'.str_replace('-', '', self::BUSINESS_DATE);
    }

    private function assertIdentity(PackagePurchase $purchase): void
    {
        $expected = self::EXPECTED_MEMBERS[(int) $purchase->id] ?? null;
        if ($expected === null || $purchase->member_id !== $expected) {
            throw new RuntimeException('Purchase '.$purchase->id.' member mismatch.');
        }
        if ($purchase->package_code !== 'DST-TOUR-003') {
            throw new RuntimeException('Purchase '.$purchase->id.' package_code must stay DST-TOUR-003.');
        }
        $catalog = Package::query()->find($purchase->package_id);
        if ($catalog === null || $catalog->code !== 'DST-TOUR-003') {
            throw new RuntimeException('Purchase '.$purchase->id.' package_id must resolve to DST-TOUR-003.');
        }
        if (bccomp((string) $purchase->price_usd, '1000.0000', 4) !== 0) {
            throw new RuntimeException('Purchase '.$purchase->id.' price is not 1000.0000.');
        }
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
