<?php

namespace App\Console\Commands;

use App\Services\PremiumThousandRoiProspectiveCorrection;
use Illuminate\Console\Command;

/**
 * Read-only preview of prospective 3.3333 ROI overlays for purchases 8/12/25.
 */
class PreviewPremiumThousandRoiProspective extends Command
{
    protected $signature = 'financial:preview-premium-1000-roi-prospective
        {--as-of= : Asia/Kolkata business date for the preview clock}
        {--json : Emit JSON only}';

    protected $description = 'Read-only preview of prospective Premium 1000 USDT ROI correction (2.5000→3.3333 from 2026-12-03).';

    public function handle(PremiumThousandRoiProspectiveCorrection $correction): int
    {
        $asOf = $this->option('as-of');
        $report = $correction->preview(is_string($asOf) && $asOf !== '' ? $asOf : null);

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info('Premium 1000 prospective ROI preview (READ-ONLY)');
        $this->line('Database: '.$report['database']);
        $this->line('Authorized: '.($report['authorized'] ? 'yes' : 'NO'));
        $this->line('Effective from: '.$report['effective_from'].' | History cutoff: '.$report['history_cutoff']);
        $this->line('Combined daily from effective: '.$report['combined_daily_roi_from_effective']);
        $this->line('Combined incremental remaining liability: '.$report['combined_incremental_liability_remaining']);
        $this->line('Activation blocked: '.($report['activation_blocked'] ? 'YES' : 'no'));

        foreach ($report['rows'] as $row) {
            $this->newLine();
            $this->line('Purchase #'.($row['purchase_id'] ?? '?').' eligible='.(($row['eligible'] ?? false) ? 'yes' : 'NO'));
            $this->line(json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
