<?php

declare(strict_types=1);

namespace Preflow\DevTools\Command;

use Preflow\Core\Application;
use Preflow\Core\PageCache\ChangeLog;
use Preflow\Data\DataManager;
use Preflow\Data\Html\RichTextCheck;
use Preflow\Data\Schema\RecordTables;

/**
 * richtext:check [type] [--fix] — names every stored rich text value that Preflow\Data\Html\
 * RichTextTidy would change, one line each with why: "post p1: body [de] — leading empty line,
 * div paragraphs", "page home: sections › <uid>.body — trailing empty line". Since 0.102.2 every
 * save tidies rich text; this finds what was stored before. Reads every type of the registry and
 * every record table the packages register (publishing's published copies); with a type key,
 * that type's tables only.
 *
 * Without --fix it writes nothing and exits 0 with or without findings. With --fix it first
 * writes a backup of the rows it changes to storage/backups/richtext-check-<date>.json and prints
 * its path at once, then writes those values again through the data layer, which tidies them,
 * keeping each record's version, change date and publish state; cached pages that show them are
 * renewed. It exits 1 when a value is left (see RichTextCheck::fix()), when a write fails (it
 * stops there, names what was written, and points at the backup), or when nothing could be read.
 *
 * Also registered as richtext:blank-starts, its name in 0.102.1, which says so on stderr and goes
 * in 0.103.
 *
 * @since 0.102.2
 */
final class RichTextCheckCommand implements CommandInterface
{
    public const string NAME = 'richtext:check';

    /** The name in 0.102.1, kept for 0.102.x. */
    public const string OLD_NAME = 'richtext:blank-starts';

    /**
     * @param (\Closure(): Application)|null $appFactory returns a booted application (tests)
     * @param resource|null $stderr where a failure is written (default STDERR)
     * @param string $name self::NAME, or self::OLD_NAME for the old name
     */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
        private readonly mixed $stderr = null,
        private readonly string $name = self::NAME,
    ) {}

    public function getName(): string { return $this->name; }

    public function getDescription(): string
    {
        return $this->name === self::NAME
            ? 'List rich text an editor left untidy (empty first/last lines, <div> paragraphs) [type] [--fix: tidy them, after a backup]'
            : 'Old name of richtext:check (goes in 0.103)';
    }

    public function execute(array $args): int
    {
        $type = null;
        $fix = false;
        foreach ($args as $arg) {
            if ($arg === '--fix') {
                $fix = true;
            } elseif (!str_starts_with($arg, '--')) {
                $type ??= $arg;
            }
        }
        if ($this->name !== self::NAME) {
            $this->error(self::OLD_NAME . ' is now ' . self::NAME . ' (the old name goes in 0.103).');
        }
        try {
            $app = $this->app();
            $container = $app->container();
            if (!$container->bound(DataManager::class)) {
                throw new \RuntimeException('No data layer is set up (config/data.php).');
            }
            $dm = $container->get(DataManager::class);
            $check = new RichTextCheck($dm, static function () use ($container, $dm): array {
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
            });

            return $fix ? $this->fix($check, $app->basePath('storage/backups'), $type, $container->bound(ChangeLog::class) ? $container->get(ChangeLog::class) : null) : $this->report($check, $type);
        } catch (\Throwable $e) {
            $this->error(self::NAME . ' — ' . $e->getMessage());

            return 1;
        }
    }

    private function report(RichTextCheck $check, ?string $type): int
    {
        $lines = $check->lines($type);
        if ($lines === []) {
            echo self::NAME . " — all rich text is tidy.\n";

            return 0;
        }
        foreach ($lines as $line) {
            echo $line . "\n";
        }
        $count = count($lines);
        echo self::NAME . ' — ' . $count . ' rich text ' . ($count === 1 ? 'value' : 'values') . ' to tidy. Read only: nothing was changed.'
            . ' Run `php preflow ' . self::NAME . ($type !== null ? ' ' . $type : '') . " --fix` to tidy them (a backup is written first).\n";

        return 0;
    }

    private function fix(RichTextCheck $check, string $backups, ?string $type, ?ChangeLog $changes): int
    {
        $result = $check->fix($backups, $type, static function (string $path): void {
            // Said before anything is written: whatever happens next, the backup is known.
            echo 'Backup: ' . $path . "\n";
        });
        if ($result['backup'] === null) {
            echo self::NAME . " — all rich text is tidy; nothing was changed.\n";

            return 0;
        }
        // Cached pages that show the rewritten text are renewed now, not only when the process ends.
        $changes?->flush();
        foreach ($result['fixed'] as $hit) {
            echo 'tidied ' . $check->line($hit) . "\n";
        }
        foreach ($result['left'] as $hit) {
            echo 'left   ' . $check->line($hit) . "\n";
        }
        $fixed = count($result['fixed']);
        echo self::NAME . ' — tidied ' . $fixed . ' rich text ' . ($fixed === 1 ? 'value' : 'values') . '.';
        if ($result['error'] !== null) {
            echo "\n";
            $this->error(self::NAME . ' — stopped: ' . $result['error'] . '. The values above marked "tidied" were written; the rest were not. The backup holds every row as it was: ' . $result['backup']);

            return 1;
        }
        if ($result['left'] !== []) {
            echo ' ' . count($result['left']) . " left as they are: changed while this ran, or a field this cannot rewrite; open them in the editor and save.\n";

            return 1;
        }
        echo "\n";

        return 0;
    }

    private function error(string $message): void
    {
        fwrite($this->stderr ?? STDERR, $message . "\n");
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
