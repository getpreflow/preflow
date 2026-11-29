<?php

declare(strict_types=1);

namespace Preflow\DevTools\Tests\Command;

use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\HoldsSearchText;
use Preflow\DevTools\Command\DbCommand;
use Preflow\DevTools\Command\SearchRebuildCommand;
use Preflow\DevTools\Console;

/**
 * search:rebuild writes the search text of records written before their type kept one (0.95), and
 * db:check names the types whose records have none yet (the warning "data.search").
 */
final class SearchRebuildCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/search_rebuild_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config/models', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name' => 't', 'debug' => 0, 'key' => 'a-real-secret-key'];\n");
        file_put_contents($this->dir . '/config/data.php', '<?php return ["default" => "sqlite", "drivers" => ["sqlite" => ["path" => ' . var_export($this->dir . '/app.sqlite', true) . ']]];');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    private function model(bool $searchValues): void
    {
        file_put_contents($this->dir . '/config/models/item.json', json_encode([
            'key' => 'item', 'table' => 'items', 'searchValues' => $searchValues,
            'fields' => ['title' => ['type' => 'string'], 'link' => ['type' => 'label']],
        ]));
    }

    /** A booted app whose "label" fields give their label as words (as a link does). */
    private function app(): Application
    {
        $app = Application::create($this->dir);
        $app->registerProvider(new class extends ServiceProvider {
            public function register(Container $container): void {}

            public function boot(Container $container): void
            {
                $container->get(DataManager::class)->fieldKinds()->value('label', new class implements FieldValue, HoldsSearchText {
                    public function toStored(mixed $input, TypeFieldDefinition $field): mixed { return $input; }
                    public function toOutput(mixed $stored, TypeFieldDefinition $field): mixed { return $stored; }
                    public function shape(TypeFieldDefinition $field): string { return 'label'; }
                    public function searchText(mixed $stored, TypeFieldDefinition $field): array
                    {
                        $value = is_string($stored) ? json_decode($stored, true) : $stored;

                        return is_array($value) && is_string($value['label'] ?? null) ? [$value['label']] : [];
                    }
                });
            }
        });
        $app->boot();

        return $app;
    }

    private function dbCheck(): string
    {
        $err = fopen('php://memory', 'w+');
        $code = (new DbCommand('db:check', fn (): Application => $this->app(), null, null, $err))->execute([]);
        rewind($err);
        $out = (string) stream_get_contents($err);
        $this->assertSame(0, $code, $out);

        return $out;
    }

    public function test_rebuild_after_switching_on_and_db_check_names_what_is_left(): void
    {
        $this->model(false);
        $dm = $this->app()->container()->get(DataManager::class);
        $def = $dm->getTypeRegistry()->get('item');
        (new RecordTableSync($dm))->sync($def);
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'A', 'link' => ['href' => '/a', 'label' => 'Opening hours']]), false);
        $this->assertStringNotContainsString('[data.search]', $this->dbCheck(), 'nothing switched on: nothing to say');

        $this->model(true);
        $dm = $this->app()->container()->get(DataManager::class);
        $this->assertContains('added column items._search', (new RecordTableSync($dm))->sync($dm->getTypeRegistry()->get('item')), 'as migrate does');
        $this->assertStringContainsString("warning: [data.search] item: 1 record has no search text yet; run `preflow search:rebuild item`\n", $this->dbCheck());

        ob_start();
        $code = (new SearchRebuildCommand(fn (): Application => $this->app()))->execute(['item']);
        $out = (string) ob_get_clean();
        $this->assertSame(0, $code, $out);
        $this->assertSame("item: 1 record\n", $out);

        $dm = $this->app()->container()->get(DataManager::class);
        $this->assertSame(['a'], $dm->queryType('item')->searchLoose('opening')->pluck('uuid'));
        $this->assertStringNotContainsString('[data.search]', $this->dbCheck(), 'nothing left');
    }

    public function test_is_a_built_in_command(): void
    {
        ob_start();
        (new Console($this->dir))->run(['preflow', 'help']);
        $this->assertStringContainsString('search:rebuild', (string) ob_get_clean());
    }
}
