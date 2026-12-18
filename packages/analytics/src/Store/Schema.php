<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

use Preflow\Data\Driver\MissingTable;
use Preflow\Data\RunsSql;

/**
 * The analytics tables, in plain DDL that SQLite and MySQL 8 both run. `preflow migrate` calls
 * ensure() (the step "analytics.tables"); a request never creates a table.
 *
 * analytics_meta holds schema_version: ensure() is a no-op once it is current. Tables are made
 * with IF NOT EXISTS; indexes (MySQL 8 has no CREATE INDEX IF NOT EXISTS) are made once, and an
 * index that is already there (a run that stopped half way) is passed over. Indexed and key
 * text columns are VARCHAR (MySQL indexes TEXT only with a length); pages are keyed by a hash of
 * host and path (page_key), so a long path or MySQL's case- and accent-insensitive collation
 * never merges two pages. Totals tables have one id column (a hash of their key), so one upsert
 * statement adds to a row on both databases.
 *
 * - analytics_hits: the raw rows (kept retention_days). Index (day, visitor, ts) for the visit
 *   number, (day, visitor, page_key) for "first view of this page today".
 * - analytics_days: per day, whether it is final and the visitors' not-found answers.
 * - analytics_day_classes: per day and class, visitors, visits and page views.
 * - analytics_page_days: per day, class, AI family ('' for none) and page, views and visitors.
 * - analytics_not_found_days: per day and page, the visitors' not-found answers.
 * - analytics_agent_days: per day, AI family, agent kind and kind of answer, the requests.
 * - analytics_bot_days: per day and bot name, the requests.
 * - analytics_visit_page_days: per day and role (entry or exit), the visits that began or ended on a page (schema 2).
 * - analytics_device_days: per day and dimension (device, browser, os), the visitors per name (schema 2).
 * - analytics_signal_days: per day and group of visitors with a behaviour signal, the page views (schema 3).
 * - analytics_dimension_days: per day, dimension (Dimensions::NAMES) and name, the visitors and
 *   visits (schema 4). One table for every such breakdown, so a new one is a new value, not a table.
 * - analytics_events: the raw events (schema 4), kept retention_days like the hits. Index
 *   (day, visitor, ts) to read a visitor-day with its page views, (page_view_id) to count the
 *   events of one page view.
 * - analytics_event_days: per day, event name, property and value ('' and '' for the name's
 *   total), the events and visitors (schema 4).
 * - analytics_salts: the salt of each day not yet final.
 * - analytics_networks: the imported ranges, split into disjoint segments per source and
 *   numbered (seq), looked up by (source, start_hex); width_hex is the width of the narrowest
 *   listed range a segment comes from, which decides between sources.
 *
 * @since 0.98.0
 */
final class Schema
{
    public const int VERSION = 4;

