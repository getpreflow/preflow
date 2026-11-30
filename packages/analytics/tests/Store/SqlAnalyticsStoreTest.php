<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

require_once __DIR__ . '/AnalyticsStoreScenarios.php';

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Store\Schema;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Core\Debug\DebugCollector;
use Preflow\Data\Driver\SqliteDriver;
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

    /** A site storage built with the debug collector: the network lookup leaves no address in it. */
    public function test_the_network_lookup_leaves_no_ip_in_the_query_log(): void
    {
        $this->db();
        @mkdir($this->dir, 0777, true);
        $collector = new DebugCollector();
        $file = $this->dir . '/site.sqlite';
        $db = new SqliteDriver(static fn (): \PDO => new \PDO('sqlite:' . $file), $collector);
        Schema::ensure($db);
        $store = new SqlAnalyticsStore($db);
        $store->replaceNetworks('asn', [['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'asn' => 64500, 'name' => 'Example', 'datacenter' => false]]);
        $ip = self::ipHex('192.0.2.77');

        $this->assertSame('Example', $store->network($ip)['name'] ?? null);
        $this->assertNull($store->network(self::ipHex('203.0.113.9')));

        $this->assertNotSame([], $collector->getQueries(), 'other queries are still logged');
        $log = json_encode($collector->getQueries(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($ip, $log);
        $this->assertStringNotContainsString(self::ipHex('203.0.113.9'), $log);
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
