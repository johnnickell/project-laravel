<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use RuntimeException;

final class DisposablePostgres
{
    public static function connect(Application $app, string $name = 'disposable_postgres'): Connection
    {
        $host = getenv('TEST_DB_HOST');
        $database = getenv('TEST_DB_DATABASE');
        if (! $app->environment('testing') || $host !== 'postgres-test' || $database !== 'fight_test') {
            throw new RuntimeException('Select the checkout disposable PostgreSQL (postgres-test/fight_test) explicitly in the testing environment.');
        }

        // Do not inherit the default connection, DB_URL, credentials or cached database config.
        $connection = $app->make(DatabaseManager::class)->build([
            'name'     => $name,
            'driver'   => 'pgsql',
            'host'     => $host,
            'port'     => 5432,
            'database' => $database,
            'username' => 'fight_test',
            'password' => 'local-disposable-test-only',
            'charset'  => 'utf8',
            'prefix'   => ''
        ]);
        $identity = $connection->selectOne("select current_database() as db, current_user as username, current_setting('cluster_name') as cluster");
        if ($identity?->db !== $database || $identity->username !== 'fight_test' || $identity->cluster !== 'fight_disposable_test') {
            throw new RuntimeException('PostgreSQL did not identify itself as the checkout disposable test database.');
        }

        return $connection;
    }
}
