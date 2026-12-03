<?php

declare(strict_types=1);

namespace Preflow\Data\Tests;

require_once __DIR__ . '/ListValuesScenarios.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\MysqlDriver;
use Preflow\Testing\MysqlTestDatabase;

/** ListValuesScenarios on MySQL/MariaDB (lists stored as JSON text). */
#[Group('mysql')]
final class MysqlListValuesTest extends TestCase
{
    use ListValuesScenarios;

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = MysqlTestDatabase::pdo();
        MysqlTestDatabase::dropAllTables($this->pdo);
        $this->dm = new DataManager(['mysql' => new MysqlDriver($this->pdo)], 'mysql');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            MysqlTestDatabase::dropAllTables($this->pdo);
        }
    }

    protected function storage(): string
    {
        return 'mysql';
    }
}
