<?php

namespace App\Console\Commands;

use App\Services\ClientChartLevelIncomeCorrection;
use Illuminate\Console\Command;

/**
 * Read-only remediation preview for post-activation Gold/Premium Level Income gaps.
 * Never mutates snapshots, wallets, or plan authority.
 */
class PreviewClientChartLevelIncomeRemediation extends Command
{
    protected $signature = 'financial:preview-chart-level-income-remediation {--json : Emit JSON only}';

    protected $description = 'Preview Level Income remediation for post-activation Gold/Premium purchases. Writes nothing.';

    public function handle(ClientChartLevelIncomeCorrection $correction): int
    {
        $report = $correction->remediationAudit();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('Client-chart Level Income remediation preview (READ-ONLY)');
        $this->line('As of: '.$report['as_of']);
        $this->line('Affected purchases: '.$report['affected_count']);
        $this->line(json_encode($report['purchases'], JSON_PRETTY_PRINT));
        $this->warn($report['note']);

        return self::SUCCESS;
    }
}