    private const array TABLES = [
        'analytics_meta' => 'name VARCHAR(64) NOT NULL PRIMARY KEY, value VARCHAR(255) NOT NULL',
        'analytics_salts' => 'day VARCHAR(10) NOT NULL PRIMARY KEY, salt VARCHAR(64) NOT NULL',
        'analytics_hits' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, ts BIGINT NOT NULL, '
            . 'host VARCHAR(255) NOT NULL, path TEXT NOT NULL, page_key VARCHAR(32) NOT NULL, query_string TEXT NOT NULL, '
            . 'kind VARCHAR(16) NOT NULL, visitor VARCHAR(32) NOT NULL, visit_no INT NOT NULL, class VARCHAR(16) NOT NULL, '
            . 'family VARCHAR(64) NULL, agent_kind VARCHAR(16) NULL, bot_name VARCHAR(128) NULL, signals TEXT NOT NULL, '
            . 'user_agent TEXT NOT NULL, referrer TEXT NULL, network VARCHAR(255) NULL, asn BIGINT NULL, '
            . 'browser VARCHAR(64) NULL, os VARCHAR(64) NULL, device VARCHAR(64) NULL, '
            . 'same_site_ref SMALLINT NULL, script SMALLINT NOT NULL DEFAULT 0, left_ms INT NULL, engaged SMALLINT NULL, '
            . 'source VARCHAR(128) NULL, utm_medium VARCHAR(128) NULL, utm_campaign VARCHAR(128) NULL, utm_content VARCHAR(128) NULL, '
            . 'utm_term VARCHAR(128) NULL, country CHAR(2) NULL',
        'analytics_days' => 'day VARCHAR(10) NOT NULL PRIMARY KEY, is_final SMALLINT NOT NULL, not_found INT NOT NULL, '
            . 'measured_visits INT NOT NULL DEFAULT 0, bounces INT NOT NULL DEFAULT 0, duration_ms BIGINT NOT NULL DEFAULT 0',
        'analytics_day_classes' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, class VARCHAR(16) NOT NULL, '
            . 'visitors INT NOT NULL, visits INT NOT NULL, page_views INT NOT NULL',
        'analytics_page_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, class VARCHAR(16) NOT NULL, '
            . 'family VARCHAR(64) NOT NULL, page_key VARCHAR(32) NOT NULL, host VARCHAR(255) NOT NULL, path TEXT NOT NULL, '
            . 'views INT NOT NULL, visitors INT NOT NULL',
        'analytics_not_found_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, page_key VARCHAR(32) NOT NULL, '
            . 'host VARCHAR(255) NOT NULL, path TEXT NOT NULL, views INT NOT NULL, visitors INT NOT NULL',
        'analytics_agent_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, family VARCHAR(64) NOT NULL, '
            . 'agent_kind VARCHAR(16) NOT NULL, kind VARCHAR(16) NOT NULL, requests INT NOT NULL',
        'analytics_bot_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, name VARCHAR(128) NOT NULL, requests INT NOT NULL',
        'analytics_visit_page_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, role VARCHAR(8) NOT NULL, '
            . 'page_key VARCHAR(32) NOT NULL, host VARCHAR(255) NOT NULL, path TEXT NOT NULL, visits INT NOT NULL',
        'analytics_device_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, dimension VARCHAR(8) NOT NULL, '
            . 'name VARCHAR(64) NOT NULL, visitors INT NOT NULL',
        'analytics_signal_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, grp VARCHAR(32) NOT NULL, '
            . 'page_views INT NOT NULL',
        'analytics_dimension_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, dimension VARCHAR(16) NOT NULL, '
            . 'name VARCHAR(255) NOT NULL, visitors INT NOT NULL, visits INT NOT NULL',
        'analytics_events' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, ts BIGINT NOT NULL, page_view_id VARCHAR(32) NULL, '
            . 'visitor VARCHAR(32) NOT NULL, class VARCHAR(16) NOT NULL, signals TEXT NOT NULL, origin VARCHAR(8) NOT NULL, '
            . 'name VARCHAR(64) NOT NULL, props TEXT NOT NULL',
        'analytics_event_days' => 'id VARCHAR(32) NOT NULL PRIMARY KEY, day VARCHAR(10) NOT NULL, name VARCHAR(64) NOT NULL, '
            . 'property VARCHAR(32) NOT NULL, value VARCHAR(200) NOT NULL, count INT NOT NULL, visitors INT NOT NULL',
        'analytics_networks' => 'source VARCHAR(32) NOT NULL, seq INT NOT NULL, start_hex VARCHAR(32) NOT NULL, end_hex VARCHAR(32) NOT NULL, '
            . 'asn BIGINT NULL, name VARCHAR(255) NOT NULL, datacenter SMALLINT NOT NULL, width_hex VARCHAR(32) NOT NULL, PRIMARY KEY (source, seq)',
    ];

    /**
     * Columns later schemas added to tables an older one already had. A new database gets them
     * from TABLES; an old one gets an ALTER TABLE here, which leaves its rows as they are (NULL or
     * the default stands for "recorded before": schema 3 is 0.106, schema 4 is 0.107). A NULL
     * source is a row recorded before 0.107 that analytics:rescore has not filled yet.
     */
    private const array ADDED = [
        'analytics_hits' => [
            'same_site_ref' => 'SMALLINT NULL',
            'script' => 'SMALLINT NOT NULL DEFAULT 0',
            'left_ms' => 'INT NULL',
            'engaged' => 'SMALLINT NULL',
            'source' => 'VARCHAR(128) NULL',
            'utm_medium' => 'VARCHAR(128) NULL',
            'utm_campaign' => 'VARCHAR(128) NULL',
            'utm_content' => 'VARCHAR(128) NULL',
            'utm_term' => 'VARCHAR(128) NULL',
            'country' => 'CHAR(2) NULL',
        ],
        'analytics_days' => [
            'measured_visits' => 'INT NOT NULL DEFAULT 0',
            'bounces' => 'INT NOT NULL DEFAULT 0',
            'duration_ms' => 'BIGINT NOT NULL DEFAULT 0',
        ],
    ];

