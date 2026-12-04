<?php

namespace App\Console\Commands;

use App\Services\GlobalLevelIncomeRecoveryPreview;
use Illuminate\Console\Command;

/**
 * Read-only audit of original and proposed retroactive Level Income recovery.
 */
class PreviewGlobalLevelIncomeRecovery extends Command
{
    protected $signature = 'financial:preview-global-level-income-recovery
        {--as-of= : Inclusive Asia/Kolkata financial business date (YYYY-MM-DD)}
        {--json : Emit JSON only}';

    protected $description = 'Preview global Level Income recovery without changing financial data.';

    public function handle(GlobalLevelIncomeRecoveryPreview $preview): int
    {
        $asOf = (string) $this->option('as-of');
        if ($asOf === '') {
            $this->error('--as-of is required.');

            return self::FAILURE;
        }

        $report = $preview->preview($asOf);
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $counts = $report['source_counts'];
        $this->info('Global Level Income recovery preview (READ-ONLY)');
        $this->line('As of: '.$report['as_of']);
        $this->line('Members audited: '.$counts['members_audited']);
        $this->line('Approved purchases audited: '.$counts['approved_purchases_audited']);
        $this->line('Original entitlement recovery: '.$report['totals']['originally_authorized_unpaid'].' USDT');
        $this->line('Proposed retroactive recovery: '.$report['totals']['retroactive_policy_unpaid'].' USDT');
        $this->line('Blocked records: '.count($report['blocked_records']));
        $this->warn('Preview only. No entitlements, wallet balances, or financial records were changed.');

        return self::SUCCESS;
    }
}
