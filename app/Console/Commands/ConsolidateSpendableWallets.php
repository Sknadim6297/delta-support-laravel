<?php

namespace App\Console\Commands;

use App\Services\WalletConsolidationService;
use Illuminate\Console\Command;
use RuntimeException;

class ConsolidateSpendableWallets extends Command
{
    protected $signature = 'financial:consolidate-spendable-wallets
        {--preview : Show the read-only preview}
        {--confirm= : Must equal consolidate-spendable-wallets}
        {--actor=system : Audit actor}';

    protected $description = 'Move each ROI column into the canonical spendable wallet once (gated). Does not touch Activation Wallet.';

    public function handle(WalletConsolidationService $consolidation): int
    {
        if ($this->option('preview') || $this->option('confirm') !== WalletConsolidationService::CONFIRM || ! $consolidation->authorized()) {
            $preview = $consolidation->preview();
            $this->line(json_encode($preview, JSON_PRETTY_PRINT));
            $this->warn('Preview only. No balance was changed. Execution requires written approval, DELTASUPPORT_WALLET_CONSOLIDATION_AUTHORIZED=true, and --confirm='.WalletConsolidationService::CONFIRM);

            return self::SUCCESS;
        }

        try {
            $result = $consolidation->consolidate((string) $this->option('actor'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Consolidated '.$result['processed'].' members. Skipped '.$result['skipped'].' already stored. Unified total '.$result['unified_total'].'.');

        return self::SUCCESS;
    }
}
