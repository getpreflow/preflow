<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Driver;

use PHPUnit\Framework\TestCase;
use Preflow\Data\Driver\SqliteDialect;
use Preflow\Data\Driver\SqliteFile;
use Preflow\Data\RunsSql;

final class SqliteFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow-sqlite-file-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_opens_a_runs_sql_storage_and_creates_the_folder(): void
    {
        $path = $this->dir . '/nested/deeper/side.sqlite';

        $storage = SqliteFile::open($path);

        $this->assertInstanceOf(RunsSql::class, $storage);
        $this->assertInstanceOf(SqliteDialect::class, $storage->dialect());
        $this->assertDirectoryExists($this->dir . '/nested/deeper');
        $storage->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
        $this->assertSame(1, $storage->execute('INSERT INTO t (id, name) VALUES (?, ?)', [1, 'Ärger']));
        // The driver's ulike() is registered, as for the sqlite config entry.
        $this->assertSame([['name' => 'Ärger']], $storage->rawQuery("SELECT name FROM t WHERE ulike('ärger', name)"));
        $this->assertFileExists($path);
        $this->assertSame([['n' => 1]], SqliteFile::open($path)->rawQuery('SELECT COUNT(*) AS n FROM t'));
    }
}
