<?php

declare(strict_types=1);

namespace Preflow\DevTools\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Data\DataManager;
use Preflow\DevTools\Command\RichTextBlankStartsCommand;
use Preflow\DevTools\Command\RichTextCheckCommand;
use Preflow\DevTools\Console;

/**
 * richtext:check [type] [--fix] (0.102.2; richtext:blank-starts in 0.102.1, kept as the old name):
 * names every stored rich text value an editor left untidy (Preflow\Data\Html\RichTextCheck), one
 * line each with why. Read only without --fix; with --fix it writes a backup, then tidies them.
 */
final class RichTextCheckCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/richtext_check_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config/models', 0777, true);
        mkdir($this->dir . '/storage/data', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name' => 't', 'debug' => 0, 'key' => 'a-real-secret-key'];\n");
        file_put_contents($this->dir . '/config/data.php', "<?php\nreturn ['drivers' => [\n"
            . "    'json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => " . var_export($this->dir . '/storage/data', true) . "],\n"
            . "    'sqlite' => ['driver' => 'sqlite', 'path' => " . var_export($this->dir . '/storage/db.sqlite', true) . "],\n"
            . "], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        foreach (['post' => 'json', 'spost' => 'sqlite'] as $key => $storage) {
            file_put_contents($this->dir . '/config/models/' . $key . '.json', (string) json_encode([
                'key' => $key, 'table' => $key . 's', 'storage' => $storage, 'id_field' => 'uuid',
                'fields' => ['title' => ['type' => 'string'], 'body' => ['type' => 'richtext', 'translatable' => true]],
            ]));
        }
        $pdo = new \PDO('sqlite:' . $this->dir . '/storage/db.sqlite');
        $pdo->exec('CREATE TABLE sposts (uuid TEXT PRIMARY KEY, title TEXT, body TEXT, _updated_at TEXT)');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    /** @return array<string, array{string}> */
    public static function types(): array
    {
        return ['JSON' => ['post'], 'SQLite' => ['spost']];
    }

    private function app(): Application
    {
        $app = Application::create($this->dir);
        $app->boot();

        return $app;
    }

    private function dm(): DataManager
    {
        return $this->app()->container()->get(DataManager::class);
    }

    private function seed(string $type): void
    {
        $def = $this->dm()->getTypeRegistry()->get($type);
        $body = ['en' => '<p>Fine</p>', 'de' => '<div><br>Kaputt<br><br></div>'];
        $driver = $this->dm()->driver($def->storage);
        $driver->save($def->table, 'p1', ['uuid' => 'p1', 'title' => 'One', 'body' => $def->storage === 'sqlite' ? json_encode($body) : $body]);
        $driver->save($def->table, 'p2', ['uuid' => 'p2', 'title' => 'Two', 'body' => $def->storage === 'sqlite' ? json_encode(['en' => '<p>Fine</p>']) : ['en' => '<p>Fine</p>']]);
    }

    /** @return array<string, mixed> */
    private function row(string $type, string $id): array
    {
        $def = $this->dm()->getTypeRegistry()->get($type);

        return $this->dm()->driver($def->storage)->findOne($def->table, $id) ?? [];
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function command(array $args, string $name = RichTextCheckCommand::NAME): array
    {
        $err = fopen('php://memory', 'w+');
        ob_start();
        $code = $name === RichTextCheckCommand::NAME
            ? (new RichTextCheckCommand(fn (): Application => $this->app(), $err))->execute($args)
            : (new RichTextBlankStartsCommand(fn (): Application => $this->app(), $err))->execute($args);
        $out = (string) ob_get_clean();
        rewind($err);

        return [$code, $out, (string) stream_get_contents($err)];
    }

    #[DataProvider('types')]
    public function test_it_names_each_value_with_why_and_writes_nothing(string $type): void
    {
        $this->seed($type);
        $before = $this->row($type, 'p1');

        [$code, $out] = $this->command([$type]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(
            "{$type} p1: body [de] — leading empty line, div paragraphs\n"
            . "richtext:check — 1 rich text value to tidy. Read only: nothing was changed. Run `php preflow richtext:check {$type} --fix` to tidy them (a backup is written first).\n",
            $out,
        );
        $this->assertSame($before, $this->row($type, 'p1'), 'read only');
        $this->assertDirectoryDoesNotExist($this->dir . '/storage/backups');
    }

    #[DataProvider('types')]
    public function test_fix_writes_a_backup_then_tidies(string $type): void
    {
        $this->seed($type);
        $before = $this->row($type, 'p1');

        [$code, $out] = $this->command([$type, '--fix']);

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('~^Backup: ' . preg_quote($this->dir, '~') . '/storage/backups/richtext-check-\d{8}-\d{6}\.json\n~', $out);
        $this->assertStringContainsString("tidied {$type} p1: body [de] — leading empty line, div paragraphs\nrichtext:check — tidied 1 rich text value.\n", $out);
        $backup = glob($this->dir . '/storage/backups/richtext-check-*.json') ?: [];
        $this->assertCount(1, $backup);
        $this->assertSame($before, json_decode((string) file_get_contents($backup[0]), true)['rows'][0]['row']);

        $body = $this->row($type, 'p1')['body'];
        $this->assertSame(['en' => '<p>Fine</p>', 'de' => '<p>Kaputt</p>'], is_string($body) ? json_decode($body, true) : $body);
        [$code, $out] = $this->command([$type]);
        $this->assertSame([0, "richtext:check — all rich text is tidy.\n"], [$code, $out]);
    }

    /** A write that fails stops the fix: what was written is named, the backup path was printed first, exit 1. */
    public function test_a_failing_write_stops_the_fix_and_says_what_was_done(): void
    {
        $this->seed('post');
        $this->seed('spost');
        chmod($this->dir . '/storage/db.sqlite', 0444);

        try {
            [$code, $out, $err] = $this->command(['--fix']);
        } finally {
            chmod($this->dir . '/storage/db.sqlite', 0644);
        }

        $this->assertSame(1, $code, $out);
        $this->assertMatchesRegularExpression('~^Backup: \\S+/storage/backups/richtext-check-[\\d-]+\\.json\\n'
            . 'tidied post p1: body \\[de\\] — leading empty line, div paragraphs\\n'
            . 'left   spost p1: body \\[de\\] — leading empty line, div paragraphs\\n~u', $out);
        $this->assertStringContainsString('richtext:check — stopped:', $err);
        $this->assertStringContainsString('The backup holds every row as it was', $err);
        $body = $this->row('post', 'p1')['body'];
        $this->assertSame('<p>Kaputt</p>', $body['de'], 'the first record was written');
    }

    public function test_fix_with_nothing_to_tidy_changes_nothing(): void
    {
        [$code, $out] = $this->command(['--fix']);

        $this->assertSame([0, "richtext:check — all rich text is tidy; nothing was changed.\n"], [$code, $out]);
        $this->assertDirectoryDoesNotExist($this->dir . '/storage/backups');
    }

    public function test_an_unknown_type_fails(): void
    {
        [$code, , $err] = $this->command(['nope']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No type "nope"', $err);
    }

    public function test_the_old_name_runs_the_check_and_says_it_changed(): void
    {
        $this->seed('post');

        [$code, $out, $err] = $this->command(['post'], RichTextCheckCommand::OLD_NAME);

        $this->assertSame(0, $code);
        $this->assertStringStartsWith("post p1: body [de] — leading empty line, div paragraphs\n", $out);
        $this->assertSame("richtext:blank-starts is now richtext:check (the old name goes in 0.103).\n", $err);
    }

    public function test_both_names_are_built_in_commands(): void
    {
        ob_start();
        (new Console($this->dir))->run(['preflow', 'help']);
        $help = (string) ob_get_clean();
        $this->assertStringContainsString('richtext:check', $help);
        $this->assertStringContainsString('richtext:blank-starts', $help);
    }
}
