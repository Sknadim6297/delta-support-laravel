<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Member;
use App\Models\Package;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Models\PackageRoiEntitlementCorrection;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Support\PackageExactReturn;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Prospective ROI rate overlay for three historical 1000 USDT Premium purchases.
 * Effective 2026-12-03: daily 3.3333. Through 2026-12-02: unchanged legacy 2.5000.
 * Does not rewrite terms, convert package codes, backfill, or credit wallets.
 */
class PremiumThousandRoiProspectiveCorrection
{
    public const CONFIRM = 'apply-premium-1000-roi-prospective';

    public const AUDIT_ACTION = 'premium_1000_roi_prospective_corrected';

    public const LOCK_KEY = 'premium-1000-roi-prospective-correction';

    public const EFFECTIVE_FROM = '2026-12-03';

    public const HISTORY_CUTOFF = '2026-12-02';

    public const NEW_DAILY = '3.3333';

    public const LEGACY_DAILY = '2.5000';

    public const BASIS = 'premium_1000_prospective_roi_v1';

    /** @var list<int> */
    public const PURCHASE_IDS = [8, 12, 25];

    /** @var array<int, string> */
    public const EXPECTED_MEMBERS = [
        8 => 'ST100017',
        12 => 'ST100005',
        25 => 'ST100044',
    ];

    public function __construct(
        private readonly PackageIncomePolicy $policy,
        private readonly PackageIncomeActivationGate $activation,
        private readonly SpendableWallet $spendable,
    ) {
    }

