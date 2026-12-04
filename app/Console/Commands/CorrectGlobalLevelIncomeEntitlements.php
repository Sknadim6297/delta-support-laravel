<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\GlobalLevelIncomeRecoveryActions;
use Illuminate\Console\Command;
use Throwable;

class CorrectGlobalLevelIncomeEntitlements extends Command
{
    protected $signature = 'financial:correct-global-level-income-entitlements
        {--as-of= : Preview business date YYYY-MM-DD}
        {--preview : Emit read-only correction proposal}
        {--confirm= : Must equal authorize-global-level-income-entitlement-corrections}
        {--fingerprint= : SHA-256 fingerprint from the fresh read-only preview}
        {--force-admin= : Admin user id}';

    protected $description = 'Create gated auditable overlays for verified missing historical Level Income entitlements.';

    public function handle(GlobalLevelIncomeRecoveryActions $actions): int
    {
        $asOf = (string) $this->option('as-of');
        if ($asOf === '') {
            $this->error('--as-of is required.');

            return self::FAILURE;
        }

        try {
            if ($this->option('preview') || ! $this->option('confirm')) {
                $this->line(json_encode($actions->correctionPreview($asOf), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }

            $admin = $this->admin();
            if ($admin === null) {
                $this->error('No admin user available. No change was made.');

                return self::FAILURE;
            }
            $result = $actions->applyEntitlementCorrections(
                $admin,
                $asOf,
                (string) $this->option('confirm'),
                (string) $this->option('fingerprint')
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->warn('Immutable purchase snapshots and all wallet data were preserved.');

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
