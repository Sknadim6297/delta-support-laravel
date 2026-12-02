<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PremiumPackageIdMismatchRemediation;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Gated package_id repair for confirmed Premium↔VIP mismatches.
 * Does not credit wallets, rewrite terms, or enable VIP Level Income.
 */
class CorrectPremiumPackageIdMismatches extends Command
{
    protected $signature = 'financial:correct-premium-package-id-mismatches
        {--preview : Show dependency audit without mutating}
        {--confirm= : Must equal correct-premium-package-id-mismatches}
        {--force-admin= : Admin user id}';

    protected $description = 'Correct package_id VIP→Premium for allowlisted historical Premium purchases (gated).';

    public function handle(PremiumPackageIdMismatchRemediation $remediation): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $this->line(json_encode($remediation->previewCorrection(), JSON_PRETTY_PRINT));
            $this->warn(
                'Preview only. Pass --confirm='.PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM
                .' after premium_package_id_mismatch.correction_authorized=true.'
            );

            return self::SUCCESS;
        }

        $admin = $this->admin();
        if ($admin === null) {
            $this->error('No admin user available. No change was made.');

            return self::FAILURE;
        }

        try {
            $result = $remediation->applyCorrections($admin, (string) $this->option('confirm'));
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Corrected purchase IDs: '.implode(', ', $result['corrected'] ?: ['(none)']));
        if ($result['already'] !== []) {
            $this->info('Already corrected / already Premium: '.implode(', ', $result['already']));
        }
        if ($result['skipped'] !== []) {
            $this->warn('Skipped: '.implode(', ', $result['skipped']));
        }
        $this->warn('ROI accruals, Gold LI, wallets, terms, and VIP Level Income settings were not changed. Missed Premium LI posting remains unauthorized.');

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
