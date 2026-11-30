<?php

declare(strict_types=1);

namespace Preflow\Analytics\Console;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Work\FinaliseDays;
use Preflow\Core\Application;
use Preflow\Core\Context\Contexts;
use Preflow\DevTools\Command\CommandInterface;

/**
 * analytics:prune: deletes the raw rows older than retention_days now, by the rule pages:work
 * applies after finalising (FinaliseDays::prune(): a day still open keeps its rows). Day totals
 * are never pruned.
 *
 * @since 0.98.0
 */
final class PruneCommand implements CommandInterface
{
    /** @param (\Closure(): Application)|null $appFactory returns a booted application (tests) */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
    ) {
    }

    public function getName(): string
    {
        return 'analytics:prune';
    }

    public function getDescription(): string
    {
        return 'Delete the raw analytics rows older than retention_days now (pages:work does it too)';
    }

    public function execute(array $args): int
    {
        try {
            $container = $this->app()->container();
            if (!$container->get(AnalyticsConfig::class)->enabled) {
                echo "Analytics is off (config/analytics.php enabled): nothing to prune.\n";

                return 0;
            }
            $deleted = $container->get(FinaliseDays::class)->prune(Contexts::clock()->now());
        } catch (\Throwable $e) {
            echo 'analytics:prune failed: ' . $e->getMessage() . "\n";

            return 1;
        }
        echo "analytics:prune deleted {$deleted} raw " . ($deleted === 1 ? 'row' : 'rows') . "\n";

        return 0;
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