    public function authorized(): bool
    {
        return (bool) config(
            'deltasupport.client_chart_plan.premium_1000_roi_prospective_correction_authorized',
            false
        );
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
        $combinedDailyAfter = '0.0000';
        $combinedIncrementalLiability = '0.0000';
        $blocking = [];

        foreach (self::PURCHASE_IDS as $id) {
            $row = $this->detailForPurchase($id, $today);
            $rows[] = $row;
            if (! ($row['eligible'] ?? false)) {
                $blocking[] = $id;
            }
            if (($row['proposed_daily_from_effective'] ?? null) !== null) {
                $combinedDailyAfter = bcadd($combinedDailyAfter, (string) $row['proposed_daily_from_effective'], 4);
            }
            if (($row['incremental_liability_remaining'] ?? null) !== null) {
                $combinedIncrementalLiability = bcadd(
                    $combinedIncrementalLiability,
                    (string) $row['incremental_liability_remaining'],
                    4
                );
            }
        }

        return [
            'mutates' => false,
            'database' => DB::connection()->getDatabaseName(),
            'authorized' => $this->authorized(),
            'effective_from' => self::EFFECTIVE_FROM,
            'history_cutoff' => self::HISTORY_CUTOFF,
            'proposed_daily' => self::NEW_DAILY,
            'legacy_daily' => self::LEGACY_DAILY,
            'as_of' => $today->toDateString(),
            'purchase_ids' => self::PURCHASE_IDS,
            'combined_daily_roi_from_effective' => $combinedDailyAfter,
            'combined_incremental_liability_remaining' => $combinedIncrementalLiability,
            'blocking_purchase_ids' => $blocking,
            'activation_blocked' => $blocking !== [] || ! Schema::hasTable('package_roi_entitlement_corrections'),
            'notes' => [
                'Overlays are purchase-scoped and effective-dated; scheduler uses them automatically via definitionForPurchase(business_date).',
                'package_code stays DST-TOUR-003 so Premium Level Income pools remain.',
                'Duration stays 1000 days from original first accrual; waiting period is not restarted.',
                'No retrospective difference payments; Dec 2 and earlier accruals stay as posted.',
                'Unified wallet: future ROI credits continue to Working via PackageIncomeAccrual.',
                'Gate defaults false; apply requires confirm token and authorization env.',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @return array{created: list<int>, skipped: list<int>}
     */
    public function apply(User $admin, string $confirmToken): array
    {
        if ($confirmToken !== self::CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No ROI correction was written.');
        }
        if (! $this->authorized()) {
            throw new RuntimeException(
                'Premium 1000 prospective ROI correction is not authorized. No change was made.'
            );
        }
        if (! Schema::hasTable('package_roi_entitlement_corrections')) {
            throw new RuntimeException('package_roi_entitlement_corrections is missing. No change was made.');
        }
        if (! Schema::hasColumn('package_roi_entitlement_corrections', 'effective_from')) {
            throw new RuntimeException(
                'effective_from column is missing. Run migrations before applying. No change was made.'
            );
        }

        $preview = $this->preview();
        if ($preview['activation_blocked']) {
            throw new RuntimeException(
                'Preview reported blocking issues for purchase IDs: '
                .implode(', ', $preview['blocking_purchase_ids'] ?: ['unknown'])
                .'. No change was made.'
            );
        }

        $lock = Cache::lock(self::LOCK_KEY, 120);
        if (! $lock->get()) {
            throw new RuntimeException('Prospective ROI correction lock is held. No change was made.');
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $walletBefore = $this->spendableFingerprint();
        $created = [];
        $skipped = [];

        try {
            DB::transaction(function () use ($admin, &$created, &$skipped): void {
                foreach (self::PURCHASE_IDS as $id) {
                    $purchase = PackagePurchase::query()->whereKey($id)->lockForUpdate()->first();
                    if ($purchase === null) {
                        throw new RuntimeException('Purchase '.$id.' not found. No change was kept.');
                    }
                    $this->assertPurchaseIdentity($purchase);

                    $existing = PackageRoiEntitlementCorrection::query()
                        ->where('package_purchase_id', $id)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null) {
                        if ($existing->basis === self::BASIS
                            && bccomp((string) $existing->roi_daily, self::NEW_DAILY, 4) === 0
                            && optional($existing->effective_from)?->toDateString() === self::EFFECTIVE_FROM) {
                            $skipped[] = $id;
                            continue;
                        }
                        throw new RuntimeException(
                            'Purchase '.$id.' already has a different ROI entitlement correction (basis='
                            .$existing->basis.'). No change was kept.'
                        );
                    }

                    $base = $this->policy->definitionForPurchase($purchase, self::HISTORY_CUTOFF);
                    if ($base === null || bccomp((string) $base['roi_daily'], self::LEGACY_DAILY, 4) !== 0) {
                        throw new RuntimeException(
                            'Purchase '.$id.' does not resolve to legacy '.self::LEGACY_DAILY
                            .' on '.self::HISTORY_CUTOFF.'. No change was kept.'
                        );
                    }

                    PackageRoiEntitlementCorrection::query()->create([
                        'package_purchase_id' => $purchase->id,
                        'member_id' => $purchase->member_id,
                        'package_code' => $purchase->package_code,
                        'roi_daily' => self::NEW_DAILY,
                        'roi_days' => (int) $base['roi_days'],
                        'total_return_cap' => '0.0000',
                        'final_day_amount' => '0.0000',
                        'rounding_policy' => (string) ($base['rounding_policy'] ?? PackageExactReturn::POLICY_FIXED_DAILY),
                        'display_daily' => '3.3300',
                        'display_monthly' => '100.0000',
                        'basis' => self::BASIS,
                        'idempotency_key' => 'premium-1000-roi-prospective:'.$purchase->id,
                        'actor' => 'admin:'.$admin->id,
                        'reason' => 'Prospective daily ROI '.self::NEW_DAILY.' from '.self::EFFECTIVE_FROM
                            .'; historical through '.self::HISTORY_CUTOFF.' unchanged. Duration/cap preserved uncapped.',
                        'effective_from' => self::EFFECTIVE_FROM,
                        'preserve_uncapped' => true,
                    ]);
                    $created[] = $id;
                }

                if ($created === [] && $skipped === []) {
                    throw new RuntimeException('No prospective ROI corrections were written.');
                }

                if ($created !== []) {
                    AdminActivityLog::query()->create([
                        'user_id' => $admin->id,
                        'action' => self::AUDIT_ACTION,
                        'subject' => self::BASIS,
                        'format' => null,
                        'scope' => 'admin',
                        'filters' => [
                            'created_purchase_ids' => $created,
                            'skipped_purchase_ids' => $skipped,
                            'effective_from' => self::EFFECTIVE_FROM,
                            'roi_daily' => self::NEW_DAILY,
                            'note' => 'Prospective overlay only. No wallet credit. Terms/package_code unchanged.',
                        ],
                        'row_count' => count($created),
                    ]);
                }
            });
        } catch (Throwable $e) {
            Log::error('Premium 1000 prospective ROI correction failed: '.$e->getMessage());
            throw $e;
        } finally {
            $lock->release();
        }

        if (WalletLedgerEntry::query()->count() !== $ledgerBefore
            || $this->spendableFingerprint() !== $walletBefore) {
            throw new RuntimeException(
                'Wallets or ledger changed during prospective ROI correction. Investigate immediately.'
            );
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailForPurchase(int $id, CarbonImmutable $asOf): array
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

        $member = Member::query()->where('member_id', $purchase->member_id)->first();
        $expectedMember = self::EXPECTED_MEMBERS[$id] ?? null;
        $packageByCode = Package::query()->where('code', $purchase->package_code)->first();
        $packageById = Package::query()->find($purchase->package_id);
        // Production identities use package_id → DST-TOUR-003 (e.g. id 4). Do not require the old VIP package_id mismatch.
        $packageIdMatchesPremium = $packageById !== null && $packageById->code === 'DST-TOUR-003';
        $identityOk = $expectedMember !== null && $purchase->member_id === $expectedMember
            && $purchase->status === PackagePurchase::APPROVED
            && $purchase->package_code === 'DST-TOUR-003'
            && $packageIdMatchesPremium
            && bccomp((string) $purchase->price_usd, '1000.0000', 4) === 0;

        $baseBefore = $this->policy->definitionForPurchase($purchase, self::HISTORY_CUTOFF);
        $baseAfterProbe = $this->policy->definitionForPurchase($purchase, self::EFFECTIVE_FROM);
        $originalFirst = $this->activation->originalFirstAccrualDate($purchase, $this->policy);

        $credited = bcadd((string) (PackageRoiAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->where('status', 'accrued')
            ->sum('amount') ?? '0'), '0', 4);
        $accrualRows = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count();
        $onCutoff = PackageRoiAccrual::query()
            ->where('package_purchase_id', $purchase->id)
            ->whereDate('business_date', self::HISTORY_CUTOFF)
            ->first();

        $roiDays = $baseBefore ? (int) $baseBefore['roi_days'] : 0;
        $remainingDays = 0;
        $lastDay = null;
        if ($originalFirst !== null && $roiDays > 0) {
            $lastDay = $originalFirst->addDays($roiDays - 1);
            $effective = CarbonImmutable::parse(self::EFFECTIVE_FROM, $asOf->timezone)->startOfDay();
            if ($effective->lessThanOrEqualTo($lastDay)) {
                $remainingDays = $effective->diffInDays($lastDay) + 1;
            }
        }

        $legacyRemainingLiability = bcmul(self::LEGACY_DAILY, (string) $remainingDays, 4);
        $proposedRemainingLiability = bcmul(self::NEW_DAILY, (string) $remainingDays, 4);
        $incremental = bcsub($proposedRemainingLiability, $legacyRemainingLiability, 4);

        $conflicts = [];
        if ($baseBefore === null) {
            $conflicts[] = 'No ROI definition on history cutoff '.self::HISTORY_CUTOFF.'.';
        } elseif (bccomp((string) $baseBefore['roi_daily'], self::LEGACY_DAILY, 4) !== 0) {
            $conflicts[] = 'History-cutoff daily is '.$baseBefore['roi_daily'].' (expected '.self::LEGACY_DAILY.').';
        }
        if (! empty($baseBefore['total_return_cap'])) {
            $conflicts[] = 'Existing total_return_cap '.$baseBefore['total_return_cap']
                .' may conflict with uncapped 3.3333 continuing for '.$remainingDays.' days.';
        }
        $legacyProduct = bcmul(self::LEGACY_DAILY, (string) $roiDays, 4);
        $projectedLifetimeCredited = bcadd($credited, $proposedRemainingLiability, 4);
        if ($roiDays > 0 && bccomp($projectedLifetimeCredited, $legacyProduct, 4) > 0) {
            $conflicts[] = 'Projected lifetime '.$projectedLifetimeCredited
                .' exceeds legacy fixed product '.$legacyProduct
                .' (duration preserved; no hard cap on legacy Premium). Requires business acknowledgment.';
        }
        if (! $packageIdMatchesPremium) {
            $conflicts[] = 'package_id must resolve to DST-TOUR-003 (production corrected identity). Currently '
                .($packageById?->code ?? 'missing').'.';
        }

        $existingCorrection = PackageRoiEntitlementCorrection::query()
            ->where('package_purchase_id', $id)
            ->first();

        $eligible = $identityOk && $baseBefore !== null
            && bccomp((string) $baseBefore['roi_daily'], self::LEGACY_DAILY, 4) === 0
            && ($existingCorrection === null || (
                $existingCorrection->basis === self::BASIS
                && optional($existingCorrection->effective_from)?->toDateString() === self::EFFECTIVE_FROM
            ));

        $reason = $eligible
            ? 'Ready for prospective overlay.'
            : ($identityOk ? 'Identity ok but entitlement preconditions failed.' : 'Purchase identity mismatch.');

        return [
            'purchase_id' => $id,
            'found' => true,
            'eligible' => $eligible,
            'reason' => $reason,
            'member_id' => $purchase->member_id,
            'member_name' => $member?->member_name,
            'reference' => $purchase->reference,
            'package_id' => $purchase->package_id,
            'package_code' => $purchase->package_code,
            'package_name' => $purchase->package_name,
            'price_usd' => bcadd((string) $purchase->price_usd, '0', 4),
            'status' => $purchase->status,
            'reviewed_at' => optional($purchase->reviewed_at)?->toDateTimeString(),
            'roi_start_original' => optional($originalFirst)?->toDateString(),
            'roi_last_day' => optional($lastDay)?->toDateString(),
            'roi_days_preserved' => $roiDays,
            'remaining_days_from_effective' => $remainingDays,
            'definition_on_history_cutoff' => $baseBefore,
            'definition_on_effective_today_probe' => $baseAfterProbe,
            'proposed_daily_from_effective' => self::NEW_DAILY,
            'credited_to_date' => $credited,
            'accrual_rows_to_date' => $accrualRows,
            'roi_on_history_cutoff' => $onCutoff ? [
                'amount' => bcadd((string) $onCutoff->amount, '0', 4),
                'status' => $onCutoff->status,
                'reference' => $onCutoff->reference,
            ] : null,
            'legacy_remaining_liability' => $legacyRemainingLiability,
            'proposed_remaining_liability' => $proposedRemainingLiability,
            'incremental_liability_remaining' => $incremental,
            'legacy_fixed_product_if_full_term' => $legacyProduct,
            'projected_lifetime_if_full_remaining_at_new_rate' => $projectedLifetimeCredited,
            'level_income' => [
                'commission_pool' => $baseBefore['commission_pool'] ?? null,
                'commission_days' => $baseBefore['commission_days'] ?? null,
                'package_stays_DST-TOUR-003' => $purchase->package_code === 'DST-TOUR-003',
                'catalog_level_commission_eligible' => (bool) $packageByCode?->level_commission_eligible,
            ],
            'existing_correction' => $existingCorrection ? [
                'id' => $existingCorrection->id,
                'basis' => $existingCorrection->basis,
                'roi_daily' => bcadd((string) $existingCorrection->roi_daily, '0', 4),
                'effective_from' => optional($existingCorrection->effective_from)?->toDateString(),
            ] : null,
            'conflicts' => $conflicts,
            'conflict_acknowledgment_required' => $conflicts !== [],
        ];
    }

    private function assertPurchaseIdentity(PackagePurchase $purchase): void
    {
        $expected = self::EXPECTED_MEMBERS[(int) $purchase->id] ?? null;
        if ($expected === null || $purchase->member_id !== $expected) {
            throw new RuntimeException(
                'Purchase '.$purchase->id.' member mismatch (expected '.$expected.', got '.$purchase->member_id.').'
            );
        }
        if ($purchase->status !== PackagePurchase::APPROVED) {
            throw new RuntimeException('Purchase '.$purchase->id.' is not approved.');
        }
        if ($purchase->package_code !== 'DST-TOUR-003') {
            throw new RuntimeException(
                'Purchase '.$purchase->id.' package_code must remain DST-TOUR-003 for Level Income.'
            );
        }
        $catalog = Package::query()->find($purchase->package_id);
        if ($catalog === null || $catalog->code !== 'DST-TOUR-003') {
            throw new RuntimeException(
                'Purchase '.$purchase->id.' package_id must point at DST-TOUR-003 (production corrected identity).'
            );
        }
        if (bccomp((string) $purchase->price_usd, '1000.0000', 4) !== 0) {
            throw new RuntimeException('Purchase '.$purchase->id.' price is not 1000.0000.');
        }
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
}
