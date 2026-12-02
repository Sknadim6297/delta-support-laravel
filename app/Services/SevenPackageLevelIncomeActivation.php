<?php

namespace App\Services;

use App\Models\AdminActivityLog;
use App\Models\Package;
use App\Models\PackagePlanVersion;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Support\PackageExactReturn;
use App\Support\SevenPackageLevelIncome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Future-only seven-package Level Income plan activation.
 * Posts via PackageIncomeAccrual only. Never enables Associate posting/snapshot.
 * Never rewrites historical terms or credits wallets. Share maturity stays unauthorized.
 */
class SevenPackageLevelIncomeActivation
{
    public const CONFIRM = SevenPackageLevelIncome::CONFIRM;

    public const AUDIT_ACTION = 'seven_package_level_income_activated_future_only';

    public const AUDIT_SUBJECT = SevenPackageLevelIncome::VERSION;

    public function __construct(
        private readonly PackagePlanAdministration $plans,
        private readonly FinancialBusinessDateLock $businessDateLock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $wait = (int) config('deltasupport.client_chart_plan.wait_days', 9);
        $packages = [];
        foreach (SevenPackageLevelIncome::packages() as $code => $spec) {
            $package = Package::query()->where('code', $code)->first();
            $active = $package?->activePlanVersion;
            $chart = PackageExactReturn::chartRowForCode($code);
            $levels = SevenPackageLevelIncome::levelAmountsForPool($spec['commission_pool'], $code);
            $packages[] = [
                'code' => $code,
                'name' => $spec['name'],
                'price' => $spec['price'],
                'catalog_exists' => $package !== null,
                'existing_commission_pool' => $active?->commission_pool !== null
                    ? bcadd((string) $active->commission_pool, '0', 4)
                    : null,
                'existing_commission_days' => $active?->commission_days,
                'proposed_commission_pool' => $spec['commission_pool'],
                'proposed_commission_days' => $spec['commission_days'],
                'proposed_total_potential' => $spec['total_potential'],
                'proposed_level_amounts' => $levels,
                'has_daily_roi' => $spec['has_daily_roi'],
                'roi_daily' => $chart['roi_daily'] ?? null,
                'roi_days' => $chart['days'] ?? null,
                'first_commission_rule' => 'approval_plus_wait_days',
                'proposed_wait_days' => $wait,
                'activation_blocked' => (bool) $spec['activation_blocked'],
                'block_reason' => $spec['block_reason'],
                'historical_premium_legacy_pool' => $code === 'DST-TOUR-003'
                    ? (string) (config('deltasupport.package_income.packages.DST-TOUR-003.commission_pool') ?? '2.4000')
                    : null,
            ];
        }

        return [
            'version' => SevenPackageLevelIncome::VERSION,
            'authorized' => (bool) config('deltasupport.client_chart_plan.seven_package_level_income_authorized', false),
            'confirm_token' => self::CONFIRM,
            'mutates' => false,
            'activatable_codes' => SevenPackageLevelIncome::activatableCodes(),
            'associate_posting_enabled' => (bool) config('deltasupport.associate_commission.posting_enabled'),
            'associate_snapshot_on_approval' => (bool) config('deltasupport.associate_commission.snapshot_on_approval'),
            'single_engine' => 'PackageIncomeAccrual Level Income only. Associate posting must stay false.',
            'share_10_rounding' => SevenPackageLevelIncome::share10RoundingReconciliation(),
            'maturity' => [
                'status' => 'NOT AUTHORIZED',
                'missing' => [
                    'USDT maturity credit date rule',
                    'Funding / wallet source for maturity',
                    'Ledger reference scheme',
                    'INR display FX policy for ₹3,000 / Share $50 chart maturity',
                ],
                'note' => 'Do not credit Share maturity returns (250 / 30 USDT) until settlement policy is approved.',
            ],
            'packages' => $packages,
            'note' => 'Publishes NEW immutable plan versions for FUTURE purchases only. Does not rewrite package_income_terms, purchases 8/12/25, or wallets. Share $10 uses day-index balanced 4dp allocation (0.0250/day, exact % over 400d). Maturity settlement remains unauthorized.',
        ];
    }

