<?php

namespace App\Console\Commands;

use App\Services\ProductionDatabaseTarget;
use App\Services\SevenPackageFinancialGenerationVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Runs the seven-package financial generation verifier on a disposable SQLite file.
 * Refuses protected / production database names. Does not commit or change production gates.
 */
class VerifySevenPackageFinancialGeneration extends Command
{
    protected $signature = 'financial:verify-seven-packages-isolated
        {--fresh : Delete and recreate the disposable SQLite file before migrating}
        {--keep : Keep the disposable SQLite file after the run}';

    protected $description = 'Isolated E2E financial generation verify for all seven packages (disposable SQLite only).';

    public function handle(SevenPackageFinancialGenerationVerifier $verifier, ProductionDatabaseTarget $targets): int
    {
        $path = storage_path('app/e2e-seven-packages.sqlite');
        if ($this->option('fresh') && File::exists($path)) {
            File::delete($path);
        }
        File::ensureDirectoryExists(dirname($path));
        if (! File::exists($path)) {
            File::put($path, '');
        }

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $path,
            'database.connections.sqlite.url' => null,
            'deltasupport.legacy_financial_actions' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $name = (string) DB::connection()->getDatabaseName();
        if ($targets->isProtected(basename($name)) || str_contains(strtolower($name), 'delta_support_server')) {
            $this->error('Refused. Target looks protected/production. Nothing was written.');

            return 1;
        }

        $this->line('Isolated SQLite: '.$path);
        $this->line('Migrating disposable schema (production migration set)...');
        Artisan::call('migrate', ['--force' => true]);
        $this->output->write(Artisan::output());

        $reportPath = storage_path('logs/e2e-seven-package-report-'.now()->format('Ymd-His').'.json');

        try {
            $report = $verifier->run(function (string $line): void {
                $this->line('[e2e] '.$line);
            });
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if (! $this->option('keep') && File::exists($path)) {
                File::delete($path);
            }

            return 1;
        }

        File::put($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->newLine();
        $this->table(
            ['Package', 'Price', 'Expected ROI', 'Actual ROI', 'First eligible', 'LI', 'Dup', 'Status'],
            collect($report['packages'] ?? [])->map(function (array $row): array {
                return [
                    ($row['package_name'] ?? '').' ('.$row['package_code'].')',
                    $row['price_usdt'] ?? '',
                    $row['expected_daily_roi'] ?? 'none',
                    $row['actual_definition_daily_roi'] ?? 'none',
                    $row['first_eligible_date'] ?? '',
                    is_array($row['level_income'] ?? null)
                        ? (($row['level_income']['generates'] ?? false) ? 'yes' : 'no').'/'.($row['level_income']['status'] ?? '')
                        : '',
                    $row['duplicate_prevention'] ?? '',
                    $row['status'] ?? '',
                ];
            })->all()
        );

        $this->line('Report: '.$reportPath);
        foreach ($report['unresolved'] ?? [] as $note) {
            $this->warn($note);
        }

        if (! $this->option('keep') && File::exists($path)) {
            File::delete($path);
            $this->line('Disposed isolated SQLite file.');
        }

        $failed = collect($report['packages'] ?? [])->contains(fn (array $row): bool => ($row['status'] ?? '') === 'FAIL');

        return $failed ? 1 : 0;
    }
}
