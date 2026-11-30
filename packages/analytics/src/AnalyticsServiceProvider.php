<?php

declare(strict_types=1);

namespace Preflow\Analytics;

use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\NullAnalyticsStore;
use Preflow\Analytics\Store\Schema;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Auth\Access\PermissionRegistry;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\SqliteFile;
use Preflow\Data\Migration\MigrationRegistry;
use Preflow\Data\RunsSql;

/**
 * Binds AnalyticsConfig (config/analytics.php; a missing file means off) and the AnalyticsStore,
 * and declares the permissions analytics.view and analytics.manage (group Analytics) where
 * preflow/auth is installed.
 *
 * Off (the default) it binds NullAnalyticsStore and does nothing else: no storage is opened, no
 * table is registered, nothing runs per request.
 *
 * On, the store is SqlAnalyticsStore on the storage `storage` names: a storage of
 * config/data.php that runs SQL, or, for 'analytics' when no storage has that name, the package's
 * own SQLite file storage/analytics/analytics.sqlite. Any other name fails at boot, naming it.
 * `preflow migrate` makes the tables (the step "analytics.tables", on any site storage).
 */
final class AnalyticsServiceProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        if ($container->bound(PermissionRegistry::class)) {
            $registry = $container->get(PermissionRegistry::class);
            foreach (['analytics.view' => 'View the site\'s analytics', 'analytics.manage' => 'Manage analytics: re-score days and update lists'] as $name => $label) {
                if (!$registry->isDeclared($name)) {
                    $registry->declare($name, $label, 'Analytics');
                }
            }
        }

        $basePath = $container->get(Application::class)->basePath();
        $config = AnalyticsConfig::from(self::file($basePath . '/config/analytics.php'), $basePath);
        $container->instance(AnalyticsConfig::class, $config);
        if (!$config->enabled) {
            $container->singleton(AnalyticsStore::class, static fn (): AnalyticsStore => new NullAnalyticsStore());

            return;
        }

        $container->singleton(SqlAnalyticsStore::class, static fn (Container $c): SqlAnalyticsStore => new SqlAnalyticsStore(
            self::storage($c->get(DataManager::class), $config->storage, $basePath),
        ));
        $container->singleton(AnalyticsStore::class, static fn (Container $c): AnalyticsStore => $c->get(SqlAnalyticsStore::class));
        $container->get(MigrationRegistry::class)->afterMigrate(
            'analytics.tables',
            static fn () => Schema::ensure($container->get(SqlAnalyticsStore::class)->db()),
            sqlOnly: false,
        );
    }

    public function boot(Container $container): void
    {
        if ($container->get(AnalyticsConfig::class)->enabled) {
            // Resolve the storage now, so a wrong `storage` fails at boot, not on the first count.
            $container->get(AnalyticsStore::class);
        }
    }

    /** The storage named $name if it runs SQL; the package's own SQLite file for 'analytics'. */
    private static function storage(DataManager $data, string $name, string $basePath): RunsSql
    {
        if (in_array($name, $data->driverNames(), true)) {
            $driver = $data->driver($name);
            if ($driver instanceof RunsSql) {
                return $driver;
            }
        }
        if ($name === 'analytics') {
            return SqliteFile::open($basePath . '/storage/analytics/analytics.sqlite');
        }

        throw new \RuntimeException(sprintf(
            'config/analytics.php storage "%s" is not a storage of config/data.php that runs SQL. Name one (SQLite or MySQL), or leave it at "analytics" for the package\'s own SQLite file.',
            $name,
        ));
    }

    /** @return array<string, mixed> */
    private static function file(string $path): array
    {
        $config = is_file($path) ? require $path : [];

        return is_array($config) ? $config : [];
    }
}
