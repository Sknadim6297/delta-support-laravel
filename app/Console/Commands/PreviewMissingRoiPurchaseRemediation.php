<?php

namespace App\Console\Commands;

use App\Services\PackageMissingRoiPurchaseRemediation;
use Illuminate\Console\Command;

/**
 * Read-only preview for the 20 historical missing-ROI purchase remediations.
 */
class PreviewMissingRoiPurchaseRemediation extends Command
{
    protected $signature = 'financial:preview-missing-roi-purchase-remediation
        {--as-of= : Business date YYYY-MM-DD}
        {--json : Emit JSON only}';

    protected $description = 'Preview missing ROI entitlement overlays and missed accruals. Writes nothing.';

    public function handle(PackageMissingRoiPurchaseRemediation $remediation): int
    {
        $report = $remediation->preview($this->option('as-of') ?: null);
        $this->line(json_encode($report, JSON_PRETTY_PRINT));
        if (! $this->option('json')) {
            $this->warn($report['note']);
        }

        return self::SUCCESS;
    }
}
