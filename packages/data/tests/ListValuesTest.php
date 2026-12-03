<?php

declare(strict_types=1);

namespace Preflow\Data\Tests;

require_once __DIR__ . '/ListValuesScenarios.php';

use PHPUnit\Framework\TestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\SqliteDriver;

/** ListValuesScenarios on SQLite (lists stored as JSON text). */
final class ListValuesTest extends TestCase
{
    use ListValuesScenarios;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/list_values_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $pdo = new \PDO('sqlite:' . $this->dir . '/db.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->dm = new DataManager(['sqlite' => new SqliteDriver($pdo)], 'sqlite');
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/db.sqlite');
        @rmdir($this->dir);
    }

    protected function storage(): string
    {
        return 'sqlite';
    }
}
