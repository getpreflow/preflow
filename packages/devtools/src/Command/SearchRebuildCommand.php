<?php

declare(strict_types=1);

namespace Preflow\DevTools\Command;

use Preflow\Core\Application;
use Preflow\Data\Search\SearchRebuild;

/**
 * search:rebuild [type] — writes the search text (Preflow\Data\Search\SearchTexts, "_search") of
 * every record of the types that keep one ("searchValues": true, or a field "searchable": true),
 * their published copies included; with a type key, of that type only. Run it once after switching
 * search of structured values on (after `preflow migrate` has added the column): saves keep the
 * text up to date from then on. Writes only the search text (no change date, version or revision
 * moves), 200 records at a time; prints one line per table ("post: 132 records"). `db:check` and
 * `migrate` name the types whose records have none yet.
 *
 * @since 0.95.0
 */
final class SearchRebuildCommand implements CommandInterface
{
    /** @param (\Closure(): Application)|null $appFactory returns a booted application (tests) */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
    ) {}

    public function getName(): string { return 'search:rebuild'; }

    public function getDescription(): string { return 'Write the search text of every record of the types that search their structured values ([type])'; }

    public function execute(array $args): int
    {
        $type = null;
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--')) {
                $type ??= $arg;
            }
        }
        try {
            $container = $this->app()->container();
            if (!$container->bound(SearchRebuild::class)) {
                throw new \RuntimeException('No data layer is set up (config/data.php).');
            }
            $lines = $container->get(SearchRebuild::class)->run($type);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'search:rebuild — ' . $e->getMessage() . "\n");

            return 1;
        }
        if ($lines === []) {
            echo "search:rebuild — no type keeps a search text (switch it on with \"searchValues\": true in a model file)\n";

            return 0;
        }
        foreach ($lines as $line) {
            echo $line . "\n";
        }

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
