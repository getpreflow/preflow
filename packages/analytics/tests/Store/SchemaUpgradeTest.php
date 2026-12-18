<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Store\Schema;
use Preflow\Data\Driver\SqliteFile;

/** A database made by schema version 2 (0.99 to 0.105) upgrades in place. */
final class SchemaUpgradeTest extends TestCase
{
    private string $dir = '';

    /** The version 2 tables, as they were then: the fixture of the upgrade. */
    public const array V2 = [
        'analytics_meta' => 'name VARCHAR(64) NOT NULL PRIMARY KEY, value VARCHAR(255) NOT NULL',
        'analytics_hits' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, ts BIGINT NOT NULL, '
            . 'host VARCHAR(255) NOT NULL, path TEXT NOT NULL, page_key VARCHAR(32) NOT NULL, query_string TEXT NOT NULL, '
            . 'kind VARCHAR(16) NOT NULL, visitor VARCHAR(32) NOT NULL, visit_no INT NOT NULL, class VARCHAR(16) NOT NULL, '
            . 'family VARCHAR(64) NULL, agent_kind VARCHAR(16) NULL, bot_name VARCHAR(128) NULL, signals TEXT NOT NULL, '
            . 'user_agent TEXT NOT NULL, referrer TEXT NULL, network VARCHAR(255) NULL, asn BIGINT NULL, '
            . 'browser VARCHAR(64) NULL, os VARCHAR(64) NULL, device VARCHAR(64) NULL',
        'analytics_days' => 'day VARCHAR(10) NOT NULL PRIMARY KEY, is_final SMALLINT NOT NULL, not_found INT NOT NULL',
    ];

    /** The version 3 tables a 0.106 database has rows in: the fixture of the upgrade to 4. */
    public const array V3 = [
        'analytics_meta' => 'name VARCHAR(64) NOT NULL PRIMARY KEY, value VARCHAR(255) NOT NULL',
        'analytics_hits' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, ts BIGINT NOT NULL, '
            . 'host VARCHAR(255) NOT NULL, path TEXT NOT NULL, page_key VARCHAR(32) NOT NULL, query_string TEXT NOT NULL, '
            . 'kind VARCHAR(16) NOT NULL, visitor VARCHAR(32) NOT NULL, visit_no INT NOT NULL, class VARCHAR(16) NOT NULL, '
            . 'family VARCHAR(64) NULL, agent_kind VARCHAR(16) NULL, bot_name VARCHAR(128) NULL, signals TEXT NOT NULL, '
            . 'user_agent TEXT NOT NULL, referrer TEXT NULL, network VARCHAR(255) NULL, asn BIGINT NULL, '
            . 'browser VARCHAR(64) NULL, os VARCHAR(64) NULL, device VARCHAR(64) NULL, '
            . 'same_site_ref SMALLINT NULL, script SMALLINT NOT NULL DEFAULT 0, left_ms INT NULL, engaged SMALLINT NULL',
        'analytics_days' => 'day VARCHAR(10) NOT NULL PRIMARY KEY, is_final SMALLINT NOT NULL, not_found INT NOT NULL, '
            . 'measured_visits INT NOT NULL DEFAULT 0, bounces INT NOT NULL DEFAULT 0, duration_ms BIGINT NOT NULL DEFAULT 0',
    ];

    public function test_version_2_tables_upgrade_without_losing_rows(): void
    {
        $this->dir = sys_get_temp_dir() . '/analytics_upgrade_' . bin2hex(random_bytes(4));
        $db = SqliteFile::open($this->dir . '/analytics.sqlite');
        foreach (self::V2 as $table => $columns) {
            $db->execute("CREATE TABLE {$table} ({$columns})");
        }
        $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?)', ['schema_version', '2']);
        $db->execute('INSERT INTO analytics_days (day, is_final, not_found) VALUES (?, ?, ?)', ['2026-11-30', 0, 0]);
        foreach (['1', '2'] as $n) {
            $db->execute(
                'INSERT INTO analytics_hits (id, day, ts, host, path, page_key, query_string, kind, visitor, visit_no, class, signals, user_agent) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [str_repeat($n, 32), '2026-11-30', 1796032800, 'example.test', '/', str_repeat('k', 32), '', 'html', str_repeat('a', 32), 1, 'visitor', '[]', 'UA'],
            );
        }

        $this->assertSame(2, Schema::version($db));
        $this->assertTrue(Schema::ensure($db));
        $this->assertFalse(Schema::ensure($db));

        $this->assertSame(Schema::VERSION, Schema::version($db));
        $rows = $db->rawQuery('SELECT same_site_ref, script, left_ms, engaged FROM analytics_hits ORDER BY id');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertNull($row['same_site_ref']);
            $this->assertSame(0, (int) $row['script']);
            $this->assertNull($row['left_ms']);
            $this->assertNull($row['engaged']);
        }
        $day = $db->rawQuery('SELECT measured_visits, bounces, duration_ms FROM analytics_days')[0];
        $this->assertSame([0, 0, 0], [(int) $day['measured_visits'], (int) $day['bounces'], (int) $day['duration_ms']]);
        $this->assertSame([], $db->rawQuery('SELECT * FROM analytics_signal_days'));
    }

    public function test_a_run_that_stopped_after_some_columns_is_finished(): void
    {
        $this->dir = sys_get_temp_dir() . '/analytics_upgrade_' . bin2hex(random_bytes(4));
        $db = SqliteFile::open($this->dir . '/analytics.sqlite');
        foreach (self::V2 as $table => $columns) {
            $db->execute("CREATE TABLE {$table} ({$columns})");
        }
        $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?)', ['schema_version', '2']);
        $db->execute('ALTER TABLE analytics_hits ADD COLUMN same_site_ref SMALLINT NULL');

        $this->assertTrue(Schema::ensure($db));
        $this->assertSame(Schema::VERSION, Schema::version($db));
        $this->assertSame([], $db->rawQuery('SELECT script, left_ms, engaged FROM analytics_hits'));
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
