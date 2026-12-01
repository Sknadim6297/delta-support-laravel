<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClientChartLevelIncomeCorrection;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Future-only Gold/Premium Level Income plan correction. Gated; inactive by default.
 * Never rewrites historical snapshots or credits wallets.
 */
class CorrectClientChartLevelIncomePlans extends Command
{
    protected $signature = 'financial:correct-client-chart-level-income-plans
        {--preview : Show proposed correction without mutating}
        {--recover-audit-only : Write the missing admin audit when plans are already corrected; never republish}
        {--confirm= : Must equal correct-client-chart-level-income-plans}
        {--force-admin= : Admin user id}';

    protected $description = 'Publish corrected Gold/Premium Level Income plan versions for FUTURE purchases only (gated), or recover a missing audit row.';

    public function handle(ClientChartLevelIncomeCorrection $correction): int
    {
        if ($this->option('preview') || ! $this->option('confirm')) {
            $preview = $correction->preview();
            $preview['audit_exists'] = $correction->correctionAuditExists();
            $this->line(json_encode($preview, JSON_PRETTY_PRINT));
            if (! $this->option('confirm')) {
                $this->warn(
                    'Preview only. Pass --confirm='.ClientChartLevelIncomeCorrection::CONFIRM
                    .' after written approval and level_income_correction_authorized=true.'
                );
            }

            return self::SUCCESS;
        }

        $admin = null;
        if ($this->option('force-admin')) {
            $admin = User::query()->whereKey((int) $this->option('force-admin'))->first();
        }
        $admin ??= User::query()->where('is_admin', true)->orderBy('id')->first();
        if ($admin === null) {
            $this->error('No admin user available. No change was made.');

            return self::FAILURE;
        }

        try {
            if ($this->option('recover-audit-only')) {
                $result = $correction->recoverMissingAudit($admin, (string) $this->option('confirm'));
                $this->line(json_encode($result, JSON_PRETTY_PRINT));
                if ($result['already_present']) {
                    $this->info('Audit already present. No plan was republished.');
                } else {
                    $this->info('Missing audit recovered. Active plans were not republished.');
                }
                $this->warn('Historical snapshots and wallets were not changed. Remediation was not applied.');

                return self::SUCCESS;
            }

            $result = $correction->applyFutureOnly($admin, (string) $this->option('confirm'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Correction failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Corrected for future purchases: '.implode(', ', $result['corrected'] ?: ['(none)']));
        if (($result['skipped'] ?? []) !== []) {
            $this->info('Already corrected (not republished): '.implode(', ', $result['skipped']));
        }
        $this->warn('Historical snapshots were not rewritten. Purchase remediation remains preview-only.');

        return self::SUCCESS;
    }
}
