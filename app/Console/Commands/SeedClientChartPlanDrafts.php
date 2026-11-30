<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClientChartPlanActivation;
use Illuminate\Console\Command;

/**
 * Seeds inactive client-chart exact-return draft versions.
 * Does not authorize accrual, flip income_source, or credit wallets.
 */
class SeedClientChartPlanDrafts extends Command
{
    protected $signature = 'packages:seed-client-chart-drafts {--force-admin= : Admin user id}';

    protected $description = 'Create draft client_chart_exact_return_v1 versions without activating financial terms.';

    public function handle(ClientChartPlanActivation $activation): int
    {
        $admin = null;
        if ($this->option('force-admin')) {
            $admin = User::query()->whereKey((int) $this->option('force-admin'))->first();
        }
        $admin ??= User::query()->where('is_admin', true)->orderBy('id')->first();
        if ($admin === null) {
            $this->error('No admin user available.');

            return self::FAILURE;
        }

        $count = $activation->seedDrafts($admin);
        $this->info("Seeded {$count} client-chart draft plan version(s). Accrual authority remains off. Delta Share excluded.");

        return self::SUCCESS;
    }
}
