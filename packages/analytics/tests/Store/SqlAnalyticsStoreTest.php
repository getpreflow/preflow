<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

require_once __DIR__ . '/AnalyticsStoreScenarios.php';

use PHPUnit\Framework\TestCase;
use Preflow\Data\Driver\SqliteFile;
use Preflow\Data\RunsSql;

/** The SQL store on an SQLite file of its own (MySQL: SqlAnalyticsStoreMysqlTest). */
final class SqlAnalyticsStoreTest extends TestCase
{
    use AnalyticsStoreScenarios;

    private string $dir = '';

    protected function db(bool $fresh = true): RunsSql
    {
        if ($fresh || $this->dir === '') {
            $this->dir = sys_get_temp_dir() . '/analytics_store_' . bin2hex(random_bytes(4));
        }

        return SqliteFile::open($this->dir . '/analytics.sqlite');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->dir);
        }
    }
}
