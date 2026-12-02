<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PremiumThousandRoiProspectiveCorrection;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Gated write of prospective ROI overlays for purchases 8/12/25.
 * Does not credit wallets or rewrite historical accruals/terms.
 */
class ApplyPremiumThousandRoiProspective extends Command
{
    protected $signature = 'financial:apply-premium-1000-roi-prospective
        {--confirm= : Must equal apply-premium-1000-roi-prospective}
        {--force-admin= : Admin user id}
        {--preview : Force preview only}';

    protected $description = 'Apply gated prospective Premium 1000 ROI overlays (3.3333 from 2026-12-03). No wallet posting.';

    public function handle(PremiumThousandRoiProspectiveCorrection $correction): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $this->call('financial:preview-premium-1000-roi-prospective', ['--json' => true]);
            $this->warn(
                'Preview only. Pass --confirm='.PremiumThousandRoiProspectiveCorrection::CONFIRM
                .' after premium_1000_roi_prospective_correction_authorized=true.'
            );

            return self::SUCCESS;
        }

        $admin = $this->admin();
        if ($admin === null) {
            $this->error('No admin user available. No change was made.');

            return self::FAILURE;
        }

        try {
            $result = $correction->apply($admin, (string) $this->option('confirm'));
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Created overlays for: '.implode(', ', $result['created'] ?: ['(none)']));
        if ($result['skipped'] !== []) {
            $this->info('Already present (skipped): '.implode(', ', $result['skipped']));
        }
        $this->warn('No wallets credited. Historical accruals/terms unchanged. Scheduler uses overlays from 2026-12-03.');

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