    private const array INDEXES = [
        'analytics_hits_visitor' => 'analytics_hits (day, visitor, ts)',
        'analytics_hits_page' => 'analytics_hits (day, visitor, page_key)',
        'analytics_day_classes_day' => 'analytics_day_classes (day)',
        'analytics_page_days_day' => 'analytics_page_days (day, class, family)',
        'analytics_not_found_days_day' => 'analytics_not_found_days (day)',
        'analytics_agent_days_day' => 'analytics_agent_days (day)',
        'analytics_bot_days_day' => 'analytics_bot_days (day)',
        'analytics_visit_page_days_day' => 'analytics_visit_page_days (day, role)',
        'analytics_device_days_day' => 'analytics_device_days (day, dimension)',
        'analytics_signal_days_day' => 'analytics_signal_days (day)',
        'analytics_dimension_days_day' => 'analytics_dimension_days (day, dimension)',
        'analytics_events_visitor' => 'analytics_events (day, visitor, ts)',
        'analytics_events_page_view' => 'analytics_events (page_view_id)',
        'analytics_event_days_day' => 'analytics_event_days (day, name)',
        'analytics_networks_start' => 'analytics_networks (source, start_hex)',
    ];

    /**
     * Creates the tables and indexes unless the stored schema_version is current.
     *
     * @return bool true when it created or upgraded them, false when they were current
     */
    public static function ensure(RunsSql $db): bool
    {
        if (self::version($db) >= self::VERSION) {
            return false;
        }
        foreach (self::TABLES as $table => $columns) {
            $db->execute("CREATE TABLE IF NOT EXISTS {$table} ({$columns})");
        }
        foreach (self::ADDED as $table => $columns) {
            foreach ($columns as $column => $definition) {
                self::addColumn($db, $table, $column, $definition);
            }
        }
        foreach (self::INDEXES as $name => $on) {
            self::createIndex($db, $name, $on);
        }
        $updated = $db->execute('UPDATE analytics_meta SET value = ? WHERE name = ?', [(string) self::VERSION, 'schema_version']);
        if ($updated === 0 && self::version($db) < self::VERSION) {
            $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?)', ['schema_version', (string) self::VERSION]);
        }

        return true;
    }

    /**
     * The stored schema version; 0 when the tables are not there. Any other database error (a
     * lost connection, a refused login) is thrown, not read as "not migrated".
     */
    public static function version(RunsSql $db): int
    {
        try {
            $rows = $db->rawQuery('SELECT value FROM analytics_meta WHERE name = ?', ['schema_version']);
        } catch (\PDOException $e) {
            if (MissingTable::of($e, $db->dialect()) === null) {
                throw $e;
            }

            return 0;
        }

        return isset($rows[0]['value']) ? (int) $rows[0]['value'] : 0;
    }

    private static function addColumn(RunsSql $db, string $table, string $column, string $definition): void
    {
        try {
            $db->execute("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        } catch (\PDOException $e) {
            // Already there: a table made new in this run, or a run that stopped half way. SQLite
            // says "duplicate column name", MySQL error 1060. Anything else is a failure.
            if (($e->errorInfo[1] ?? null) !== 1060 && !str_contains($e->getMessage(), 'duplicate column name')) {
                throw $e;
            }
        }
    }

    private static function createIndex(RunsSql $db, string $name, string $on): void
    {
        try {
            $db->execute("CREATE INDEX {$name} ON {$on}");
        } catch (\PDOException $e) {
            // Already there from a run that stopped before recording the version: SQLite says
            // "already exists", MySQL error 1061 (duplicate key name). Anything else is a failure.
            if (($e->errorInfo[1] ?? null) !== 1061 && !str_contains($e->getMessage(), 'already exists')) {
                throw $e;
            }
        }
    }
}
