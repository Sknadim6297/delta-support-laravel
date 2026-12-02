<?php

namespace App\Console\Commands;

use App\Services\PremiumPackageIdMismatchRemediation;
use Illuminate\Console\Command;

class PreviewPremiumPackageIdMismatchRemediation extends Command
{
    protected $signature = 'financial:preview-premium-package-id-mismatch
        {--json : Emit JSON only}';

    protected $description = 'Read-only dependency audit for Premium purchases with package_id pointing at VIP. Never mutates.';

    public function handle(PremiumPackageIdMismatchRemediation $remediation): int
    {
        $preview = $remediation->previewCorrection();
        $this->line(json_encode($preview, JSON_PRETTY_PRINT));
        if (! $this->option('json')) {
            $this->warn('Preview only. Correction requires DELTASUPPORT_PREMIUM_PACKAGE_ID_CORRECTION_AUTHORIZED=true and --confirm='.PremiumPackageIdMismatchRemediation::CORRECT_CONFIRM);
            $this->warn('VIP Level Income stays disabled. Wallets/ROI/Gold LI/terms are not changed by correction.');
        }

        return self::SUCCESS;
    }
}
