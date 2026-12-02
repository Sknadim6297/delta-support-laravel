<?php

namespace Tests\Feature;

use App\Services\SevenPackageFinancialGenerationVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use PDOException;
use Tests\TestCase;

class SevenPackageFinancialGenerationE2ETest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_isolated_seven_package_financial_generation_matrix(): void
    {
        $report = $this->runVerifier();
        $this->assertSevenPackageReport($report);
    }

    public function test_isolated_seven_package_financial_generation_on_mariadb_when_available(): void
    {
        $dbName = 'delta_support_e2e_seven_pkg_'.substr(md5((string) microtime(true)), 0, 8);
        try {
            $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (PDOException $exception) {
            $this->markTestSkipped('MariaDB unavailable: '.$exception->getMessage());
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => '3306',
                'database' => $dbName,
                'username' => 'root',
                'password' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => null,
            ],
            'deltasupport.legacy_financial_actions' => true,
        ]);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');

        try {
            Artisan::call('migrate', ['--force' => true]);
            $report = $this->runVerifier();
            $this->assertSevenPackageReport($report);
            $this->assertStringContainsString('delta_support_e2e_seven_pkg_', (string) $report['database']);
            $this->assertStringNotContainsString('delta_support_server', (string) $report['database']);
        } finally {
            try {
                $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
            } catch (PDOException) {
                // best-effort cleanup
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runVerifier(): array
    {
        $lines = [];
        $report = app(SevenPackageFinancialGenerationVerifier::class)->run(function (string $line) use (&$lines): void {
            $lines[] = $line;
            fwrite(STDERR, '[e2e] '.$line.PHP_EOL);
        });

        $path = storage_path('logs/e2e-seven-package-report-test.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $report['_lines'] = $lines;

        return $report;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function assertSevenPackageReport(array $report): void
    {
        $lines = $report['_lines'] ?? [];
        $this->assertFalse($report['mutates_production']);
        $this->assertSame(9, (int) $report['chart_wait_days']);
        $this->assertSame(20, (int) $report['upline_depth']);
        $this->assertFalse($report['gates_after_run']['associate_posting_enabled']);
        $this->assertFalse($report['gates_after_run']['associate_snapshot_on_approval']);
        $this->assertFalse($report['gates_after_run']['client_chart_activation_authorized']);
        $this->assertFalse($report['gates_after_run']['seven_package_level_income_authorized']);
        $this->assertSame('NOT AUTHORIZED', $report['associate_share_10_preview']['status']);
        $this->assertFalse($report['share_10_rounding']['activation_blocked']);
        $this->assertSame('0.0250', $report['share_10_rounding']['daily_sum']);
        $this->assertSame('10.0000', $report['share_10_rounding']['full_duration_sum']);
        $this->assertSame('0.0000', $report['share_10_rounding']['duration_shortfall']);
        $this->assertSame('2.5000', $report['share_10_rounding']['duration_by_level'][1]);
        $this->assertSame(400, $report['share_10_rounding']['days_matching_pool']);
        $this->assertSame('PASS', $report['unlock_ladder']['status'], json_encode($report['unlock_ladder']));
        $this->assertContains('DST-RY-007', $report['seven_package_activation']['activated']);
        $this->assertNotContains('DST-RY-007', $report['seven_package_activation']['blocked']);

        $packages = $report['packages'];
        $this->assertCount(7, $packages);

        $expectations = [
            'DST-TOUR-001' => ['0.1111', '100.0000', true, 'PASS'],
            'DST-ROI-002' => ['0.2500', '200.0000', true, 'PASS'],
            'DST-TOUR-003' => ['1.4286', '1000.0000', true, 'PASS'],
            'DST-TOUR-004' => ['3.3333', '2000.0000', true, 'PASS'],
            'DST-TOUR-005' => ['17.5439', '10000.0000', true, 'PASS'],
            'DST-RY-006' => [null, null, true, 'PASS'],
            'DST-RY-007' => [null, null, true, 'PASS'],
        ];

        foreach ($expectations as $code => [$daily, $cap, $liGenerates, $status]) {
            $this->assertArrayHasKey($code, $packages, implode("\n", $lines));
            $row = $packages[$code];
            $this->assertSame($daily, $row['expected_daily_roi']);
            $this->assertSame($cap, $row['expected_total_return']);
            $this->assertSame($status, $row['status'], $code.' '.json_encode($row['notes'] ?? []));
            $this->assertSame($liGenerates, (bool) ($row['level_income']['generates'] ?? false), $code);
            $this->assertSame('PASS', $row['level_income']['status'], $code.' '.json_encode($row['level_income']));
            if ($liGenerates) {
                $this->assertSame(20, (int) ($row['level_income']['levels_posted_count'] ?? 0), $code);
                $this->assertSame('PASS', $row['level_income']['duplicate_prevention'] ?? null, $code);
                $this->assertSame(0, (int) ($row['level_income']['day_401']['new_rows'] ?? -1), $code);
            }
            if ($code === 'DST-RY-007') {
                $this->assertSame('NOT AUTHORIZED', $row['maturity']['status']);
                $this->assertSame('0.0250', $row['level_income']['expected_pool']);
            }
            if ($daily !== null) {
                $this->assertSame($daily, $row['actual_definition_daily_roi'], $code);
                $this->assertSame('2026-12-10', $row['first_eligible_date'], $code);
                $this->assertSame('PASS', $row['duplicate_prevention'], $code);
            }
        }

        $this->assertSame('1.2000', $packages['DST-TOUR-003']['level_income']['expected_pool']);
        $this->assertSame('12.0000', $packages['DST-TOUR-005']['level_income']['expected_pool']);
        $this->assertSame('0.1200', $packages['DST-RY-006']['level_income']['expected_pool']);
        $this->assertNotEmpty($lines);
    }
}
