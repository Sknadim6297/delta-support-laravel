<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PackageMissingRoiPurchaseRemediation;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Separately gated missed ROI posting into the Unified Wallet.
 * Requires prior entitlement overlays. Never rewrites term snapshots.
 */
class PostMissingRoiMissedAccruals extends Command
{
    protected $signature = 'financial:post-missing-roi-missed-accruals
        {--preview : Show missed amounts without posting}
        {--as-of= : Business date YYYY-MM-DD}
        {--confirm= : Must equal post-missing-roi-missed-accruals}
        {--force-admin= : Admin user id}';

    protected $description = 'Post missed ROI for entitlement-corrected purchases into the Unified Wallet (gated).';

    public function handle(PackageMissingRoiPurchaseRemediation $remediation): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $this->line(json_encode($remediation->preview($this->option('as-of') ?: null), JSON_PRETTY_PRINT));
            $this->warn(
                'Preview only. Pass --confirm='.PackageMissingRoiPurchaseRemediation::POSTING_CONFIRM
                .' after roi_missed_posting_authorized=true.'
            );

            return self::SUCCESS;
        }

        $admin = null;
        if ($this->option('force-admin')) {
            $admin = User::query()->whereKey((int) $this->option('force-admin'))->first();
        }
        $admin ??= User::query()->where('is_admin', true)->orderBy('id')->first();
        if ($admin === null) {
            $this->error('No admin user available. No change was made.');

            return self::FAILURE;
        }

        try {
            $result = $remediation->postMissedRoi(
                $admin,
                (string) $this->option('confirm'),
                $this->option('as-of') ?: null
            );
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT));
        $this->warn('Scheduler settings were not changed. Re-run is idempotent via accrual keys.');

        return self::SUCCESS;
    }
}
