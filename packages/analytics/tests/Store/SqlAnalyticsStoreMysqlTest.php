<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

require_once __DIR__ . '/AnalyticsStoreScenarios.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Preflow\Data\Driver\MysqlDriver;
use Preflow\Data\RunsSql;
use Preflow\Testing\MysqlTestDatabase;

/** The SQL store on MySQL/MariaDB (bin/test-mysql). */
#[Group('mysql')]
final class SqlAnalyticsStoreMysqlTest extends TestCase
{
    use AnalyticsStoreScenarios;

    private ?\PDO $pdo = null;

    protected function db(bool $fresh = true): RunsSql
    {
        if (!$fresh && $this->pdo !== null) {
            return new MysqlDriver(MysqlTestDatabase::reconnect());
        }
        $this->pdo = MysqlTestDatabase::pdo();
        MysqlTestDatabase::dropAllTables($this->pdo);

        return new MysqlDriver($this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            MysqlTestDatabase::dropAllTables($this->pdo);
        }
    }
}
