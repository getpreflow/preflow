<?php

declare(strict_types=1);

namespace Preflow\Analytics\Console;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Lists\NetworkLists;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Core\Application;
use Preflow\Core\Context\Contexts;
use Preflow\DevTools\Command\CommandInterface;

/**
 * analytics:lists: downloads the network lists into lists_dir and imports them (NetworkLists):
 * DB-IP's ASN and country lists (the country list unless config geo is off), the AWS, Google Cloud,
 * Oracle and DigitalOcean ranges and the referrer spam list (saved as a file). A source that
 * fails keeps its last import and says why; the command exits 1 only when every source failed.
 * Run it monthly from cron, for instance:
 *
 *     30 4 3 * * cd /path/to/site/current && php preflow analytics:lists
 *
 * @since 0.98.0
 */
final class ListsCommand implements CommandInterface
{
    /**
     * @param (\Closure(): Application)|null $appFactory returns a booted application (tests)
     * @param (\Closure(string): string)|null $fetch url → body (tests); default NetworkLists::get()
     */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
        private readonly ?\Closure $fetch = null,
    ) {
    }

    public function getName(): string
    {
        return 'analytics:lists';
    }

    public function getDescription(): string
    {
        return 'Download and import the network lists (DB-IP ASN and countries, the cloud ranges) and the referrer spam list';
    }

    public function execute(array $args): int
    {
        try {
            $container = $this->app()->container();
            $config = $container->get(AnalyticsConfig::class);
            if (!$config->enabled) {
                echo "Analytics is off (config/analytics.php enabled): no lists imported.\n";

                return 1;
            }
            $lists = new NetworkLists($container->get(AnalyticsStore::class), $config->listsDir, $config->datacenterNames, $this->fetch, $config->geo);
            $results = $lists->update(Contexts::clock()->now());
        } catch (\Throwable $e) {
            echo 'analytics:lists failed: ' . $e->getMessage() . "\n";

            return 1;
        }

        $ok = 0;
        foreach ($results as $result) {
            if ($result['ok']) {
                $ok++;
                printf(
                    $result['source'] === 'referrer-spam' ? "%-13s %d host(s) saved from %s\n" : "%-13s %d range(s) imported from %s\n",
                    $result['source'],
                    $result['segments'],
                    $result['detail'],
                );
            } else {
                printf("%-13s failed: %s It keeps its last import.\n", $result['source'], $result['detail']);
            }
        }

        return $ok === 0 ? 1 : 0;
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
