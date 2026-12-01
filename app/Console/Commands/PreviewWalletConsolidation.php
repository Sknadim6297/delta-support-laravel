<?php

namespace App\Console\Commands;

use App\Services\WalletConsolidationService;
use Illuminate\Console\Command;

class PreviewWalletConsolidation extends Command
{
    protected $signature = 'financial:preview-wallet-consolidation {--json : Emit JSON only}';

    protected $description = 'Read-only preview of Working plus ROI balances before spendable-wallet consolidation. Writes nothing.';

    public function handle(WalletConsolidationService $consolidation): int
    {
        $report = $consolidation->preview();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('Wallet consolidation preview (READ-ONLY)');
        $this->table(['Check', 'Value'], [
            ['Members', (string) $report['members']],
            ['Not yet consolidated', (string) $report['pending_members']],
            ['Working total', $report['working_total']],
            ['ROI total', $report['roi_total']],
            ['Unified total', $report['unified_total']],
            ['Activation total (unchanged)', $report['activation_total']],
            ['Negative members', (string) $report['negative_members']],
            ['Mutates', 'false'],
        ]);

        return self::SUCCESS;
    }
}
