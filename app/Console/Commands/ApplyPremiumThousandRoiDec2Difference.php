<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PremiumThousandRoiDec2DifferenceAdjustment;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class ApplyPremiumThousandRoiDec2Difference extends Command
{
    protected $signature = 'financial:apply-premium-1000-roi-dec2-difference
        {--confirm= : Must equal apply-premium-1000-roi-dec2-difference}
        {--force-admin= : Admin user id}
        {--preview : Force preview only}';

    protected $description = 'Post gated one-time Dec 2 Premium 1000 ROI difference (0.8333) into Working Wallet. Preserves original 2.5000 rows.';

    public function handle(PremiumThousandRoiDec2DifferenceAdjustment $adjustment): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $this->call('financial:preview-premium-1000-roi-dec2-difference', ['--json' => true]);
            $this->warn(
                'Preview only. Pass --confirm='.PremiumThousandRoiDec2DifferenceAdjustment::CONFIRM
                .' after premium_1000_roi_dec2_difference_authorized=true.'
            );

            return self::SUCCESS;
        }

        $admin = $this->admin();
        if ($admin === null) {
            $this->error('No admin user available. No wallet was credited.');

            return self::FAILURE;
        }

        try {
            $result = $adjustment->apply($admin, (string) $this->option('confirm'));
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Posted Dec 2 differences for: '.implode(', ', $result['posted'] ?: ['(none)']));
        if ($result['skipped'] !== []) {
            $this->info('Already posted (skipped): '.implode(', ', $result['skipped']));
        }
        $this->info('Total credited: '.$result['total_credited']);
        $this->warn('Original Dec 2 accruals/ledgers preserved. Prospective overlay from 2026-12-03 unchanged.');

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
