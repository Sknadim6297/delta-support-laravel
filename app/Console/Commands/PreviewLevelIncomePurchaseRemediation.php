<?php

namespace App\Console\Commands;

use App\Services\ClientChartLevelIncomePurchaseRemediation;
use Illuminate\Console\Command;

/**
 * Read-only preview for Gold/Premium Level Income purchase remediation.
 */
class PreviewLevelIncomePurchaseRemediation extends Command
{
    protected $signature = 'financial:preview-level-income-purchase-remediation
        {--as-of= : Business date YYYY-MM-DD}
        {--json : Emit JSON only}';

    protected $description = 'Preview Level Income entitlement gaps and missed commissions. Writes nothing.';

    public function handle(ClientChartLevelIncomePurchaseRemediation $remediation): int
    {
        $report = $remediation->preview($this->option('as-of') ?: null);
        $this->line(json_encode($report, JSON_PRETTY_PRINT));
        if (! $this->option('json')) {
            $this->warn($report['note']);
        }

        return self::SUCCESS;
    }
}
