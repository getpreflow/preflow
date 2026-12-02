<?php

declare(strict_types=1);

namespace Preflow\DevTools\Command;

use Preflow\Core\Application;
use Preflow\Core\PageCache\PageCacheMiddleware;
use Preflow\Core\PageCache\Refresher;
use Preflow\Core\Work\BackgroundWorks;
use Psr\Log\LoggerInterface;

/**
 * pages:work [--budget=50]: rebuilds the pages the page cache queued (writes, stale pages, a
 * deploy's warm-up) for up to the budget in seconds. For the cron, every minute:
 *
 *     * * * * * cd /path/to/site/current && php preflow pages:work >/dev/null 2>&1
 *
 * Rebuilds render through the whole app as anonymous visitors (preflow/core's Refresher::work()).
 * The queue's leases keep it from building a page the work after a response is building.
 *
 * Then it runs the background work the app registered (Preflow\Core\Work\BackgroundWorks, since
 * 0.98.0) with what is left of the budget, also with the page cache off or its queue failing.
 * A queue or a work that throws is printed and logged, the others still run, and the command
 * exits with 1.
 */
final class PagesWorkCommand implements CommandInterface
{
    public const float DEFAULT_BUDGET = 50.0;

    /** @param (\Closure(): Application)|null $appFactory returns a booted application */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
    ) {}

    public function getName(): string { return 'pages:work'; }

    public function getDescription(): string { return 'Rebuild the pages the page cache queued and run the background work, for the cron (pages:work [--budget=50] seconds)'; }

    public function execute(array $args): int
    {
        $budget = self::DEFAULT_BUDGET;
        foreach ($args as $arg) {
            $value = PagesRefreshCommand::budget($arg);
            if ($value === null) {
                echo "Unknown option: {$arg} (pages:work [--budget=SECONDS])\n";

                return 1;
            }
            $budget = $value;
        }

        try {
            $app = $this->app();
        } catch (\Throwable $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");

            return 1;
        }
        $deadline = microtime(true) + $budget;
        // A failing queue never keeps the background work from running.
        $queued = true;
        try {
            $this->workTheQueue($app, $budget);
        } catch (\Throwable $e) {
            $queued = false;
            $this->failed($app, sprintf('The page cache queue failed: %s', $e->getMessage()), $e);
        }
        $worked = $this->runBackgroundWork($app, $deadline);

        return $queued && $worked ? 0 : 1;
    }

    /**
     * Prints $line and logs it as an error, where the app has a logger. A logger that fails is
     * said on the output, never thrown: the next work still runs.
     */
    private function failed(Application $app, string $line, \Throwable $e): void
    {
        echo $line . "\n";
        $container = $app->container();
        if (!interface_exists(LoggerInterface::class) || !$container->bound(LoggerInterface::class)) {
            return;
        }
        try {
            $container->get(LoggerInterface::class)->error($line, ['exception' => $e]);
        } catch (\Throwable $logged) {
            echo 'The logger failed too: ' . $logged->getMessage() . "\n";
        }
    }

    /** Rebuilds what the page cache queued, within $budget seconds, and says how it went. */
    private function workTheQueue(Application $app, float $budget): void
    {
        $container = $app->container();
        if (!$container->bound(Refresher::class)) {
            echo "The page cache is off: nothing to rebuild.\n";

            return;
        }
        if (!$container->bound(PageCacheMiddleware::class)) {
            echo "The page cache does not store pages with app.debug on: nothing rebuilt.\n";

            return;
        }
        $refresher = $container->get(Refresher::class);
        $started = microtime(true);
        $rebuilt = $refresher->work($budget);
        printf("Rebuilt %d page(s) in %.1f s; %d queued.\n", $rebuilt, microtime(true) - $started, $refresher->queued());
    }

    /**
     * Runs each background work the app registered, in the order added, with what is left until
     * $deadline (0 once it passed). A work that throws is printed and logged; the others still
     * run. False when one threw.
     */
    private function runBackgroundWork(Application $app, float $deadline): bool
    {
        $container = $app->container();
        if (!$container->bound(BackgroundWorks::class)) {
            return true;
        }
        $ok = true;
        foreach ($container->get(BackgroundWorks::class)->all() as $work) {
            $name = $work->name();
            try {
                $work->run(max(0.0, $deadline - microtime(true)));
            } catch (\Throwable $e) {
                $ok = false;
                $this->failed($app, sprintf('Background work %s failed: %s', $name, $e->getMessage()), $e);
            }
        }

        return $ok;
    }

    private function app(): Application
    {
        if ($this->appFactory !== null) {
            return ($this->appFactory)();
        }
        $app = Application::create(getcwd() ?: '.');
        $app->boot();

        return $app;
    }
}
