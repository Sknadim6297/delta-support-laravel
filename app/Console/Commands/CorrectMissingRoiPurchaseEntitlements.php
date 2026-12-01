<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PackageMissingRoiPurchaseRemediation;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Gated ROI entitlement overlays for the 20 audited null-ROI purchases.
 * Does not rewrite immutable term rows and does not credit wallets.
 */
class CorrectMissingRoiPurchaseEntitlements extends Command
{
    protected $signature = 'financial:correct-missing-roi-purchase-entitlements
        {--preview : Show proposed entitlement overlays without mutating}
        {--confirm= : Must equal correct-missing-roi-purchase-entitlements}
        {--force-admin= : Admin user id}';

    protected $description = 'Create audited ROI entitlement overlays for the 20 missing-ROI purchases (gated).';

    public function handle(PackageMissingRoiPurchaseRemediation $remediation): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $this->line(json_encode($remediation->preview(), JSON_PRETTY_PRINT));
            $this->warn(
                'Preview only. Pass --confirm='.PackageMissingRoiPurchaseRemediation::ENTITLEMENT_CONFIRM
                .' after roi_entitlement_correction_authorized=true.'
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

        $this->info('ROI entitlement overlays created for purchase IDs: '.implode(', ', $result['created'] ?: ['(none)']));
        if ($result['skipped'] !== []) {
            $this->info('Already corrected (skipped): '.implode(', ', $result['skipped']));
        }
        $this->warn('Immutable term rows and wallets were not changed. Missed ROI posting remains separately gated.');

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
