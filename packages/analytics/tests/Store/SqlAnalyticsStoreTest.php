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

    /**
     * A list import holds no transaction longer than one batch: between batches another
     * connection (a request being counted, with no patience at all) writes to the file.
     */
    public function test_a_list_import_never_blocks_another_connection_from_writing(): void
    {
        $store = $this->store();
        $store->replaceNetworks('asn', [['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'asn' => 64501, 'name' => 'Old', 'datacenter' => false]]);
        $store->replaceCountries([['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'code' => 'CH']]);
        $other = new \PDO('sqlite:' . $this->dir . '/analytics.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 0]);
        $writes = 0;
        $write = static function () use ($other, &$writes): void {
            $writes++;
            $other->beginTransaction();
            $other->prepare('INSERT INTO analytics_salts (day, salt) VALUES (?, ?)')->execute(['2026-12-0' . $writes, str_repeat('a', 64)]);
            $other->commit();
        };

        $store->replaceNetworks('asn', self::manyRanges(self::MANY, 'New', at: self::MIDWAY, during: $write));
        $store->replaceCountries(self::manyRanges(self::MANY, 'DE', countries: true, at: self::MIDWAY, during: $write));
        // One that fails half-way, then the next one (which cleans up first).
        try {
            $store->replaceCountries(self::manyRanges(self::MANY, 'FR', countries: true, at: self::MIDWAY, during: static fn (): never => throw new \RuntimeException('broke off')));
        } catch (\RuntimeException) {
        }
        $store->replaceCountries(self::manyRanges(self::MANY, 'AT', countries: true, at: self::MIDWAY, during: $write));

        $this->assertSame(3, $writes);
        $this->assertSame(3, (int) $store->db()->rawQuery("SELECT COUNT(*) AS n FROM analytics_salts WHERE day LIKE '2026-12-0%'")[0]['n']);
        $this->assertSame('AT', $store->country(self::ipHex('10.0.0.1')));
    }

    public function test_schema_version_throws_a_database_error_that_is_no_missing_table(): void
    {
        $db = $this->createStub(RunsSql::class);
        $db->method('rawQuery')->willThrowException(new \PDOException('SQLSTATE[HY000] [2002] Connection refused'));

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('Connection refused');
        Schema::version($db);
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
        $store->replaceCountries([['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'code' => 'CH']]);
        $ip = self::ipHex('192.0.2.77');

        $this->assertSame('CH', $store->country($ip));
        $this->assertSame('Example', $store->network($ip)['name'] ?? null);
        $this->assertNull($store->network(self::ipHex('203.0.113.9')));

        $this->assertNotSame([], $collector->getQueries(), 'other queries are still logged');
        $log = json_encode($collector->getQueries(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($ip, $log);
        $this->assertStringNotContainsString(self::ipHex('203.0.113.9'), $log);
    }

    /**
     * Entry, exit and devices read the raw rows of the open days only: with every day of the
     * period final they read no raw row at all, and with one open day the raw query names that
     * day, not the period's range (which would walk every retained row).
     */
    public function test_entry_exit_and_devices_read_raw_rows_of_open_days_only(): void
    {
        $this->db();
        @mkdir($this->dir, 0777, true);
        $collector = new DebugCollector();
        $file = $this->dir . '/site.sqlite';
        $db = new SqliteDriver(static fn (): \PDO => new \PDO('sqlite:' . $file), $collector);
        Schema::ensure($db);
        $store = new SqlAnalyticsStore($db);
        $this->recordJourneys($store, '2026-11-28', self::T0 - 2 * 86400);
        $this->recordJourneys($store, '2026-11-29', self::T0 - 86400);
        $store->finalise('2026-11-28');
        $store->finalise('2026-11-29');

        $read = static function () use ($store): void {
            $store->visitPages('2026-11-01', '2026-11-30', 'entry', 10, 0);
            $store->visitPages('2026-11-01', '2026-11-30', 'exit', 10, 0);
            $store->devices('2026-11-01', '2026-11-30', 'device', 10);
        };
        $rawReads = static fn (): array => array_values(array_filter(
            $collector->getQueries(),
            static fn (array $q): bool => str_contains((string) $q['sql'], 'analytics_hits'),
        ));

        $collector->reset();
        $read();
        $this->assertSame([], $rawReads(), 'no open day: no raw row is read');

        $this->recordJourneys($store, self::DAY, self::T0);
        $collector->reset();
        $read();
        $this->assertCount(3, $rawReads());
        foreach ($rawReads() as $query) {
            $this->assertContains(self::DAY, $query['bindings']);
            $this->assertStringNotContainsString('h.day >=', (string) $query['sql'], 'the raw rows are not read by the range');
            $this->assertStringContainsString('h.day IN (?)', (string) $query['sql']);
        }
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