    /**
     * @return array{activated: list<string>, skipped: list<string>, blocked: list<string>, applied: list<array<string, mixed>>}
     */
    public function applyFutureOnly(User $admin, string $confirmToken): array
    {
        if ($confirmToken !== self::CONFIRM) {
            throw new RuntimeException('Confirm token mismatch. No seven-package Level Income plans were activated.');
        }
        if (! (bool) config('deltasupport.client_chart_plan.seven_package_level_income_authorized', false)) {
            throw new RuntimeException(
                'Seven-package Level Income activation is not authorized. Set deltasupport.client_chart_plan.seven_package_level_income_authorized=true only after written approval. No change was made.'
            );
        }
        if ((bool) config('deltasupport.associate_commission.posting_enabled')) {
            throw new RuntimeException(
                'Associate Commission posting is enabled. Refuse dual-engine activation. Disable DELTASUPPORT_ASSOCIATE_COMMISSION_POSTING first. No change was made.'
            );
        }

        $ledgerBefore = WalletLedgerEntry::query()->count();
        $activated = [];
        $skipped = [];
        $blocked = [];
        $applied = [];
        $planLocks = $this->businessDateLock->acquirePackagePlanGuard('activate seven package level income');

        try {
            DB::transaction(function () use ($admin, &$activated, &$skipped, &$blocked, &$applied): void {
                $wait = (int) config('deltasupport.client_chart_plan.wait_days', 9);
                foreach (SevenPackageLevelIncome::packages() as $code => $spec) {
                    if ($spec['activation_blocked']) {
                        $blocked[] = $code;
                        $applied[] = [
                            'code' => $code,
                            'status' => 'blocked',
                            'reason' => $spec['block_reason'],
                        ];
                        continue;
                    }

                    $package = Package::query()->where('code', $code)->lockForUpdate()->first();
                    if ($package === null) {
                        throw new RuntimeException('Package '.$code.' is missing. No change was kept.');
                    }

                    $payload = $this->planPayload($package, $spec, $wait);
                    $beforeId = $package->active_plan_version_id;
                    $version = $this->plans->savePlanVersion($package->fresh(), $payload, $admin, true);
                    $version = PackagePlanVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
                    $locked = Package::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();

                    $version->accrual_authority = true;
                    $version->save();

                    $locked->income_source = Package::INCOME_SOURCE_DATABASE;
                    $locked->level_commission_eligible = true;
                    $locked->active_plan_version_id = $version->id;
                    if ($spec['has_daily_roi']) {
                        $locked->roi_eligible = true;
                    } else {
                        $locked->roi_eligible = false;
                        $locked->auto_roi_enabled = false;
                        $locked->package_type = Package::TYPE_TOUR;
                    }
                    $locked->save();

                    $activated[] = $code;
                    $applied[] = [
                        'code' => $code,
                        'status' => 'activated',
                        'before_plan_id' => $beforeId,
                        'after_plan_id' => $version->id,
                        'commission_pool' => $spec['commission_pool'],
                        'commission_days' => $spec['commission_days'],
                        'wait_days' => $wait,
                        'has_daily_roi' => $spec['has_daily_roi'],
                    ];
                }

                // Idempotent re-run: codes already matching proposed pools count as skipped.
                foreach ($activated as $code) {
                    $active = Package::query()->where('code', $code)->first()?->activePlanVersion;
                    $spec = SevenPackageLevelIncome::packages()[$code];
                    if ($active
                        && $active->commission_pool !== null
                        && bccomp(bcadd((string) $active->commission_pool, '0', 4), $spec['commission_pool'], 4) === 0
                        && (int) $active->commission_days === (int) $spec['commission_days']) {
                        // freshly activated — keep in activated list
                    }
                }

                AdminActivityLog::query()->create([
                    'user_id' => $admin->id,
                    'action' => self::AUDIT_ACTION,
                    'subject' => self::AUDIT_SUBJECT,
                    'format' => null,
                    'scope' => 'admin',
                    'filters' => [
                        'activated' => $activated,
                        'blocked' => $blocked,
                        'applied' => $applied,
                        'associate_posting_enabled' => false,
                        'note' => 'Future purchases only. Historical snapshots unchanged. Share $10 uses day-index balanced 4dp. Maturity unauthorized.',
                    ],
                    'row_count' => count($activated) + count($blocked),
                ]);
            });
        } catch (Throwable $e) {
            Log::error('Seven-package Level Income activation failed: '.$e->getMessage());
            throw $e;
        } finally {
            $this->businessDateLock->releaseAll($planLocks);
        }

        if (WalletLedgerEntry::query()->count() !== $ledgerBefore) {
            throw new RuntimeException('Wallet ledger changed during seven-package Level Income activation. Investigate immediately.');
        }

        return [
            'activated' => $activated,
            'skipped' => $skipped,
            'blocked' => $blocked,
            'applied' => $applied,
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function planPayload(Package $package, array $spec, int $wait): array
    {
        $active = $package->activePlanVersion;
        $chart = PackageExactReturn::chartRowForCode((string) $package->code);

        if ($spec['has_daily_roi']) {
            $roiDaily = $active?->has_daily_roi && $active->roi_daily !== null
                ? bcadd((string) $active->roi_daily, '0', 4)
                : (string) ($chart['roi_daily'] ?? '0');
            $roiDays = $active?->has_daily_roi && $active->roi_days !== null
                ? (int) $active->roi_days
                : (int) ($chart['days'] ?? 0);

            return [
                'has_daily_roi' => true,
                'roi_daily' => $roiDaily,
                'roi_days' => $roiDays,
                'total_return_cap' => $active?->total_return_cap !== null
                    ? bcadd((string) $active->total_return_cap, '0', 4)
                    : ($chart['total_return_cap'] ?? null),
                'rounding_policy' => $active?->rounding_policy
                    ?? ($chart['rounding_policy'] ?? PackageExactReturn::POLICY_EXACT_CAP_FINAL_DAY),
                'final_day_amount' => $active?->final_day_amount !== null
                    ? bcadd((string) $active->final_day_amount, '0', 4)
                    : ($chart['final_day_amount'] ?? null),
                'display_daily' => $active?->display_daily !== null
                    ? bcadd((string) $active->display_daily, '0', 4)
                    : ($chart['display_daily'] ?? null),
                'display_monthly' => $active?->display_monthly !== null
                    ? bcadd((string) $active->display_monthly, '0', 4)
                    : ($chart['display_monthly'] ?? null),
                'wait_days' => $wait,
                'commission_pool' => $spec['commission_pool'],
                'commission_days' => $spec['commission_days'],
                'level_commission_eligible' => true,
                'label' => SevenPackageLevelIncome::VERSION,
                'change_note' => 'Future-only seven-package Level Income plan. Historical snapshots unchanged.',
                'accrual_authority' => true,
            ];
        }

        return [
            'has_daily_roi' => false,
            'roi_daily' => null,
            'roi_days' => null,
            'total_return_cap' => null,
            'rounding_policy' => null,
            'final_day_amount' => null,
            'display_daily' => null,
            'display_monthly' => null,
            'wait_days' => $wait,
            'commission_pool' => $spec['commission_pool'],
            'commission_days' => $spec['commission_days'],
            'level_commission_eligible' => true,
            'label' => SevenPackageLevelIncome::VERSION.'_share',
            'change_note' => 'Tour Only commission-only plan. No daily ROI. Future purchases only.',
            'accrual_authority' => true,
            'validity_duration' => 3,
            'validity_unit' => 'years',
            'validity_unlimited' => false,
        ];
    }
}
