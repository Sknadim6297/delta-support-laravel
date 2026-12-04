<?php

namespace App\Services;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackageLevelAccrual;
use App\Models\PackagePurchase;
use App\Models\PackageRoiAccrual;
use App\Support\WalletLedgerDirection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class PackageIncomeAccrual
{
    public function __construct(
        private readonly PackageIncomePolicy $policy,
        private readonly ReferralLevelEligibility $eligibility,
        private readonly CommissionPlan $plan,
        private readonly WalletLedgerPoster $ledger,
        private readonly PackageIncomeActivationGate $activation,
        private readonly PackageAutoRoiControl $autoRoi,
        private readonly MemberPaymentControlService $paymentControls,
        private readonly LevelIncomeRuleResolver $levelRules,
        private readonly FinancialBusinessDateLock $businessDateLock,
    ) {
    }

    /**
     * Preview one business date. This never writes.
     *
     * @return array{date: string, enabled: bool, roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}
     */
    public function preview(string $businessDate): array
    {
        return $this->previewPlan($businessDate, null);
    }

    /**
     * The same read-only plan financial:daily uses. Demonstration purchases are excluded.
     *
     * @return array{date: string, enabled: bool, roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}
     */
    public function previewReal(string $businessDate): array
    {
        return $this->previewPlan($businessDate, function ($query): void {
            $this->excludeDemonstrationPurchases($query);
        });
    }

    /**
     * @return array{date: string, enabled: bool, roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}
     */
    public function previewDemonstration(string $businessDate): array
    {
        return $this->previewPlan($businessDate, function ($query): void {
            $query->where('payment_reference', 'like', LocalTestMarker::PAYMENT_PREFIX.'%')
                ->whereExists(function ($members): void {
                    $members->selectRaw('1')
                        ->from('members')
                        ->whereColumn('members.member_id', 'package_purchases.member_id')
                        ->where('members.email', 'like', '%'.LocalTestMarker::EMAIL_DOMAIN);
                });
        });
    }

    /**
     * @return array{date: string, enabled: bool, roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}
     */
    private function previewPlan(string $businessDate, ?callable $constrain): array
    {
        $date = $this->date($businessDate);
        $plan = $this->plan($date, $constrain);

        return [
            'date' => $date->toDateString(),
            'enabled' => $this->policy->enabled(),
            'roi' => $plan['roi'],
            'commissions' => $plan['commissions'],
            'skipped' => $plan['skipped'],
        ];
    }

    private function excludeDemonstrationPurchases(object $query): void
    {
        $query->where(function ($reference): void {
            $reference->whereNull('payment_reference')
                ->orWhere('payment_reference', 'not like', LocalTestMarker::PAYMENT_PREFIX.'%');
        })->whereNotExists(function ($members): void {
            $members->selectRaw('1')
                ->from('members')
                ->whereColumn('members.member_id', 'package_purchases.member_id')
                ->where('members.email', 'like', '%'.LocalTestMarker::EMAIL_DOMAIN);
        });
    }

    /**
     * One business date for the controlled daily cycle. Demo purchases are excluded.
     * A dry run writes nothing. Wallet columns move only when that crediting switch is on.
     *
     * @return array{dry_run: bool, roi_records: int, commission_records: int, skipped: list<string>, roi_amount?: string, commission_amount?: string, roi?: list<array<string,string>>, commissions?: list<array<string,string>>}
     */
    public function runControlled(string $businessDate, bool $dryRun = false, bool $recoverYesterday = false): array
    {
        $controls = app(FinancialControls::class);
        $date = $this->date($businessDate);
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($timezone)->toDateString();
        if (! $dryRun && ! $controls->enabled('daily_financial_cycle_enabled')) {
            throw new RuntimeException('The daily financial cycle is disabled. No wallet was credited.');
        }
        if (! $dryRun && $date->toDateString() !== $today) {
            $yesterday = CarbonImmutable::now($timezone)->subDay()->toDateString();
            if (! $recoverYesterday || $date->toDateString() !== $yesterday) {
                throw new RuntimeException('The daily cycle processes only the current business date. No earlier date was credited.');
            }
        }

        return $this->executeControlledPlan($date, $dryRun, function ($query): void {
            $this->excludeDemonstrationPurchases($query);
        }, 'Package ROI accrual', 'Package level commission accrual');
    }

    /**
     * Isolated verifier helper: process one member's approved purchases for a business date.
     * Still uses PackageIncomeAccrual posting paths. Does not change production gates.
     *
     * @return array{dry_run: bool, roi_records: int, commission_records: int, skipped: list<string>, roi_amount: string, commission_amount: string, roi: list<array<string,string>>, commissions: list<array<string,string>>}
     */
    public function runIsolatedForMember(string $businessDate, string $memberId, bool $dryRun = false): array
    {
        $date = $this->date($businessDate);

        return $this->executeControlledPlan(
            $date,
            $dryRun,
            function ($query) use ($memberId): void {
                $query->where('member_id', $memberId);
            },
            'Package ROI accrual',
            'Package level commission accrual'
        );
    }

    /**
     * Controlled historical recovery for an explicit Standard-package allowlist.
     * Does not process Tour / activation-gated packages. Does not accept future dates.
     * Daily today/yesterday restrictions remain unchanged on runControlled().
     *
     * @param  list<string>  $packageCodes
     * @return array{dry_run: bool, roi_records: int, commission_records: int, skipped: list<string>, roi_amount: string, commission_amount: string, roi: list<array<string,string>>, commissions: list<array<string,string>>}
     */
    public function runStandardHistorical(string $businessDate, bool $dryRun, array $packageCodes): array
    {
        $controls = app(FinancialControls::class);
        $date = $this->date($businessDate);
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        if ($date->greaterThan($today)) {
            throw new RuntimeException('Future business dates are not accepted for historical recovery. No wallet was credited.');
        }

        $packageCodes = array_values(array_unique(array_filter(array_map('strval', $packageCodes))));
        if ($packageCodes === []) {
            throw new RuntimeException('Historical recovery requires an explicit Standard package allowlist. No wallet was credited.');
        }

        $gated = app(PackageIncomeActivationGate::class)->gatedPackageCodes();
        $tourCode = PackageIncomeActivationGate::TOUR_CODE;
        foreach ($packageCodes as $code) {
            if ($code === $tourCode || in_array($code, $gated, true)) {
                throw new RuntimeException('Historical recovery refuses Tour/activation-gated package '.$code.'. No wallet was credited.');
            }
        }

        if (! $dryRun) {
            if ($controls->emergencyStopped()) {
                throw new RuntimeException('Emergency stop is on. Historical recovery credited nothing.');
            }
            if (! $controls->automaticPostingAllowed() && ! $controls->enabled('daily_financial_cycle_enabled')) {
                throw new RuntimeException('Financial automation is not posting. Historical recovery credited nothing.');
            }
            if (! $controls->enabled('daily_financial_cycle_enabled')) {
                throw new RuntimeException('The daily financial cycle is disabled. Historical recovery credited nothing.');
            }
        }

        return $this->executeControlledPlan(
            $date,
            $dryRun,
            function ($query) use ($packageCodes): void {
                $this->excludeDemonstrationPurchases($query);
                $query->whereIn('package_code', $packageCodes);
            },
            'Historical Standard package ROI recovery',
            'Historical Standard package level commission recovery',
            true
        );
    }

    /**
     * Explicit Tour recovery for one approved business date.
     * Distinct from Standard historical recovery (which always excludes Tour).
     * Requires Tour posting authorization and refuses dates before the activation floor.
     *
     * @return array{dry_run: bool, roi_records: int, commission_records: int, skipped: list<string>, roi_amount: string, commission_amount: string, roi: list<array<string,string>>, commissions: list<array<string,string>>}
     */
    public function runTourRecovery(string $businessDate, bool $dryRun): array
    {
        $controls = app(FinancialControls::class);
        $gate = app(PackageIncomeActivationGate::class);
        $tourCode = PackageIncomeActivationGate::TOUR_CODE;
        $date = $this->date($businessDate);
        $timezone = (string) config('deltasupport.package_income.timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($timezone)->startOfDay();

        if ($date->greaterThan($today)) {
            throw new RuntimeException('Future business dates are not accepted for Tour recovery. No wallet was credited.');
        }

        $floor = $gate->activationBusinessDate($tourCode);
        if ($floor === null) {
            throw new RuntimeException($tourCode.' activation floor is missing. Tour recovery credited nothing.');
        }
        if ($date->lessThan($floor)) {
            throw new RuntimeException(
                'Tour recovery refuses '.$date->toDateString().' because it is before the activation floor '.$floor->toDateString().'. No wallet was credited.'
            );
        }
        if (! $gate->tourPostingAuthorized()) {
            throw new RuntimeException($gate->tourPostingAuthorizationMessage().' Tour recovery credited nothing.');
        }

        if (! $dryRun) {
            if ($controls->emergencyStopped()) {
                throw new RuntimeException('Emergency stop is on. Tour recovery credited nothing.');
            }
            if (! $controls->automaticPostingAllowed() && ! $controls->enabled('daily_financial_cycle_enabled')) {
                throw new RuntimeException('Financial automation is not posting. Tour recovery credited nothing.');
            }
            if (! $controls->enabled('daily_financial_cycle_enabled')) {
                throw new RuntimeException('The daily financial cycle is disabled. Tour recovery credited nothing.');
            }
        }

        return $this->executeControlledPlan(
            $date,
            $dryRun,
            function ($query) use ($tourCode): void {
                $this->excludeDemonstrationPurchases($query);
                $query->where('package_code', $tourCode);
            },
            'Authorized Tour package ROI recovery',
            'Authorized Tour package level commission recovery',
            false
        );
    }

    /**
     * @param  callable(object): void  $constrain
     * @return array{dry_run: bool, roi_records: int, commission_records: int, skipped: list<string>, roi_amount: string, commission_amount: string, roi: list<array<string,string>>, commissions: list<array<string,string>>}
     */
    private function executeControlledPlan(
        CarbonImmutable $date,
        bool $dryRun,
        callable $constrain,
        string $roiReason,
        string $commissionReason,
        bool $excludeTour = false,
    ): array {
        $controls = app(FinancialControls::class);
        $calculateRoi = $dryRun || $controls->enabled('roi_calculation_enabled');
        $calculateLevel = $dryRun || $controls->enabled('level_calculation_enabled');
        if (! $dryRun && ! $calculateRoi && ! $calculateLevel) {
            throw new RuntimeException('ROI and level calculation are disabled. No wallet was credited.');
        }

        if ($dryRun) {
            $plan = $this->plan($date, $constrain);
            if ($excludeTour) {
                $tourCode = PackageIncomeActivationGate::TOUR_CODE;
                $plan['roi'] = array_values(array_filter(
                    $plan['roi'],
                    fn (array $row): bool => ($row['package_code'] ?? '') !== $tourCode
                ));
                $plan['commissions'] = array_values(array_filter(
                    $plan['commissions'],
                    fn (array $row): bool => ($row['package_code'] ?? '') !== $tourCode
                ));
            }

            $roiAmount = '0.0000';
            foreach ($plan['roi'] as $row) {
                $roiAmount = bcadd($roiAmount, (string) $row['amount'], 4);
            }
            $commissionAmount = '0.0000';
            foreach ($plan['commissions'] as $row) {
                $commissionAmount = bcadd($commissionAmount, (string) $row['amount'], 4);
            }

            return [
                'dry_run' => true,
                'roi_records' => $calculateRoi ? count($plan['roi']) : 0,
                'commission_records' => $calculateLevel ? count($plan['commissions']) : 0,
                'skipped' => $plan['skipped'],
                'roi_amount' => $calculateRoi ? $roiAmount : '0.0000',
                'commission_amount' => $calculateLevel ? $commissionAmount : '0.0000',
                'roi' => $calculateRoi ? $plan['roi'] : [],
                'commissions' => $calculateLevel ? $plan['commissions'] : [],
            ];
        }

        // Rule guard + business-date lock across plan + credit so Level Income
        // authorize/revoke/capture cannot change posting rules mid-run (any date).
        $locks = $this->businessDateLock->acquireForExecution($date->toDateString());

        try {
            $this->levelRules->clearCache();
            // Freeze authorized snapshot for this process before planning.
            $this->levelRules->authorizedVersion();
            $this->businessDateLock->refreshOwned($locks);
            $plan = $this->plan($date, $constrain);
            if ($excludeTour) {
                // Defense in depth for historical recovery only. Daily path may still post Tour when authorized.
                $tourCode = PackageIncomeActivationGate::TOUR_CODE;
                $plan['roi'] = array_values(array_filter(
                    $plan['roi'],
                    fn (array $row): bool => ($row['package_code'] ?? '') !== $tourCode
                ));
                $plan['commissions'] = array_values(array_filter(
                    $plan['commissions'],
                    fn (array $row): bool => ($row['package_code'] ?? '') !== $tourCode
                ));
            }

            // Re-assert ownership after planning and before the first wallet write.
            $this->businessDateLock->refreshOwned($locks);

            $creditRoi = $controls->enabled('roi_wallet_crediting_enabled');
            $creditLevel = $controls->enabled('level_wallet_crediting_enabled');
            $roi = 0;
            $commissions = 0;
            $postedRoiAmount = '0.0000';
            $postedCommissionAmount = '0.0000';
            $chunk = max(1, (int) config('deltasupport.package_income.chunk_size', 100));
            if ($calculateRoi) {
                foreach (array_chunk($plan['roi'], $chunk) as $rows) {
                    $this->businessDateLock->refreshOwned($locks);
                    foreach ($rows as $row) {
                        if ($this->creditRoi($row, $roiReason, $creditRoi, false)) {
                            $roi++;
                            if ($creditRoi) {
                                $postedRoiAmount = bcadd($postedRoiAmount, (string) $row['amount'], 4);
                            }
                        }
                    }
                }
            }
            if ($calculateLevel) {
                foreach (array_chunk($plan['commissions'], $chunk) as $rows) {
                    $this->businessDateLock->refreshOwned($locks);
                    foreach ($rows as $row) {
                        if ($this->creditCommission($row, $commissionReason, $creditLevel, false)) {
                            $commissions++;
                            if ($creditLevel) {
                                $postedCommissionAmount = bcadd($postedCommissionAmount, (string) $row['amount'], 4);
                            }
                        }
                    }
                }
            }

            return [
                'dry_run' => false,
                'roi_records' => $roi,
                'commission_records' => $commissions,
                'skipped' => $plan['skipped'],
                'roi_amount' => $postedRoiAmount,
                'commission_amount' => $postedCommissionAmount,
                'roi' => $plan['roi'],
                'commissions' => $plan['commissions'],
            ];
        } finally {
            $this->businessDateLock->releaseAll($locks);
        }
    }

    /**
     * Credit one business date. Refuses while package income is disabled.
     * It does not walk earlier dates.
     *
     * @return array{credited_roi: int, credited_commissions: int, skipped: list<string>}
     */
    public function accrue(string $businessDate): array
    {
        if (! $this->policy->enabled()) {
            throw new RuntimeException('Package income generation is disabled. No wallet was credited.');
        }

        $locks = $this->businessDateLock->acquireForExecution($businessDate);

        try {
            $this->levelRules->clearCache();
            $this->levelRules->authorizedVersion();
            $this->businessDateLock->refreshOwned($locks);
            $plan = $this->plan($this->date($businessDate));
            // Re-assert ownership after planning and before the first wallet write.
            $this->businessDateLock->refreshOwned($locks);
            $roi = 0;
            $commissions = 0;
            $chunk = max(1, (int) config('deltasupport.package_income.chunk_size', 100));
            foreach (array_chunk($plan['roi'], $chunk) as $rows) {
                $this->businessDateLock->refreshOwned($locks);
                foreach ($rows as $row) {
                    if ($this->creditRoi($row)) {
                        $roi++;
                    }
                }
            }
            foreach (array_chunk($plan['commissions'], $chunk) as $rows) {
                $this->businessDateLock->refreshOwned($locks);
                foreach ($rows as $row) {
                    if ($this->creditCommission($row)) {
                        $commissions++;
                    }
                }
            }

            return [
                'credited_roi' => $roi,
                'credited_commissions' => $commissions,
                'skipped' => $plan['skipped'],
            ];
        } finally {
            $this->businessDateLock->releaseAll($locks);
        }
    }

    /**
     * Credit one date for local-test purchases while production generation stays disabled.
     * An unmarked purchase or recipient refuses the whole run before any wallet write.
     *
     * @param  list<int>  $purchaseIds
     * @return array{credited_roi: int, credited_commissions: int, skipped: list<string>}
     */
    public function accruePurchases(string $businessDate, array $purchaseIds): array
    {
        $purchaseIds = $this->assertLocalPurchases($purchaseIds);
        $locks = $this->businessDateLock->acquireForExecution($businessDate);

        try {
            $this->levelRules->clearCache();
            $this->levelRules->authorizedVersion();
            $this->businessDateLock->refreshOwned($locks);
            $plan = $this->plan($this->date($businessDate), function ($query) use ($purchaseIds): void {
                $query->whereIn('id', $purchaseIds);
            });
            $this->assertPlannedRows($plan, $purchaseIds);
            // Re-assert ownership after planning and before the first wallet write.
            $this->businessDateLock->refreshOwned($locks);

            $roi = 0;
            $commissions = 0;
            $chunk = max(1, (int) config('deltasupport.package_income.chunk_size', 100));
            foreach (array_chunk($plan['roi'], $chunk) as $rows) {
                $this->businessDateLock->refreshOwned($locks);
                foreach ($rows as $row) {
                    if ($this->creditRoi($row, 'Local test package ROI accrual')) {
                        $roi++;
                    }
                }
            }
            foreach (array_chunk($plan['commissions'], $chunk) as $rows) {
                $this->businessDateLock->refreshOwned($locks);
                foreach ($rows as $row) {
                    if ($this->creditCommission($row, 'Local test package level commission accrual')) {
                        $commissions++;
                    }
                }
            }

            return [
                'credited_roi' => $roi,
                'credited_commissions' => $commissions,
                'skipped' => $plan['skipped'],
            ];
        } finally {
            $this->businessDateLock->releaseAll($locks);
        }
    }

    /**
     * @param  list<int>  $purchaseIds
     * @return array{date: string, roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}
     */
    public function previewPurchases(string $businessDate, array $purchaseIds): array
    {
        $purchaseIds = $this->assertLocalPurchases($purchaseIds);
        $date = $this->date($businessDate);
        $plan = $this->plan($date, function ($query) use ($purchaseIds): void {
            $query->whereIn('id', $purchaseIds);
        });
        $this->assertPlannedRows($plan, $purchaseIds);

        return [
            'date' => $date->toDateString(),
            'roi' => $plan['roi'],
            'commissions' => $plan['commissions'],
            'skipped' => $plan['skipped'],
        ];
    }

    /**
     * @param  list<int>  $purchaseIds
     * @return list<int>
     */
    private function assertLocalPurchases(array $purchaseIds): array
    {
        $purchaseIds = array_values(array_unique(array_map(intval(...), $purchaseIds)));
        if ($purchaseIds === []) {
            throw new RuntimeException('No local test purchase was selected. No wallet was credited.');
        }

        $marker = app(LocalTestMarker::class);
        $found = PackagePurchase::query()->whereIn('id', $purchaseIds)->get();
        if ($found->count() !== count($purchaseIds)) {
            throw new RuntimeException('A selected purchase does not exist. No wallet was credited.');
        }
        foreach ($found as $purchase) {
            if (! $marker->isPurchase($purchase)) {
                throw new RuntimeException('Refused. '.$purchase->member_id.' is not local test data. No wallet was credited.');
            }
        }

        return $purchaseIds;
    }

    /**
     * @param  array{roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}  $plan
     * @param  list<int>  $purchaseIds
     */
    private function assertPlannedRows(array $plan, array $purchaseIds): void
    {
        $marker = app(LocalTestMarker::class);
        $allowed = array_flip($marker->memberIds());
        foreach ([...$plan['roi'], ...$plan['commissions']] as $row) {
            if (! in_array((int) $row['purchase_id'], $purchaseIds, true)) {
                throw new RuntimeException('Refused. A purchase outside the local test set was planned. No wallet was credited.');
            }
            $email = Member::query()->where('member_id', $row['member_id'])->value('email');
            if (! isset($allowed[$row['member_id']]) || ! $marker->isEmail(is_string($email) ? $email : null)) {
                throw new RuntimeException('Refused. '.$row['member_id'].' is not a local test member. No wallet was credited.');
            }
            if (isset($row['from_member_id']) && ! isset($allowed[$row['from_member_id']])) {
                throw new RuntimeException('Refused. Source member '.$row['from_member_id'].' is not local test data. No wallet was credited.');
            }
        }
    }

    /**
     * @return array{roi: list<array<string, string>>, commissions: list<array<string, string>>, skipped: list<string>}
     */
    private function plan(CarbonImmutable $date, ?callable $constrain = null): array
    {
        $roi = [];
        $commissions = [];
        $skipped = [];
        if ($this->plan->integrityErrors() !== []) {
            $skipped[] = 'The 20-level rate chart failed its integrity check, so no commission was planned.';
        }
        $ratesReady = $this->plan->integrityErrors() === [];

        $recipients = [];
        $chunk = max(1, (int) config('deltasupport.package_income.chunk_size', 100));

        $query = PackagePurchase::query()
            ->where('status', PackagePurchase::APPROVED)
            ->whereNotNull('reviewed_at');
        if ($constrain !== null) {
            $constrain($query);
        }
        $query->chunkById($chunk, function ($purchases) use (&$roi, &$commissions, &$skipped, &$recipients, $date, $ratesReady): void {
                $packages = Package::query()->whereIn('id', $purchases->pluck('package_id')->filter()->all())->get()->keyBy('id');
                foreach ($purchases as $purchase) {
                    $this->planPurchase($purchase, $packages->get($purchase->package_id), $date, $ratesReady, $roi, $commissions, $skipped, $recipients);
                }
            });

        return ['roi' => $roi, 'commissions' => $commissions, 'skipped' => array_values(array_unique($skipped))];
    }

    /**
     * @param  list<array<string, string>>  $roi
     * @param  list<array<string, string>>  $commissions
     * @param  list<string>  $skipped
     * @param  array<string, bool>  $recipients
     */
    private function planPurchase(PackagePurchase $purchase, ?Package $package, CarbonImmutable $date, bool $ratesReady, array &$roi, array &$commissions, array &$skipped, array &$recipients): void
    {
        // Defense in depth for known package_id/package_code drift only.
        // Remap eligibility to the unique package_code catalog row. Do not invent behavior for blank codes.
        if ($package !== null
            && filled($purchase->package_code)
            && (string) $package->code !== (string) $purchase->package_code) {
            $matches = Package::query()->where('code', (string) $purchase->package_code)->get();
            if ($matches->count() !== 1) {
                $skipped[] = sprintf(
                    'Purchase %s package_id/code mismatch (%s vs %s); package_code catalog is missing or ambiguous. Skipped.',
                    (string) $purchase->id,
                    (string) $package->code,
                    (string) $purchase->package_code
                );

                return;
            }
            $skipped[] = sprintf(
                'Purchase %s package_id/code mismatch (%s vs %s); using package_code catalog for income eligibility.',
                (string) $purchase->id,
                (string) $package->code,
                (string) $purchase->package_code
            );
            $package = $matches->first();
        }

        $definition = $this->policy->definitionForPurchase($purchase, $date->toDateString());
        $originalFirst = $this->activation->originalFirstAccrualDate($purchase, $this->policy);
        if ($definition === null || $originalFirst === null) {
            return;
        }

        if ($this->activation->requiresActivation($purchase->package_code)
            && $this->activation->activationBusinessDate($purchase->package_code) === null) {
            $skipped[] = $purchase->package_code.' income activation date is missing. Forward-only posting is closed.';

            return;
        }

        if ($this->activation->requiresActivation($purchase->package_code)
            && ! $this->activation->tourPostingAuthorized()) {
            $skipped[] = $this->activation->tourPostingAuthorizationMessage();

            return;
        }

        $allowedFirst = $this->activation->firstAllowedIncomeDate($purchase, $this->policy);
        if ($allowedFirst === null) {
            return;
        }

        // Package-wise Auto ROI gate (does not affect Level Income).
        $autoRoiAllows = $package !== null && $this->autoRoi->allowsScheduledRoi($package);

        if ($autoRoiAllows
            && ! $date->lessThan($allowedFirst)
            && $this->policy->roiEligible($purchase, $package)
            && $this->policy->withinWindow($date, $originalFirst, $definition['roi_days'])) {
            $existingForDate = PackageRoiAccrual::query()
                ->where('package_purchase_id', $purchase->id)
                ->whereDate('business_date', $date->toDateString())
                ->first();
            if ($existingForDate?->status === 'accrued') {
                // Fully posted for this business date.
            } elseif (! $this->paymentControls->allowsRoi($purchase->member_id, $date->toDateString())) {
                // Recipient payment stop: skip calculation and credit; calendar day still consumes window.
                $skipped[] = $purchase->member_id.' ROI payment is stopped for '.$date->toDateString().'.';
            } else {
                $count = PackageRoiAccrual::query()->where('package_purchase_id', $purchase->id)->count();
                if ($count >= $definition['roi_days'] && $existingForDate === null) {
                    $skipped[] = $purchase->reference.' has already reached its ROI duration.';
                } else {
                    $creditedSum = (string) (PackageRoiAccrual::query()
                        ->where('package_purchase_id', $purchase->id)
                        ->where('status', 'accrued')
                        ->sum('amount') ?? '0');
                    $amount = \App\Support\PackageExactReturn::amountForBusinessDate(
                        $definition,
                        $date,
                        $originalFirst,
                        bcadd($creditedSum, '0', 4)
                    );
                    if (bccomp($amount, '0', 4) <= 0) {
                        $skipped[] = $purchase->reference.' has already reached its ROI return cap.';
                    } else {
                        $roi[] = [
                            'purchase_id' => (string) $purchase->id,
                            'reference' => 'PROI-'.$purchase->id.'-'.$date->format('Ymd'),
                            'member_id' => $purchase->member_id,
                            'package_code' => $purchase->package_code,
                            'package_name' => $purchase->package_name,
                            'business_date' => $date->toDateString(),
                            'amount' => $amount,
                        ];
                    }
                }
            }
        } elseif ($this->policy->roiEligible($purchase, $package)
            && $package !== null
            && ! $autoRoiAllows
            && ! $date->lessThan($allowedFirst)
            && $this->policy->withinWindow($date, $originalFirst, $definition['roi_days'])) {
            $skipped[] = $purchase->package_code.' Auto ROI is OFF for this package.';
        }

        if (! $ratesReady || ! $this->policy->levelSourceEligible($purchase, $package)) {
            if ($definition['commission_days'] === null && $package?->level_commission_eligible) {
                $skipped[] = $purchase->package_name.' commission duration is not approved.';
            }

            return;
        }
        $levelFirst = $this->policy->levelIncomeFirstAccrualDate($purchase, $definition);
        $levelAllowedFirst = $levelFirst;
        if ($this->activation->requiresActivation($purchase->package_code)) {
            $activationDate = $this->activation->activationBusinessDate($purchase->package_code);
            if ($activationDate === null) {
                return;
            }
            if ($levelAllowedFirst === null || $activationDate->greaterThan($levelAllowedFirst)) {
                $levelAllowedFirst = $activationDate;
            }
        }
        if ($levelFirst === null
            || $levelAllowedFirst === null
            || $date->lessThan($levelAllowedFirst)
            || ! $this->policy->withinWindow($date, $levelFirst, (int) $definition['commission_days'])) {
            return;
        }

        $source = Member::query()->where('member_id', $purchase->member_id)->first();
        if (! $source) {
            $skipped[] = $purchase->reference.' has no source member record.';

            return;
        }
        $this->commissionPlan($source, $purchase, $definition['commission_pool'], $date, $commissions, $skipped, $recipients);
    }

    /**
     * @param  list<array<string, string>>  $commissions
     * @param  list<string>  $skipped
     * @param  array<string, bool>  $recipients
     */
    private function commissionPlan(Member $source, PackagePurchase $purchase, string $pool, CarbonImmutable $date, array &$commissions, array &$skipped, array &$recipients): void
    {
        $cursor = $source->sponsor_id;
        $seen = [$source->member_id => true];

        for ($level = 1; $level <= ReferralLevelEligibility::MAX_LEVELS; $level++) {
            if (! filled($cursor) || isset($seen[$cursor])) {
                $skipped[] = 'Sponsor chain stopped at '.$source->member_id.' before level '.$level.'.';
                break;
            }
            $seen[$cursor] = true;
            if ($cursor === $this->policy->adminRootId()) {
                $skipped[] = 'Admin root receives no commission.';
                break;
            }
            $sponsor = Member::query()->where('member_id', $cursor)->first();
            if (! $sponsor) {
                $skipped[] = 'Sponsor '.$cursor.' has no member record, so no further level was paid.';
                break;
            }
            $next = $sponsor->sponsor_id;
            $businessDate = $date->toDateString();
            $unlocked = $this->eligibility->forMember($sponsor->member_id, $purchase, $businessDate)['unlocked_levels'];
            $eligible = $recipients[$sponsor->member_id] ??= $this->recipientEligible($sponsor->member_id);
            $paymentAllowed = $this->paymentControls->allowsLevel($sponsor->member_id, $businessDate);
            if ($eligible && $unlocked >= $level && $paymentAllowed && $sponsor->member_id !== $this->policy->adminRootId()) {
                $existingForDate = PackageLevelAccrual::query()
                    ->where('package_purchase_id', $purchase->id)
                    ->where('member_id', $sponsor->member_id)
                    ->whereDate('business_date', $businessDate)
                    ->first();
                if ($existingForDate?->status === 'accrued') {
                    // Fully posted for this purchase, recipient, and business date.
                } else {
                    $rate = $this->levelRules->rateForLevelForPurchase($purchase, $businessDate, (int) $level)
                        ?? CommissionPlan::RATE_BY_LEVEL[$level];
                    $amount = $this->policy->levelAmountForPurchase($pool, (int) $level, $purchase, $businessDate);
                    if ($amount !== null && bccomp($amount, '0', 4) === 1) {
                        $commissions[] = [
                            'purchase_id' => (string) $purchase->id,
                            'reference' => 'PLVL-'.$purchase->id.'-'.$sponsor->member_id.'-'.$date->format('Ymd'),
                            'member_id' => $sponsor->member_id,
                            'from_member_id' => $source->member_id,
                            'from_member_name' => $source->member_name,
                            'level' => (string) $level,
                            'package_code' => $purchase->package_code,
                            'package_name' => $purchase->package_name,
                            'business_date' => $businessDate,
                            'pool' => $pool,
                            'rate' => $rate,
                            'amount' => $amount,
                        ];
                    }
                }
            } else {
                if (! $paymentAllowed) {
                    $skipped[] = $sponsor->member_id.' Level Income payment is stopped for '.$date->toDateString().'.';
                } else {
                    $skipped[] = $sponsor->member_id.' was not paid at level '.$level.'.';
                }
                // Continue upline traversal — recipient stop does not suppress other uplines.
            }
            $cursor = $next;
        }
    }

    private function recipientEligible(string $memberId): bool
    {
        if ($memberId === $this->policy->adminRootId()) {
            return false;
        }

        return Member::query()
            ->where('member_id', $memberId)
            ->whereExists(function ($query): void {
                $this->eligibility->qualifyingPurchaseConstraint($query);
            })
            ->exists();
    }

    /**
     * @param  array<string, string>  $row
     */
    /**
     * @param  array<string, string>  $row
     */
    private function creditRoi(array $row, string $reason = 'Package ROI accrual', bool $creditWallet = true, bool $allowDemo = true): bool
    {
        return DB::transaction(function () use ($row, $reason, $creditWallet, $allowDemo): bool {
            $member = Member::query()->where('member_id', $row['member_id'])->lockForUpdate()->first();
            if (! $member || (! $allowDemo && app(LocalTestMarker::class)->isEmail($member->email))) {
                return false;
            }
            if (! $this->paymentControls->allowsRoi($member->member_id, (string) $row['business_date'])) {
                return false;
            }

            $key = $row['purchase_id'].'|'.$row['business_date'];
            $existing = DB::table('package_roi_accruals')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                return $creditWallet && $existing->status === 'calculated'
                    ? $this->postRoiWallet($member, $row, $reason, (int) $existing->id)
                    : false;
            }

            $inserted = DB::table('package_roi_accruals')->insertOrIgnore([
                'reference' => $row['reference'],
                'idempotency_key' => $key,
                'package_purchase_id' => $row['purchase_id'],
                'member_id' => $member->member_id,
                'member_name' => $member->member_name,
                'package_code' => $row['package_code'],
                'package_name' => $row['package_name'],
                'business_date' => $row['business_date'],
                'amount' => $row['amount'],
                'status' => 'calculated',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted !== 1 || ! $creditWallet) {
                return $inserted === 1;
            }

            $id = (int) DB::table('package_roi_accruals')->where('idempotency_key', $key)->value('id');

            return $this->postRoiWallet($member, $row, $reason, $id);
        });
    }

    /**
     * @param  array<string, string>  $row
     */
    private function postRoiWallet(Member $member, array $row, string $reason, int $accrualId): bool
    {
        $locked = DB::table('package_roi_accruals')->where('id', $accrualId)->lockForUpdate()->first();
        if (! $locked || $locked->status === 'accrued') {
            return false;
        }

        $movement = app(SpendableWallet::class)->credit($member, (string) $row['amount']);
        $member->save();
        $accrualUpdate = [
            'status' => 'accrued',
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('package_roi_accruals', 'credited_wallet')) {
            $accrualUpdate['credited_wallet'] = 'working';
        }
        DB::table('package_roi_accruals')->where('id', $accrualId)->update($accrualUpdate);
        $this->ledger->append(
            WalletLedgerDirection::CREDIT,
            $member->member_id,
            'working',
            $row['amount'],
            $row['reference'],
            $row['reference'],
            $reason,
            (int) $row['purchase_id'],
            $movement['opening'],
            $movement['closing']
        );

        return true;
    }

    /**
     * @param  array<string, string>  $row
     */
    /**
     * @param  array<string, string>  $row
     */
    private function creditCommission(array $row, string $reason = 'Package level commission accrual', bool $creditWallet = true, bool $allowDemo = true): bool
    {
        return DB::transaction(function () use ($row, $reason, $creditWallet, $allowDemo): bool {
            $member = Member::query()->where('member_id', $row['member_id'])->lockForUpdate()->first();
            if (! $member || $member->member_id === $this->policy->adminRootId() || (! $allowDemo && app(LocalTestMarker::class)->isEmail($member->email))) {
                return false;
            }
            if (! $this->paymentControls->allowsLevel($member->member_id, (string) $row['business_date'])) {
                return false;
            }

            $key = $row['purchase_id'].'|'.$row['member_id'].'|'.$row['business_date'];
            $existing = DB::table('package_level_accruals')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                return $creditWallet && $existing->status === 'calculated'
                    ? $this->postCommissionWallet($member, $row, $reason, (int) $existing->id)
                    : false;
            }

            $inserted = DB::table('package_level_accruals')->insertOrIgnore([
                'reference' => $row['reference'],
                'idempotency_key' => $key,
                'accrual_type' => 'base',
                'package_purchase_id' => $row['purchase_id'],
                'member_id' => $member->member_id,
                'member_name' => $member->member_name,
                'from_member_id' => $row['from_member_id'],
                'from_member_name' => $row['from_member_name'],
                'level' => $row['level'],
                'package_code' => $row['package_code'],
                'package_name' => $row['package_name'],
                'business_date' => $row['business_date'],
                'pool_amount' => $row['pool'],
                'rate_percentage' => $row['rate'],
                'amount' => $row['amount'],
                'status' => 'calculated',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted !== 1 || ! $creditWallet) {
                return $inserted === 1;
            }

            $id = (int) DB::table('package_level_accruals')->where('idempotency_key', $key)->value('id');

            return $this->postCommissionWallet($member, $row, $reason, $id);
        });
    }

    /**
     * @param  array<string, string>  $row
     */
    private function postCommissionWallet(Member $member, array $row, string $reason, int $accrualId): bool
    {
        $locked = DB::table('package_level_accruals')->where('id', $accrualId)->lockForUpdate()->first();
        if (! $locked || $locked->status === 'accrued') {
            return false;
        }

        $movement = app(SpendableWallet::class)->credit($member, (string) $row['amount']);
        $member->save();
        DB::table('package_level_accruals')->where('id', $accrualId)->update([
            'status' => 'accrued',
            'updated_at' => now(),
        ]);
        $this->ledger->append(
            WalletLedgerDirection::CREDIT,
            $member->member_id,
            'working',
            $row['amount'],
            $row['reference'],
            $row['reference'],
            $reason,
            (int) $row['purchase_id'],
            $movement['opening'],
            $movement['closing']
        );

        return true;
    }

    private function date(string $businessDate): CarbonImmutable
    {
        return CarbonImmutable::parse($businessDate, config('deltasupport.package_income.timezone'))->startOfDay();
    }
}
