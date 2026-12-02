<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SevenPackageLevelIncomeActivation;
use App\Support\SevenPackageLevelIncome;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Gated future-only seven-package Level Income activation.
 * Default preview-only. Never enables Associate posting. Never credits wallets.
 */
class ActivateSevenPackageLevelIncome extends Command
{
    protected $signature = 'financial:activate-seven-package-level-income
        {--preview : Show proposed changes without mutating}
        {--confirm= : Must equal activate-seven-package-level-income-v1}
        {--force-admin= : Admin user id}';

    protected $description = 'Authorize seven-package Level Income plans for FUTURE purchases only (gated; inactive by default).';

    public function handle(SevenPackageLevelIncomeActivation $activation): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $preview = $activation->preview();
            $this->line(json_encode($preview, JSON_PRETTY_PRINT));
            $this->warn('Preview only. Pass --confirm='.SevenPackageLevelIncome::CONFIRM.' after written approval and seven_package_level_income_authorized=true.');
            $this->warn('Share $10 uses day-index balanced 4dp allocation. Maturity settlement stays unauthorized. Associate posting must stay false.');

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
            $result = $activation->applyFutureOnly($admin, (string) $this->option('confirm'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Activation failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Activated: '.implode(', ', $result['activated']));
        $this->warn('Blocked: '.implode(', ', $result['blocked']));
        $this->warn('Historical entitlements were not rewritten. Associate posting unchanged (false).');

        return self::SUCCESS;
    }
}
