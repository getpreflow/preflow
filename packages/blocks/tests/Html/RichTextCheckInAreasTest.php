<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Html\RichTextCheck;
use Preflow\Data\TypeDefinition;

/**
 * A page's areas ("_areas", a system key beside the fields) hold blocks with rich text. preflow/blocks
 * registers that rich text with the core (StoredCleaning::systemKeyRichText(), 0.102.2), so
 * `preflow richtext:check` lists it, per area, block, field and locale, in the working and the
 * published table, and --fix tidies it; on JSON and SQLite (where the areas are JSON text).
 */
final class RichTextCheckInAreasTest extends BlocksAppTestCase
{
    private const string A = 'aaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $sqlite = $this->dir . '/storage/pages.sqlite';
        @mkdir(dirname($sqlite), 0777, true);
        $pdo = new \PDO('sqlite:' . $sqlite);
        foreach (['spage', 'spage__published'] as $table) {
            $pdo->exec("CREATE TABLE {$table} (uuid TEXT PRIMARY KEY, title TEXT, sections TEXT, _layout TEXT, _areas TEXT, _updated_at TEXT)");
        }
        $pdo = null;
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Blocks\\BlocksServiceProvider::class];\n");
        $this->write('config/data.php', "<?php\nreturn ['drivers' => [\n"
            . "    'json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data'],\n"
            . "    'sqlite' => ['driver' => 'sqlite', 'path' => " . var_export($sqlite, true) . "],\n"
            . "], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Values\\Card::class], 'layouts' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Standard::class]];\n");
        foreach (['page' => 'json', 'spage' => 'sqlite', 'plain' => 'json'] as $key => $storage) {
            $this->write('config/models/' . $key . '.json', (string) json_encode([
                'key' => $key, 'table' => $key, 'storage' => $storage, 'id_field' => 'uuid',
                'fields' => ['title' => ['type' => 'string'], 'sections' => ['type' => 'blocks']],
            ] + ($key === 'plain' ? [] : ['layouts' => ['allowed' => ['standard'], 'default' => 'standard']])));
        }
    }

    /** @return array<string, array{string}> */
    public static function storages(): array
    {
        return ['JSON' => ['page'], 'SQLite' => ['spage']];
    }

    private function data(): DataManager
    {
        return $this->app()->container()->get(DataManager::class);
    }

    /** The type's table and a published copy of it (same key, its own table), as publishing adds. */
    private function check(string $type): RichTextCheck
    {
        $dm = $this->data();
        $def = $dm->getTypeRegistry()->get($type);
        $copy = new TypeDefinition($def->key, $def->table . '__published', $def->storage, $def->fields, idField: $def->idField);

        return new RichTextCheck($dm, static fn (): array => [$def, $copy, $dm->getTypeRegistry()->get('plain')]);
    }

    #[DataProvider('storages')]
    public function test_rich_text_in_page_areas_is_checked_and_fixed_in_both_copies(string $type): void
    {
        $dm = $this->data();
        $storage = $dm->getTypeRegistry()->get($type)->storage;
        $areas = ['main' => [['_uid' => self::A, '_block' => 'value_card', 'note' => '<div><br>Notiz<br><br></div>', 'body' => ['en' => '<p>ok</p>', 'de' => '<p>Text</p><p><br></p>']]]];
        foreach ([$type, $type . '__published'] as $table) {
            $dm->driver($storage)->save($table, 'p1', ['uuid' => 'p1', 'title' => 'T', '_layout' => 'standard', '_areas' => $storage === 'sqlite' ? json_encode($areas) : $areas]);
        }
        // A type without page layouts: its "_areas" (none should be there) are not read.
        $dm->driver('json')->save('plain', 'x', ['uuid' => 'x', '_areas' => $areas]);

        $this->assertSame([
            "{$type} p1: _areas › main." . self::A . '.body [de] — trailing empty line',
            "{$type} p1: _areas › main." . self::A . '.note — leading empty line, div paragraphs',
            "{$type} ({$type}__published) p1: _areas › main." . self::A . '.body [de] — trailing empty line',
            "{$type} ({$type}__published) p1: _areas › main." . self::A . '.note — leading empty line, div paragraphs',
        ], $this->check($type)->lines());

        $result = $this->check($type)->fix($this->dir . '/backups');

        $this->assertCount(4, $result['fixed']);
        $this->assertSame([], $result['left']);
        foreach ([$type, $type . '__published'] as $table) {
            $stored = $dm->driver($storage)->findOne($table, 'p1')['_areas'] ?? null;
            $block = (is_string($stored) ? json_decode($stored, true) : $stored)['main'][0];
            $this->assertSame('<p>Notiz</p>', $block['note'], $table);
            $this->assertSame(['en' => '<p>ok</p>', 'de' => '<p>Text</p>'], $block['body'], $table);
        }
        $this->assertSame([], $this->check($type)->find());
    }
}
