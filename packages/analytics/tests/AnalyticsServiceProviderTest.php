<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\NullAnalyticsStore;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Auth\Access\PermissionRegistry;
use Preflow\Data\DataManager;
use Preflow\Data\Migration\MigrationRegistry;

final class AnalyticsServiceProviderTest extends AnalyticsAppTestCase
{
    public function test_off_by_default_binds_the_null_store(): void
    {
        $c = $this->app()->container();

        $this->assertInstanceOf(NullAnalyticsStore::class, $c->get(AnalyticsStore::class));
        $this->assertFalse($c->get(AnalyticsConfig::class)->enabled);
        $this->assertArrayNotHasKey('analytics.tables', $c->get(MigrationRegistry::class)->steps());
        $this->assertDirectoryDoesNotExist($this->dir . '/storage/analytics');
        $null = $c->get(AnalyticsStore::class);
        $this->assertFalse($null->ready());
        $this->assertSame([], $null->days('2026-11-01', '2026-11-30'));
    }

    /** `preflow migrate` prints the lines a step returns, so the step returns a list, never null. */
    public function test_the_migrate_step_returns_its_lines(): void
    {
        $this->analytics(['enabled' => true]);
        $step = $this->app()->container()->get(MigrationRegistry::class)->steps()['analytics.tables'];

        $this->assertSame(['created the analytics tables (schema 4)'], $step());
        $this->assertSame([], $step(), 'current tables: nothing to say');
    }

    public function test_the_upgrade_fills_past_final_days(): void
    {
        $this->analytics(['enabled' => true]);
        $step = $this->app()->container()->get(MigrationRegistry::class)->steps()['analytics.tables'];
        $step();
        $store = $this->app()->container()->get(SqlAnalyticsStore::class);
        $db = $store->db();
        $this->hitAt('2026-11-20 10:00:00');
        $this->hitAt('2026-11-21 10:00:00');
        $store->finalise('2026-11-20');
        $store->finalise('2026-11-21');
        $store->pruneRawRows('2026-11-21');
        // Back to schema 1: the new tables are gone.
        $db->execute('DROP TABLE analytics_visit_page_days');
        $db->execute('DROP TABLE analytics_device_days');
        $db->execute('UPDATE analytics_meta SET value = ? WHERE name = ?', ['1', 'schema_version']);

        $this->assertSame(
            ['upgraded the analytics tables from schema 1 to 4', 'rebuilt the totals (entry, exit, device, visit time, signal groups, sources and countries) for 1 day'],
            $step(),
            'only the final day that still has raw rows is rebuilt',
        );
        $this->assertSame(2, (int) $db->rawQuery('SELECT COUNT(*) AS n FROM analytics_visit_page_days WHERE day = ?', ['2026-11-21'])[0]['n'], 'an entry and an exit row');
        $this->assertSame(0, (int) $db->rawQuery('SELECT COUNT(*) AS n FROM analytics_visit_page_days WHERE day = ?', ['2026-11-20'])[0]['n'], 'no raw rows, nothing to fill');
        $this->assertSame([], $step());
    }

    public function test_the_upgrade_from_2_fills_the_visit_time_columns(): void
    {
        $this->analytics(['enabled' => true]);
        $step = $this->app()->container()->get(MigrationRegistry::class)->steps()['analytics.tables'];
        $step();
        $store = $this->app()->container()->get(SqlAnalyticsStore::class);
        $db = $store->db();
        $this->hitAt('2026-11-21 10:00:00');
        $store->finalise('2026-11-21');
        // A beacon arrived while the day was open; the day's totals were made before the columns existed.
        $db->execute('UPDATE analytics_hits SET left_ms = 4000, engaged = 0');
        $db->execute('UPDATE analytics_meta SET value = ? WHERE name = ?', ['2', 'schema_version']);

        $this->assertSame(
            ['upgraded the analytics tables from schema 2 to 4', 'rebuilt the totals (entry, exit, device, visit time, signal groups, sources and countries) for 1 day'],
            $step(),
        );
        $day = $db->rawQuery('SELECT measured_visits, bounces, duration_ms FROM analytics_days WHERE day = ?', ['2026-11-21'])[0];
        $this->assertSame([1, 1, 4000], [(int) $day['measured_visits'], (int) $day['bounces'], (int) $day['duration_ms']]);
    }

