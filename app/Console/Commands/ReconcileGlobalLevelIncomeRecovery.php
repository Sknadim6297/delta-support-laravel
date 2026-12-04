<?php

namespace App\Console\Commands;

use App\Services\GlobalLevelIncomeRecoveryPreview;
use Illuminate\Console\Command;
use Throwable;

class ReconcileGlobalLevelIncomeRecovery extends Command
{
    protected $signature = 'financial:reconcile-global-level-income-recovery
        {--as-of= : Inclusive business date YYYY-MM-DD}
        {--json : Emit JSON only}';

    protected $description = 'Read-only post-recovery reconciliation for global Level Income.';

    public function handle(GlobalLevelIncomeRecoveryPreview $preview): int
    {
        $asOf = (string) $this->option('as-of');
        if ($asOf === '') {
            $this->error('--as-of is required.');

            return self::FAILURE;
        }

        try {
            $report = $preview->preview($asOf);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $credits = $report['existing_credits'];
        $this->info('Global Level Income recovery reconciliation (READ-ONLY)');
        $this->line('Preview fingerprint: '.$report['preview_fingerprint']);
        $this->line('Package accrual / Working Wallet variance: '.$credits['package_accrual_minus_wallet_ledger_difference'].' USDT');
        $this->line('Legacy commission / Working Wallet variance: '.$credits['legacy_transaction_minus_wallet_ledger_difference'].' USDT');
        foreach (['matched', 'unmatched', 'ambiguous', 'duplicate'] as $classification) {
            $this->line(ucfirst($classification).' lines: '.$report['existing_credit_reconciliation'][$classification]['line_count']);
        }
        $this->warn('No data was changed.');

        return self::SUCCESS;
    }
}
