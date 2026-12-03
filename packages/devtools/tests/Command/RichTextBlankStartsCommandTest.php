<?php

declare(strict_types=1);

namespace Preflow\DevTools\Tests\Command;

use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Data\DataManager;
use Preflow\DevTools\Command\RichTextBlankStartsCommand;
use Preflow\DevTools\Console;

/**
 * richtext:blank-starts [type] (0.102.1, report only): names every rich text value that starts
 * with an empty paragraph (Preflow\Data\Html\BlankStarts), one line each, writes nothing and
 * exits 0, with or without findings.
 */
final class RichTextBlankStartsCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/blank_starts_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config/models', 0777, true);
        mkdir($this->dir . '/storage/data', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name' => 't', 'debug' => 0, 'key' => 'a-real-secret-key'];\n");
        file_put_contents($this->dir . '/config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => " . var_export($this->dir . '/storage/data', true) . "]], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        file_put_contents($this->dir . '/config/models/post.json', (string) json_encode([
            'key' => 'post', 'table' => 'posts', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['title' => ['type' => 'string'], 'body' => ['type' => 'richtext', 'translatable' => true]],
        ]));
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    private function app(): Application
    {
        $app = Application::create($this->dir);
        $app->boot();

        return $app;
    }

    /** @return array{int, string} */
    private function command(array $args): array
    {
        ob_start();
        $code = (new RichTextBlankStartsCommand(fn (): Application => $this->app()))->execute($args);

        return [$code, (string) ob_get_clean()];
    }

    public function test_it_names_each_blank_start_and_exits_0(): void
    {
        $driver = $this->app()->container()->get(DataManager::class)->driver('json');
        $driver->save('posts', 'p1', ['uuid' => 'p1', 'title' => 'One', 'body' => ['en' => '<p>Fine</p>', 'de' => '<div><br>Kaputt<br><br></div>']]);
        $driver->save('posts', 'p2', ['uuid' => 'p2', 'title' => 'Two', 'body' => ['en' => '<p>Fine</p>']]);
        $before = (string) file_get_contents($this->dir . '/storage/data/posts/p1.json');

        [$code, $out] = $this->command([]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(
            "post p1: body [de]\n"
            . "richtext:blank-starts — 1 rich text value starts with an empty paragraph. Read only: nothing was changed. Open each in Folio and delete the empty first line.\n",
            $out,
        );
        $this->assertSame($before, (string) file_get_contents($this->dir . '/storage/data/posts/p1.json'), 'read only');
    }

    public function test_none_found_says_so_and_exits_0(): void
    {
        [$code, $out] = $this->command(['post']);

        $this->assertSame(0, $code);
        $this->assertSame("richtext:blank-starts — no rich text value starts with an empty paragraph.\n", $out);
    }

    public function test_an_unknown_type_fails(): void
    {
        $err = fopen('php://memory', 'w+');
        $code = (new RichTextBlankStartsCommand(fn (): Application => $this->app(), $err))->execute(['nope']);
        rewind($err);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No type "nope"', (string) stream_get_contents($err));
    }

    public function test_is_a_built_in_command(): void
    {
        ob_start();
        (new Console($this->dir))->run(['preflow', 'help']);
        $this->assertStringContainsString('richtext:blank-starts', (string) ob_get_clean());
    }
}
