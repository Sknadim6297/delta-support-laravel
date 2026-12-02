<?php

namespace App\Console\Commands;

use App\Services\PremiumPackageIdMismatchRemediation;
use Illuminate\Console\Command;

/**
 * Duplicate-safe missed Premium Level Income recovery preview.
 * Never credits wallets. Never enables VIP Level Income.
 */
class PreviewPremiumMissedLevelIncomeRecovery extends Command
{
    protected $signature = 'financial:preview-premium-missed-level-income
        {--as-of= : Asia/Kolkata business date inclusive end}
        {--json : Emit JSON only}';

    protected $description = 'Read-only date/recipient preview of missing Premium Level Income for purchases 8/12/25. No wallet credits.';

    public function handle(PremiumPackageIdMismatchRemediation $remediation): int
    {
        $asOf = $this->option('as-of') ? (string) $this->option('as-of') : null;
        $preview = $remediation->previewMissedLevelIncome($asOf);
        $this->line(json_encode($preview, JSON_PRETTY_PRINT));
        if (! $this->option('json')) {
            $this->warn('Preview only. Posting is intentionally unauthorized in this remediation.');
            $this->warn('Run package_id correction first (or rely on accrual package_code safety) before any future posting approval.');
        }

        return self::SUCCESS;
    }
}
