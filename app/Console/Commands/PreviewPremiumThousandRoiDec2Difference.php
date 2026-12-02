<?php

namespace App\Console\Commands;

use App\Services\PremiumThousandRoiDec2DifferenceAdjustment;
use Illuminate\Console\Command;

class PreviewPremiumThousandRoiDec2Difference extends Command
{
    protected $signature = 'financial:preview-premium-1000-roi-dec2-difference {--json : Emit JSON only}';

    protected $description = 'Read-only preview of one-time Dec 2 Premium 1000 ROI difference credits (0.8333 × 3).';

    public function handle(PremiumThousandRoiDec2DifferenceAdjustment $adjustment): int
    {
        $report = $adjustment->preview();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info('Premium 1000 Dec 2 ROI difference preview (READ-ONLY)');
        $this->line('Database: '.$report['database']);
        $this->line('Authorized: '.($report['authorized'] ? 'yes' : 'NO'));
        $this->line('Combined additional: '.$report['combined_additional_preview'].' (expected '.$report['combined_additional_expected'].')');
        $this->line('Activation blocked: '.($report['activation_blocked'] ? 'YES' : 'no'));
        foreach ($report['rows'] as $row) {
            $this->line(json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
