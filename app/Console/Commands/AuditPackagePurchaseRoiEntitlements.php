<?php

namespace App\Console\Commands;

use App\Services\PackagePurchaseRoiEntitlementAudit;
use Illuminate\Console\Command;

/**
 * Strictly read-only purchase ROI entitlement audit for production verification.
 * Never posts income, never mutates wallets or terms.
 */
class AuditPackagePurchaseRoiEntitlements extends Command
{
    protected $signature = 'financial:audit-purchase-roi-entitlements
        {--json : Emit JSON only}
        {--null-only : List only approved purchases with null ROI entitlement}
        {--package= : Limit to one package code (e.g. DST-TOUR-003)}';

    protected $description = 'Read-only audit of every approved purchase ROI entitlement, snapshots, and credited amounts. Writes nothing.';

    public function handle(PackagePurchaseRoiEntitlementAudit $audit): int
    {
        $package = $this->option('package');
        $packageCode = is_string($package) && $package !== '' ? $package : null;
        $nullOnly = (bool) $this->option('null-only');

        $report = $audit->report($packageCode, $nullOnly);

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('Purchase ROI entitlement audit (READ-ONLY — no posting)');
        $this->table(['Check', 'Value'], [
            ['Database', $report['database']],
            ['Timezone', $report['timezone']],
            ['Wait days', (string) $report['wait_days']],
            ['Tour posting authorized (config)', $report['tour_posting_authorized'] ? 'YES' : 'NO'],
            ['Approved rows in report', (string) $report['totals']['approved_rows_in_report']],
            ['Entitled', (string) $report['totals']['entitled']],
            ['Null entitlement', (string) $report['totals']['null_entitlement']],
            ['Credited sum (accrued)', (string) $report['totals']['credited_sum']],
            ['Mutates', $report['mutates'] ? 'YES' : 'false'],
        ]);

        $this->newLine();
        $this->info('Catalog effective definitions');
        $catalogRows = [];
        foreach ($report['catalog'] as $code => $row) {
            $catalogRows[] = [
                $code,
                $row['exists'] ? 'yes' : 'MISSING',
                $row['price_usd'] ?? '—',
                $row['package_type'] ?? '—',
                $row['income_source'] ?? '—',
                $row['catalog_roi_daily'] ?? 'null',
                $row['catalog_roi_days'] ?? 'null',
                $row['catalog_source'] ?? '—',
            ];
        }
        $this->table(
            ['Code', 'Exists', 'Price', 'Type', 'income_source', 'Daily', 'Days', 'Source'],
            $catalogRows
        );

        $this->newLine();
        $this->info('Summary by package');
        $summaryRows = [];
        foreach ($report['summary_by_code'] as $code => $row) {
            $summaryRows[] = [
                $code,
                (string) $row['approved'],
                (string) $row['entitled'],
                (string) $row['null_entitlement'],
                (string) $row['credited_sum'],
                (string) $row['entitled_max_liability'],
            ];
        }
        $this->table(
            ['Code', 'Approved', 'Entitled', 'Null', 'Credited', 'Entitled max liability'],
            $summaryRows
        );

        if ($report['null_entitlements'] !== []) {
            $this->newLine();
            $this->warn('Null ROI entitlements (do not auto-remediate)');
            $this->table(
                ['ID', 'Ref', 'Member', 'Package', 'Approved at', 'Reason', 'Term daily', 'Credited'],
                array_map(fn (array $row): array => [
                    (string) $row['purchase_id'],
                    $row['reference'],
                    $row['member_id'],
                    $row['package_code'],
                    $row['reviewed_at'] ?? '—',
                    $row['null_reason'] ?? '—',
                    $row['income_term']['monthly_amount_stores_daily_roi'] ?? 'null',
                    $row['credited_sum'],
                ], $report['null_entitlements'])
            );
        }

        if ($report['premium_purchases'] !== []) {
            $this->newLine();
            $this->info('Premium purchases (historical legacy protection check)');
            $this->table(
                ['ID', 'Member', 'Price', 'Daily', 'Days', 'Source', 'Credited', 'Remaining'],
                array_map(fn (array $row): array => [
                    (string) $row['purchase_id'],
                    $row['member_id'],
                    $row['price_usd'],
                    $row['roi_daily'] ?? 'null',
                    (string) ($row['roi_days'] ?? 'null'),
                    $row['entitlement_source'] ?? 'null',
                    $row['credited_sum'],
                    $row['remaining_liability'] ?? '—',
                ], $report['premium_purchases'])
            );
        }

        if (! $nullOnly) {
            $this->newLine();
            $this->info('All approved purchases in scope (compact)');
            foreach ($report['purchases'] as $row) {
                $this->line(sprintf(
                    '#%d %s %s %s entitled=%s daily=%s days=%s src=%s credited=%s reason=%s',
                    $row['purchase_id'],
                    $row['member_id'],
                    $row['package_code'],
                    $row['reference'],
                    $row['entitled'] ? 'Y' : 'N',
                    $row['roi_daily'] ?? 'null',
                    $row['roi_days'] ?? 'null',
                    $row['entitlement_source'] ?? 'null',
                    $row['credited_sum'],
                    $row['null_reason'] ?? '-'
                ));
            }
        }

        $this->newLine();
        $this->line($report['read_only_note']);

        return self::SUCCESS;
    }
}
