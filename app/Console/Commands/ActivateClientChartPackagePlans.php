<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClientChartPlanActivation;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Future-only client-chart plan activation. Inactive until activation_authorized=true
 * and matching confirm token. Never remediates historical null entitlements.
 */
class ActivateClientChartPackagePlans extends Command
{
    protected $signature = 'financial:activate-client-chart-plans
        {--preview : Show proposed changes without mutating}
        {--confirm= : Must equal activate-client-chart-exact-return-plans}
        {--keep-catalog-prices : Do not overwrite package catalog prices with chart prices}
        {--force-admin= : Admin user id}';

    protected $description = 'Authorize client-chart exact-return plans for FUTURE purchases only (gated; inactive by default).';

    public function handle(ClientChartPlanActivation $activation): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $preview = $activation->preview();
            $this->line(json_encode($preview, JSON_PRETTY_PRINT));
            if (! $this->option('confirm')) {
                $this->warn('Preview only. Pass --confirm='.ClientChartPlanActivation::CONFIRM.' after written approval and activation_authorized=true.');
            }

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
            $result = $activation->activateFutureOnly(
                $admin,
                (string) $this->option('confirm'),
                ! (bool) $this->option('keep-catalog-prices')
            );
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Activation failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Activated for future purchases: '.implode(', ', $result['activated']));
        $this->info('Excluded / skipped: '.implode(', ', $result['skipped']));
        $this->warn('Historical entitlements were not rewritten. Missing ROI remediation remains preview-only.');

        return self::SUCCESS;
    }
}
