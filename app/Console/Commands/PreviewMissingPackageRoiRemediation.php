<?php

namespace App\Console\Commands;

use App\Services\PackageMissingRoiRemediationPreview;
use Illuminate\Console\Command;

/**
 * Read-only remediation preview for null-ROI historical purchases.
 * Never writes terms or credits wallets.
 */
class PreviewMissingPackageRoiRemediation extends Command
{
    protected $signature = 'financial:preview-missing-roi-remediation {--json : Emit JSON only}';

    protected $description = 'Preview proposed ROI remediation for historical null-entitlement purchases. Writes nothing.';

    public function handle(PackageMissingRoiRemediationPreview $preview): int
    {
        $report = $preview->report();

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('Missing ROI remediation preview (READ-ONLY)');
        $this->line($report['policy']);
        $this->table(['Check', 'Value'], [
            ['Database', $report['database']],
            ['Candidates', (string) count($report['candidates'])],
            ['Mutates', 'false'],
        ]);

        $rows = [];
        foreach ($report['candidates'] as $row) {
            if (! ($row['found'] ?? false)) {
                $rows[] = [(string) $row['purchase_id'], 'MISSING', '—', '—', '—', '—', $row['note'] ?? ''];
                continue;
            }
            $proposal = $row['proposal'] ?? null;
            $proposed = $proposal
                ? ($proposal['roi_daily'].'×'.$proposal['roi_days'])
                : '—';
            $rows[] = [
                (string) $row['purchase_id'],
                $row['member_id'],
                $row['package_code'],
                $row['current_null_reason'] ?? '—',
                $proposed,
                $row['maximum_liability_if_full_term'] ?? '—',
                (string) ($row['historical_missed_days_estimate'] ?? '—'),
            ];
        }
        $this->table(
            ['ID', 'Member', 'Package', 'Null reason', 'Proposed', 'Max liability', 'Missed days est.'],
            $rows
        );

        $this->warn('Delta Share IDs 48–51 must remain Tour Only. Auto-backfill is disabled.');

        return self::SUCCESS;
    }
}
