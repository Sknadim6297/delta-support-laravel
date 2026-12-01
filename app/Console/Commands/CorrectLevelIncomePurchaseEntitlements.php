<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClientChartLevelIncomePurchaseRemediation;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Gated entitlement overlays for verified missing Gold/Premium Level Income.
 * Does not rewrite immutable term rows and does not credit wallets.
 */
class CorrectLevelIncomePurchaseEntitlements extends Command
{
    protected $signature = 'financial:correct-level-income-purchase-entitlements
        {--preview : Show proposed entitlement overlays without mutating}
        {--confirm= : Must equal correct-level-income-purchase-entitlements}
        {--force-admin= : Admin user id}';

    protected $description = 'Create audited Level Income entitlement overlays for affected Gold/Premium purchases (gated).';

    public function handle(ClientChartLevelIncomePurchaseRemediation $remediation): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $this->line(json_encode($remediation->preview(), JSON_PRETTY_PRINT));
            $this->warn(
                'Preview only. Pass --confirm='.ClientChartLevelIncomePurchaseRemediation::ENTITLEMENT_CONFIRM
                .' after level_income_entitlement_correction_authorized=true.'
            );

            return self::SUCCESS;
        }

        $admin = $this->admin();
        if ($admin === null) {
            $this->error('No admin user available. No change was made.');

            return self::FAILURE;
        }

        try {
            $result = $remediation->applyEntitlementCorrections($admin, (string) $this->option('confirm'));
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Entitlement overlays created for purchase IDs: '.implode(', ', $result['created'] ?: ['(none)']));
        if ($result['skipped'] !== []) {
            $this->info('Already corrected (skipped): '.implode(', ', $result['skipped']));
        }
        $this->warn('Immutable term rows and wallets were not changed. Missed-income posting remains separately gated.');

        return self::SUCCESS;
    }

    private function admin(): ?User
    {
        if ($this->option('force-admin')) {
            return User::query()->whereKey((int) $this->option('force-admin'))->first();
        }

        return User::query()->where('is_admin', true)->orderBy('id')->first();
    }
}
