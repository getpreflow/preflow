<?php

declare(strict_types=1);

namespace Preflow\DevTools\Command;

use Preflow\Core\Application;
use Preflow\Data\DataManager;
use Preflow\Data\Html\BlankStarts;
use Preflow\Data\Schema\RecordTables;

/**
 * richtext:blank-starts [type] — names every rich text value that starts with an empty paragraph
 * (Preflow\Data\Html\BlankStarts: "<div><br>…", "<p><br>…", "<p>&nbsp;</p>"), one line each:
 * "post p1: body [de]", "page home: sections › <uid>.body". Through 0.102.0 Folio's rich text
 * editor read a stored <p> as "<div><br>…" and saved it so. Read only: it writes nothing, and exits
 * 0 with or without findings (1 only when it cannot read: no data layer, an unknown type). Reads
 * every type of the registry and every record table the packages register (publishing's published
 * copies); with a type key, that type's tables only.
 *
 * @since 0.102.1
 */
final class RichTextBlankStartsCommand implements CommandInterface
{
    /**
     * @param (\Closure(): Application)|null $appFactory returns a booted application (tests)
     * @param resource|null $stderr where a failure is written (default STDERR)
     */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
        private readonly mixed $stderr = null,
    ) {}

    public function getName(): string { return 'richtext:blank-starts'; }

    public function getDescription(): string { return 'List rich text values that start with an empty paragraph, read only ([type])'; }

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
            if (!$container->bound(DataManager::class)) {
                throw new \RuntimeException('No data layer is set up (config/data.php).');
            }
            $dm = $container->get(DataManager::class);
            $lines = (new BlankStarts($dm, static function () use ($container, $dm): array {
                $defs = [];
                $registry = $dm->getTypeRegistry();
                foreach ($registry?->keys() ?? [] as $key) {
                    $defs[] = $registry->get($key);
                }
                if ($container->bound(RecordTables::class)) {
                    foreach ($container->get(RecordTables::class)->all() as $entry) {
                        $defs[] = $entry['def'];
                    }
                }

                return $defs;
            }))->lines($type);
        } catch (\Throwable $e) {
            fwrite($this->stderr ?? STDERR, 'richtext:blank-starts — ' . $e->getMessage() . "\n");

            return 1;
        }
        if ($lines === []) {
            echo "richtext:blank-starts — no rich text value starts with an empty paragraph.\n";

            return 0;
        }
        foreach ($lines as $line) {
            echo $line . "\n";
        }
        $count = count($lines);
        echo 'richtext:blank-starts — ' . $count . ' rich text ' . ($count === 1 ? 'value starts' : 'values start')
            . " with an empty paragraph. Read only: nothing was changed. Open each in Folio and delete the empty first line.\n";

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
