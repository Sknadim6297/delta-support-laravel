<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\GlobalLevelIncomeRecoveryActions;
use Illuminate\Console\Command;
use Throwable;

class PostGlobalLevelIncomeRecovery extends Command
{
    protected $signature = 'financial:post-global-level-income-recovery
        {--as-of= : Inclusive business date YYYY-MM-DD}
        {--preview : Emit read-only recovery proposal}
        {--confirm= : Must equal post-global-level-income-recovery}
        {--fingerprint= : SHA-256 fingerprint from the fresh read-only preview}
        {--force-admin= : Admin user id}';

    protected $description = 'Post verified unpaid global Level Income through the Working Wallet (separately gated).';

    public function handle(GlobalLevelIncomeRecoveryActions $actions): int
    {
        $asOf = (string) $this->option('as-of');
        if ($asOf === '') {
            $this->error('--as-of is required.');

            return self::FAILURE;
        }

        try {
            if ($this->option('preview') || ! $this->option('confirm')) {
                $this->line(json_encode($actions->postingPreview($asOf), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }

            $admin = $this->admin();
            if ($admin === null) {
                $this->error('No admin user available. No wallet was credited.');

                return self::FAILURE;
            }
            $result = $actions->postMissedIncome(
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
        $this->warn('Only verified unpaid differences were credited to the Working Wallet.');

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
