<?php

declare(strict_types=1);

namespace Preflow\Analytics\Console;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\AnalyticsReader;
use Preflow\Analytics\Export\Csv;
use Preflow\Core\Application;
use Preflow\DevTools\Command\CommandInterface;

/**
 * analytics:export <table> <from> [<to>] [--output=<file>]: one table of the period as CSV (the
 * same file the REST route /export/{table}.csv gives), to the screen or, with --output, to a
 * file. The whole table, not a top-N, written line by line as it is read, so a long period never
 * sits in memory. "to" is "from" when left out, as for analytics:rescore.
 *
 * Without --output the standard output is the CSV (`preflow analytics:export pages … > pages.csv`),
 * so every message that is not CSV (a usage error, analytics off, a failure) goes to the standard
 * error: it never ends up in the file as if it were a line of the table.
 *
 * @since 0.107.0
 */
final class ExportCommand implements CommandInterface
{
    private const string USAGE = 'Usage: preflow analytics:export <table> <from> [<to>] [--output=<file>] (days as YYYY-MM-DD)';

    /**
     * @param (\Closure(): Application)|null $appFactory returns a booted application (tests)
     * @param resource|null $stderr where messages that are not CSV go (default STDERR)
     */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
        private readonly mixed $stderr = null,
    ) {
    }

    public function getName(): string
    {
        return 'analytics:export';
    }

    public function getDescription(): string
    {
        return 'Write one analytics table of a period as CSV (analytics:export <table> <from> [<to>] [--output=<file>]; the whole table)';
    }

    public function execute(array $args): int
    {
        $output = null;
        $rest = [];
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--output=')) {
                $output = substr($arg, 9);
            } else {
                $rest[] = $arg;
            }
        }
        if (in_array('--help', $rest, true) || count($rest) < 2 || count($rest) > 3 || $output === '') {
            $usage = self::USAGE . "\n\nTables: " . implode(', ', array_keys(AnalyticsReader::EXPORT_COLUMNS)) . "\n";
            if (in_array('--help', $rest, true)) {
                echo $usage;

                return 0;
            }
            $this->error($usage);

            return 1;
        }
        [$table, $from] = $rest;
        $to = $rest[2] ?? $from;

        $handle = null;
        try {
            $container = $this->app()->container();
            if (!$container->get(AnalyticsConfig::class)->enabled) {
                $this->error("Analytics is off (config/analytics.php enabled): nothing to export.\n");

                return 0;
            }
            $reader = $container->get(AnalyticsReader::class);
            $rows = $reader->export($table, $from, $to);
            if ($output !== null) {
                $handle = @fopen($output, 'wb');
                if ($handle === false) {
                    throw new \RuntimeException("Cannot write {$output}.");
                }
            }
            $count = 0;
            foreach (Csv::stream(AnalyticsReader::EXPORT_COLUMNS[$table], $rows) as $line) {
                if ($handle !== null) {
                    fwrite($handle, $line);
                } else {
                    echo $line;
                }
                $count++;
            }
        } catch (\Throwable $e) {
            $this->error('analytics:export failed: ' . $e->getMessage() . "\n");

            return 1;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        if ($output !== null) {
            $rows = $count - 1;
            echo "analytics:export wrote {$rows} " . ($rows === 1 ? 'row' : 'rows') . " of {$table} to {$output}\n";
        }

        return 0;
    }

    private function error(string $message): void
    {
        fwrite($this->stderr ?? STDERR, $message);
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
