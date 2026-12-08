<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = require dirname(__DIR__) . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->detectEnvironment(static fn (): string => 'testing');

        $config = $app->make('config');
        $config->set('app.env', 'testing');
        $config->set('app.key', 'base64:' . base64_encode(str_repeat('x', 32)));
        $config->set('deltasupport.legacy_financial_actions', true);

        $mariaDbTestDatabase = trim((string) env('TEST_MARIADB_DATABASE', ''));
        if ($mariaDbTestDatabase !== '') {
            if (preg_match('/\Adelta_support_test_[a-z0-9_]+\z/i', $mariaDbTestDatabase) !== 1) {
                throw new \RuntimeException('MariaDB tests require a dedicated delta_support_test_* database.');
            }

            $mariaDb = $config->get('database.connections.mariadb');
            if (! in_array(strtolower((string) ($mariaDb['host'] ?? '')), ['localhost', '127.0.0.1', '::1'], true)) {
                throw new \RuntimeException('MariaDB integration tests are restricted to a local database host.');
            }
            $mariaDb['database'] = $mariaDbTestDatabase;
            $mariaDb['url'] = null;
            $config->set('database.default', 'mariadb');
            $config->set('database.connections.mariadb', $mariaDb);
            $app->make('db')->purge('mariadb');
        } else {
            $config->set('database.default', 'sqlite');
            $sqlite = $config->get('database.connections.sqlite');
            $sqlite['database'] = ':memory:';
            $sqlite['url'] = null;

            foreach (array_keys($config->get('database.connections', [])) as $connection) {
                $app->make('db')->purge($connection);
                $config->set('database.connections.' . $connection, $sqlite);
            }
        }

        return $app;
    }
}