    public function test_default_storage_is_its_own_sqlite_file(): void
    {
        $this->analytics(['enabled' => true]);
        $c = $this->app()->container();

        $store = $c->get(AnalyticsStore::class);
        $this->assertInstanceOf(SqlAnalyticsStore::class, $store);
        $this->assertFalse($store->ready(), 'no tables before migrate');
        $this->migrate();

        $this->assertTrue($store->ready());
        $this->assertFileExists($this->dir . '/storage/analytics/analytics.sqlite');
        $site = $c->get(DataManager::class)->raw("SELECT name FROM sqlite_master WHERE name LIKE 'analytics_%'", [], 'sqlite');
        $this->assertSame([], $site, 'nothing in the site\'s own database');
    }

    public function test_the_classifier_keeps_its_parsed_rules_in_storage(): void
    {
        $this->analytics(['enabled' => true]);

        $this->app()->container()->get(Classifier::class)->classify('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', [], null);

        $this->assertNotEmpty(glob($this->dir . '/storage/analytics/cache/*.php') ?: [], 'DeviceDetector\'s rules, as PHP files');
    }

    public function test_a_named_sql_storage_is_used(): void
    {
        $this->analytics(['enabled' => true, 'storage' => 'sqlite']);
        $this->migrate();

        $this->assertTrue($this->app()->container()->get(AnalyticsStore::class)->ready());
        $this->assertFileDoesNotExist($this->dir . '/storage/analytics/analytics.sqlite');
        $site = $this->app()->container()->get(DataManager::class)->raw("SELECT name FROM sqlite_master WHERE name = 'analytics_hits'", [], 'sqlite');
        $this->assertCount(1, $site);
    }

    public function test_an_unknown_storage_name_fails_at_boot_with_the_name(): void
    {
        $this->analytics(['enabled' => true, 'storage' => 'warehouse']);

        $this->expectExceptionMessage('warehouse');
        $this->app();
    }

    public function test_a_storage_without_sql_fails_at_boot_with_the_name(): void
    {
        $this->analytics(['enabled' => true, 'storage' => 'json']);

        $this->expectExceptionMessage('"json"');
        $this->app();
    }

    public function test_permissions_are_declared(): void
    {
        $registry = $this->app()->container()->get(PermissionRegistry::class);

        $this->assertTrue($registry->isDeclared('analytics.view'));
        $this->assertTrue($registry->isDeclared('analytics.manage'));
    }

    public function test_config_defaults_and_overrides(): void
    {
        $defaults = AnalyticsConfig::from([], '/site');
        $this->assertFalse($defaults->enabled);
        $this->assertSame('analytics', $defaults->storage);
        $this->assertSame(30, $defaults->retentionDays);
        $this->assertSame([], $defaults->excludePaths);
        $this->assertFalse($defaults->excludeSignedIn);
        $this->assertSame([], $defaults->queryAllowlist);
        $this->assertNull($defaults->timezone);
        $this->assertSame('/site/storage/analytics/lists', $defaults->listsDir);
        $this->assertSame([], $defaults->aiAgents);
        $this->assertSame([], $defaults->datacenterNames);
        $this->assertFalse($defaults->script, "the page script is off by default");

        $set = AnalyticsConfig::from([
            'enabled' => true,
            'retention_days' => 14,
            'exclude_paths' => ['/intern'],
            'query_allowlist' => ['q'],
            'timezone' => 'Europe/Zurich',
            'lists_dir' => '/var/lists',
            'ai_agents' => ['NewAgent' => ['family' => 'New', 'kind' => 'user']],
            'datacenter_names' => ['Example Hosting'],
            'script' => true,
        ], '/site');
        $this->assertTrue($set->enabled);
        $this->assertSame(14, $set->retentionDays);
        $this->assertSame(['/intern'], $set->excludePaths);
        $this->assertSame(['q'], $set->queryAllowlist);
        $this->assertSame('Europe/Zurich', $set->timezone);
        $this->assertSame('/var/lists', $set->listsDir);
        $this->assertSame(['NewAgent' => ['family' => 'New', 'kind' => 'user']], $set->aiAgents);
        $this->assertSame(['Example Hosting'], $set->datacenterNames);
        $this->assertTrue($set->script);

        // Absolute on Windows too; anything else is relative to the app.
        foreach (['C:\\lists' => 'C:\\lists', 'D:/lists' => 'D:/lists', '\\\\server\\lists' => '\\\\server\\lists', 'lists' => '/site/lists'] as $dir => $expected) {
            $this->assertSame($expected, AnalyticsConfig::from(['lists_dir' => $dir], '/site')->listsDir, $dir);
        }

        $this->expectExceptionMessage('retention_days');
        AnalyticsConfig::from(['retention_days' => 'soon'], '/site');
    }
}
