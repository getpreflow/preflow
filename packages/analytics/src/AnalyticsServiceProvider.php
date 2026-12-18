<?php

declare(strict_types=1);

namespace Preflow\Analytics;

use Preflow\Analytics\Behaviour\Checks;
use Preflow\Analytics\Behaviour\DayScoring;
use Preflow\Analytics\Classify\AiAgents;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Classify\ReferrerSpam;
use Preflow\Analytics\Classify\FileCache;
use Preflow\Analytics\Classify\StoredRowClassifier;
use Preflow\Analytics\Counting\AnalyticsObserver;
use Preflow\Analytics\Counting\ExcludedPaths;
use Preflow\Analytics\Counting\LeftOut;
use Preflow\Analytics\Counting\Recorder;
use Preflow\Analytics\Counting\WouldCount;
use Preflow\Analytics\Events\AnalyticsEvents;
use Preflow\Analytics\Http\AnalyticsRoutes;
use Preflow\Analytics\Lists\DatacenterNames;
use Preflow\Analytics\Script\ScriptController;
use Preflow\Analytics\Script\ScriptRoutes;
use Preflow\Analytics\Script\ScriptTokens;
use Preflow\Analytics\Sources\SourceGroups;
use Preflow\Analytics\Sources\Sources;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\NullAnalyticsStore;
use Preflow\Analytics\Store\Schema;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Work\FinaliseDays;
use Preflow\Auth\Access\PermissionRegistry;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Site;
use Preflow\Core\Http\Api\ApiConfig;
use Preflow\Core\Http\NonPublicPaths;
use Preflow\Core\Http\ResponseObservers;
use Preflow\Core\PageCache\PerRequestValues;
use Preflow\Core\Routing\RouterInterface;
use Preflow\Core\Throttle\Throttle;
use Preflow\Core\Work\BackgroundWorks;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\SqliteFile;
use Preflow\Data\Migration\MigrationRegistry;
use Preflow\Data\RunsSql;
use Preflow\Routing\Router;
use Preflow\View\AssetCollector;
use Preflow\View\TemplateEngineInterface;
use Preflow\View\TemplateFunctionDefinition;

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
 * prunes the raw rows past retention_days. While a behaviour check is on (config `behaviour`), it
 * scores each day first (DayScoring, with the rows classed again by StoredRowClassifier);
 * analytics:rescore uses the same DayScoring.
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
 *
 * The page script (since 0.106.0) runs only while analytics and its `script` setting are on and
 * app.key can sign (AppKey::canSign()); otherwise nothing of it exists: no route, no per-request
 * value, and analytics_script() prints ''. On, it adds the script's two routes (ScriptRoutes, under `script_path`, default /--p), the
 * per-request value analytics_token (a page the page cache serves gets a fresh token on every
 * hit, never the one it was stored with) and hands ScriptTokens to the observer, which takes the
 * token at the end of every request. analytics_script() is added wherever preflow/view runs the
 * templates (a suggestion, not a requirement), so a layout can call it whether analytics is on
 * or not. The script path is a non-public path while analytics is on.
 *
 * AnalyticsEvents (since 0.107.0) is bound either way, so an app's code can record events
 * whether analytics is on or not; off, record() does nothing. On, the observer takes the events
 * at the end of every request and the Recorder stores them with the request.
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
            $config->geo,
        ));
        // Always bound, so the app's code records events whether analytics is on or not (off: it does nothing).
        $container->singleton(AnalyticsEvents::class, static fn (Container $c): AnalyticsEvents => $config->enabled
            ? new AnalyticsEvents(true, self::warner($c))
            : new AnalyticsEvents(false));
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
                // Final days from an older schema lack the totals it added (entry, exit and device from 2; visit time, bounces and signal groups from 3;
                // sources, campaigns and countries from 4, "(not recorded)" until analytics:rescore fills them): rebuild those whose raw rows are still
                // kept. Older days stay without them (read as 0).
                $filled = 0;
                foreach ($store->db()->rawQuery('SELECT day FROM analytics_days WHERE is_final = 1 ORDER BY day') as $row) {
                    if ($store->hasRawRows((string) $row['day'])) {
                        $store->rebuild((string) $row['day']);
                        $filled++;
                    }
                }
                if ($filled > 0) {
                    $lines[] = "rebuilt the totals (entry, exit, device, visit time, signal groups, sources and countries) for {$filled} " . ($filled === 1 ? 'day' : 'days');
                }

                return $lines;
            },
            sqlOnly: false,
        );
        $container->singleton(Classifier::class, static fn (): Classifier => new Classifier(
            new AiAgents($config->aiAgents),
            cache: new FileCache($basePath . '/storage/analytics/cache'),
            spam: ReferrerSpam::fromFile($config->listsDir . '/referrer-spam.txt'),
        ));
        $container->singleton(Sources::class, static fn (): Sources => new Sources(new SourceGroups($config->sourceGroups)));
        $container->singleton(StoredRowClassifier::class, static fn (Container $c): StoredRowClassifier => new StoredRowClassifier(
            $c->get(Classifier::class),
            new DatacenterNames($config->datacenterNames),
            $c->get(Sources::class),
        ));
        $container->singleton(DayScoring::class, static fn (Container $c): DayScoring => new DayScoring(
            $c->get(AnalyticsStore::class),
            new Checks($config->behaviour),
            $c->get(StoredRowClassifier::class),
            self::timezone($c, $config),
        ));
        $container->singleton(FinaliseDays::class, static fn (Container $c): FinaliseDays => new FinaliseDays(
            $c->get(AnalyticsStore::class),
            self::timezone($c, $config),
            $config->retentionDays,
            // With every check off a day is finalised as before 0.106: not classed again, not scored.
            $config->behaviour->any() ? $c->get(DayScoring::class) : null,
        ));
        if ($config->script) {
            $container->singleton(ScriptTokens::class, static fn (): ScriptTokens => new ScriptTokens(
                (string) $container->get(Application::class)->config()->get('app.key', ''),
                static fn (): int => Contexts::clock()->now()->getTimestamp(),
            ));
            $container->singleton(ScriptController::class, static fn (Container $c): ScriptController => new ScriptController(
                $c->get(ScriptTokens::class),
                $c->get(AnalyticsStore::class),
                $c->bound(Throttle::class) ? $c->get(Throttle::class) : null,
                dirname(__DIR__) . '/resources/script.js',
                self::warner($c),
            ));
            // The same two rules the counting uses (AnalyticsObserver, Recorder), asked while a page renders.
            $container->singleton(WouldCount::class, static fn (Container $c): WouldCount => new WouldCount(
                new ExcludedPaths($config, $c->get(NonPublicPaths::class), $c->get(ApiConfig::class)),
                new LeftOut($config, self::auth($c), self::access($c)),
            ));
        }
        $container->singleton(Recorder::class, static fn (Container $c): Recorder => new Recorder(
            store: $c->get(AnalyticsStore::class),
            classifier: $c->get(Classifier::class),
            config: $config,
            siteUrl: $c->get(Site::class)->origin,
            timezone: self::timezone($c, $config),
            warn: self::warner($c),
            auth: self::auth($c),
            access: self::access($c),
            sources: $c->get(Sources::class),
        ));
    }

    public function boot(Container $container): void
    {
        $tokens = self::scriptTokens($container);
        self::templateFunction($container, $tokens);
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
                tokens: $tokens,
                siteHost: self::siteHost($container),
                events: $container->get(AnalyticsEvents::class),
            ));
            $container->get(NonPublicPaths::class)->add($config->scriptPath);
            if ($tokens !== null) {
                // A stored page holds a placeholder in place of the token; every hit fills in a fresh one.
                // A request that would not be counted (staff on a cached page, …) gets none, so the script stays idle.
                $container->get(PerRequestValues::class)->register('analytics_token', static fn (): ?string => $container->get(WouldCount::class)->current()
                    ? $tokens->current() ?? $tokens->issue()
                    : null);
                self::scriptRoutes($container, $config->scriptPath);
            }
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

    /** The page script's tokens while it is on: analytics and `script` on, and a key that can sign; else null. */
    private static function scriptTokens(Container $c): ?ScriptTokens
    {
        $config = $c->get(AnalyticsConfig::class);
        if (!$config->enabled || !$config->script) {
            return null;
        }
        $tokens = $c->get(ScriptTokens::class);

        return $tokens->canSign() ? $tokens : null;
    }

    /**
     * analytics_script(), where preflow/view runs the templates: the script tag with the CSP nonce
     * and the request's token, or '' while the script is off or the request would not be counted
     * (WouldCount: not a GET, an excluded or non-public path, a viewer who is left out).
     */
    private static function templateFunction(Container $c, ?ScriptTokens $tokens): void
    {
        if (!interface_exists(TemplateEngineInterface::class) || !$c->has(TemplateEngineInterface::class)) {
            return;
        }
        $c->get(TemplateEngineInterface::class)->addFunction(new TemplateFunctionDefinition(
            name: 'analytics_script',
            callable: static function () use ($c, $tokens): string {
                // Nothing for a request that would not be counted: there would be no row for its token.
                $token = $tokens !== null && $c->get(WouldCount::class)->current() ? $tokens->issue() : null;
                if ($token === null) {
                    return '';
                }
                $nonce = class_exists(AssetCollector::class) && $c->has(AssetCollector::class) ? $c->get(AssetCollector::class)->getNonce() : '';

                $config = $c->get(AnalyticsConfig::class);
                // The hosts that are this site (the same two AnalyticsObserver treats as a same-site referrer).
                // A token means WouldCount saw a request, so there is a render context here.
                $hosts = array_unique(array_filter([
                    strtolower((string) Contexts::current()->request?->request?->getUri()->getHost()),
                    self::siteHost($c),
                ]));

                return '<script src="' . $config->scriptPath . '/s.js"'
                    . ($nonce !== '' ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES) . '"' : '')
                    . ' data-analytics="' . htmlspecialchars($token, ENT_QUOTES) . '"'
                    . ' data-hosts="' . htmlspecialchars(implode(' ', $hosts), ENT_QUOTES) . '"'
                    . ' data-downloads="' . htmlspecialchars(implode(' ', $config->downloadExtensions), ENT_QUOTES) . '" defer></script>';
            },
            isSafe: true,
        ));
    }

    /** The page script's routes (compiled once into the boot manifest, as the REST routes). */
    private static function scriptRoutes(Container $c, string $prefix): void
    {
        if (!$c->has(RouterInterface::class)) {
            return;
        }
        $router = $c->get(RouterInterface::class);
        if ($router instanceof Router) {
            $router->getCollection()->addMany($router->compiled('analytics.script' . $prefix, static fn (): array => ScriptRoutes::entries($prefix)));
        }
    }

    /** Logs a warning: the app's logger, or PHP's error log. */
    private static function warner(Container $c): \Closure
    {
        return static function (string $message) use ($c): void {
            if (interface_exists(\Psr\Log\LoggerInterface::class) && $c->has(\Psr\Log\LoggerInterface::class)) {
                $c->get(\Psr\Log\LoggerInterface::class)->warning($message);
            } else {
                error_log($message);
            }
        };
    }

    private static function auth(Container $c): ?\Preflow\Auth\AuthManager
    {
        return class_exists(\Preflow\Auth\AuthManager::class) && $c->bound(\Preflow\Auth\AuthManager::class) ? $c->get(\Preflow\Auth\AuthManager::class) : null;
    }

    private static function access(Container $c): ?\Preflow\Auth\Access\Access
    {
        return class_exists(\Preflow\Auth\Access\Access::class) && $c->bound(\Preflow\Auth\Access\Access::class) ? $c->get(\Preflow\Auth\Access\Access::class) : null;
    }

    /** The host of the site URL (app.url), lower case; null without one. */
    private static function siteHost(Container $c): ?string
    {
        $url = $c->get(Application::class)->config()->get('app.url');
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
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
