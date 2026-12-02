<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PremiumPackageIdMismatchRemediation;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Separately gated missed Premium Level Income posting into the Unified Wallet.
 * Uses historical as-of unlock/recipient eligibility. Never enables VIP Level Income.
 */
class PostPremiumMissedLevelIncomeRecovery extends Command
{
    protected $signature = 'financial:post-premium-missed-level-income
        {--preview : Show missed amounts without posting}
        {--as-of= : Asia/Kolkata business date inclusive end}
        {--confirm= : Must equal post-premium-missed-level-income}
        {--force-admin= : Admin user id}';

    protected $description = 'Post missed Premium Level Income for purchases 8/12/25 into the Unified Wallet (gated).';

    public function handle(PremiumPackageIdMismatchRemediation $remediation): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $this->line(json_encode($remediation->previewMissedLevelIncome($this->option('as-of') ?: null), JSON_PRETTY_PRINT));
            $this->warn(
                'Preview only. Pass --confirm='.PremiumPackageIdMismatchRemediation::POSTING_CONFIRM
                .' after premium_package_id_mismatch.recovery_posting_authorized=true.'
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
            $result = $remediation->postMissedLevelIncome(
                $admin,
                (string) $this->option('confirm'),
                $this->option('as-of') ?: null
            );
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT));
        $this->warn('Working-wallet credits only. VIP Level Income and Associate Commission were not enabled. Re-run is idempotent.');

        return self::SUCCESS;
    }
}
