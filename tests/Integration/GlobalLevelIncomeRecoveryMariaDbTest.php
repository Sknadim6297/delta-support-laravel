<?php

namespace Tests\Integration;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\Feature\GlobalLevelIncomeRecoveryPreviewTest;

class GlobalLevelIncomeRecoveryMariaDbTest extends GlobalLevelIncomeRecoveryPreviewTest
{
    public function createApplication(): Application
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->detectEnvironment(static fn (): string => 'testing');

        $config = $app->make('config');
        $config->set('app.env', 'testing');
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
        $config->set('deltasupport.legacy_financial_actions', true);

        $mysql = $config->get('database.connections.mysql', []);
        $mysql['driver'] = 'mysql';
        $mysql['url'] = null;
        $mysql['host'] = env('DB_HOST', '127.0.0.1');
        $mysql['port'] = env('DB_PORT', '3306');
        $mysql['database'] = 'global_level_recovery_mariadb_test';
        $mysql['username'] = env('DB_USERNAME', 'root');
        $mysql['password'] = env('DB_PASSWORD', '');

        foreach (array_keys($config->get('database.connections', [])) as $connection) {
            $app->make('db')->purge($connection);
        }

        $config->set('database.default', 'mysql');
        $config->set('database.connections.mysql', $mysql);

        return $app;
    }
}
