<?php

declare(strict_types=1);

namespace Preflow\Analytics;

use Preflow\Analytics\Classify\AiAgents;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Classify\FileCache;
use Preflow\Analytics\Counting\AnalyticsObserver;
use Preflow\Analytics\Counting\Recorder;
use Preflow\Analytics\Http\AnalyticsRoutes;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\NullAnalyticsStore;
use Preflow\Analytics\Store\Schema;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Work\FinaliseDays;
use Preflow\Auth\Access\PermissionRegistry;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Core\Context\Site;
use Preflow\Core\Http\Api\ApiConfig;
use Preflow\Core\Http\NonPublicPaths;
use Preflow\Core\Http\ResponseObservers;
use Preflow\Core\Routing\RouterInterface;
use Preflow\Core\Work\BackgroundWorks;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\SqliteFile;
use Preflow\Data\Migration\MigrationRegistry;
use Preflow\Data\RunsSql;
use Preflow\Routing\Router;

/**
 * Binds AnalyticsConfig (config/analytics.php; a missing file means off) and the AnalyticsStore,
 * and declares the permissions analytics.view and analytics.manage (group Analytics) where
 * preflow/auth is installed.
 *
 * Off (the default) it binds NullAnalyticsStore and does nothing else: no storage is opened, no
 * table is registered, nothing runs per request.
 *
 * On, AnalyticsObserver sees every response and hands what it counts to the Recorder, which
 * stores it after the response has gone out (Classifier classes it). FinaliseDays joins
 * pages:work's background work: it finalises the days whose end plus two hours has passed and
 * prunes the raw rows past retention_days.
 *
 * The store is SqlAnalyticsStore on the storage `storage` names: a storage of
 * config/data.php that runs SQL, or, for 'analytics' when no storage has that name, the package's
 * own SQLite file storage/analytics/analytics.sqlite. Any other name fails at boot, naming it.
 * `preflow migrate` makes the tables (the step "analytics.tables", on any site storage).
 *
 * AnalyticsReader is bound either way (off, it reads the empty NullAnalyticsStore), so a site's
 * own code can read the stats in PHP. The REST routes (Http\AnalyticsRoutes, under the first API
 * prefix of config/api.php) are registered only while analytics is on, the site has an API
 * prefix, and preflow/auth is set up (config/auth.php): they answer only who holds
 * analytics.view, and without auth nobody can hold it, so they would only ever refuse.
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
        $container->singleton(AnalyticsReader::class, static fn (Container $c): AnalyticsReader => new AnalyticsReader(
            $c->get(AnalyticsStore::class),
            self::timezone($c, $config),
        ));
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
            // migrate prints the lines a step returns: one when the tables were made or upgraded, none when current.
            static function () use ($container): array {
                $store = $container->get(SqlAnalyticsStore::class);
                $before = Schema::version($store->db());
                if (!Schema::ensure($store->db())) {
                    return [];
                }
                $lines = [$before === 0
                    ? 'created the analytics tables (schema ' . Schema::VERSION . ')'
                    : "upgraded the analytics tables from schema {$before} to " . Schema::VERSION];
                // Final days from an older schema lack the totals it added (entry, exit and device from 2; visit time, bounces and signal groups from 3): rebuild
                // those whose raw rows are still kept. Older days stay without them (read as 0).
                $filled = 0;
                foreach ($store->db()->rawQuery('SELECT day FROM analytics_days WHERE is_final = 1 ORDER BY day') as $row) {
                    if ($store->hasRawRows((string) $row['day'])) {
                        $store->rebuild((string) $row['day']);
                        $filled++;
                    }
                }
                if ($filled > 0) {
                    $lines[] = "rebuilt the totals (entry, exit, device, visit time and signal groups) for {$filled} " . ($filled === 1 ? 'day' : 'days');
                }

                return $lines;
            },
            sqlOnly: false,
        );
        $container->singleton(FinaliseDays::class, static fn (Container $c): FinaliseDays => new FinaliseDays(
            $c->get(AnalyticsStore::class),
            self::timezone($c, $config),
            $config->retentionDays,
        ));
        $container->singleton(Classifier::class, static fn (): Classifier => new Classifier(
            new AiAgents($config->aiAgents),
            cache: new FileCache($basePath . '/storage/analytics/cache'),
        ));
        $container->singleton(Recorder::class, static fn (Container $c): Recorder => new Recorder(
            store: $c->get(AnalyticsStore::class),
            classifier: $c->get(Classifier::class),
            config: $config,
            siteUrl: $c->get(Site::class)->origin,
            timezone: self::timezone($c, $config),
            warn: static function (string $message) use ($c): void {
                if (interface_exists(\Psr\Log\LoggerInterface::class) && $c->has(\Psr\Log\LoggerInterface::class)) {
                    $c->get(\Psr\Log\LoggerInterface::class)->warning($message);
                } else {
                    error_log($message);
                }
            },
            auth: class_exists(\Preflow\Auth\AuthManager::class) && $c->bound(\Preflow\Auth\AuthManager::class) ? $c->get(\Preflow\Auth\AuthManager::class) : null,
            access: class_exists(\Preflow\Auth\Access\Access::class) && $c->bound(\Preflow\Auth\Access\Access::class) ? $c->get(\Preflow\Auth\Access\Access::class) : null,
        ));
    }

    public function boot(Container $container): void
    {
        if ($container->get(AnalyticsConfig::class)->enabled) {
            // Resolve the storage and the timezone now, so a wrong one fails at boot, not on the first count.
            $container->get(AnalyticsStore::class);
            $config = $container->get(AnalyticsConfig::class);
            self::timezone($container, $config);
            $container->get(ResponseObservers::class)->add(new AnalyticsObserver(
                config: $config,
                nonPublic: $container->get(NonPublicPaths::class),
                api: $container->get(ApiConfig::class),
                app: $container->get(Application::class),
                recorder: static fn (): Recorder => $container->get(Recorder::class),
            ));
            $container->get(BackgroundWorks::class)->add($container->get(FinaliseDays::class));
            self::routes($container);
        }
    }

    /**
     * The REST routes, under the first API prefix, where preflow/auth is set up (AuthManager is
     * bound only with config/auth.php; without it Access lets everyone through, as there is
     * nobody to restrict, so the stats would be public).
     */
    private static function routes(Container $c): void
    {
        if (!class_exists(\Preflow\Auth\AuthManager::class) || !$c->bound(\Preflow\Auth\AuthManager::class)
            || !$c->bound(\Preflow\Auth\Access\Access::class) || !$c->has(RouterInterface::class)) {
            return;
        }
        $prefix = $c->get(ApiConfig::class)->prefixes[0] ?? null;
        $router = $c->get(RouterInterface::class);
        if ($prefix !== null && $router instanceof Router) {
            // Compiled once into the boot manifest (`preflow optimize`); the prefix comes from config.
            $router->getCollection()->addMany($router->compiled('analytics', static fn (): array => AnalyticsRoutes::entries($prefix)));
        }
    }

    /** analytics.timezone, else app.timezone, else PHP's. */
    private static function timezone(Container $container, AnalyticsConfig $config): \DateTimeZone
    {
        $name = $config->timezone ?? $container->get(Application::class)->config()->get('app.timezone');
        if (!is_string($name) || $name === '') {
            return new \DateTimeZone(date_default_timezone_get());
        }
        try {
            return new \DateTimeZone($name);
        } catch (\Exception) {
            throw new \InvalidArgumentException(sprintf('config/analytics.php timezone (or app.timezone) "%s" is not a timezone name.', $name));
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
