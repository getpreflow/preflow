<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Preflow\Blocks\BlockLists;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\DefaultBlockLocale;
use Preflow\Blocks\Describe\ContentDescription;
use Preflow\Blocks\Menu\BlockMenu;
use Preflow\Blocks\Menu\MenuEntry;
use Preflow\Blocks\Rules\UniqueAnchors;
use Preflow\Blocks\Tests\Fixtures\Menu\MenuPart;
use Preflow\Blocks\Values\BlocksFieldValue;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\Records\RecordInput;
use Preflow\Data\Records\RecordOutput;
use Preflow\Data\TypeRegistry;

/**
 * @since 0.101.0 a block hidden by its editor ("_hidden": true, a reserved key beside "_uid" and
 * "_block") stays in the stored list but is off the page: not rendered (nor the blocks nested in
 * it), no menu entry, left out of the values templates read; its anchor stays taken, so showing it
 * again never breaks a save. The flag is stored, read and written by the API like any block value.
 */
final class HiddenBlocksTest extends BlocksAppTestCase
{
    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccc';
    private const string D = 'dddddddddddddddd';

    protected function setUp(): void
    {
        parent::setUp();
        $sqlite = $this->dir . '/storage/pages.sqlite';
        @mkdir(dirname($sqlite), 0777, true);
        $pdo = new \PDO('sqlite:' . $sqlite);
        $pdo->exec('CREATE TABLE spage (uuid TEXT PRIMARY KEY, title TEXT, sections TEXT, _updated_at TEXT)');
        $pdo = null;
        $this->write('config/data.php', "<?php\nreturn ['drivers' => [\n"
            . "    'json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data'],\n"
            . "    'sqlite' => ['driver' => 'sqlite', 'path' => " . var_export($sqlite, true) . "],\n"
            . "], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Values\\Card::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Values\\RichPanel::class, \\" . MenuPart::class . "::class]];\n");
        foreach (['page' => 'json', 'spage' => 'sqlite'] as $key => $storage) {
            $this->write('config/models/' . $key . '.json', (string) json_encode([
                'key' => $key, 'table' => $key, 'storage' => $storage, 'id_field' => 'uuid', 'titleField' => 'title',
                'fields' => ['title' => ['type' => 'string'], 'sections' => ['type' => 'blocks']],
            ]));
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

    private function types(): TypeRegistry
    {
        return $this->app()->container()->get(TypeRegistry::class);
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function card(string $uid, array $values = []): array
    {
        return ['_uid' => $uid, '_block' => 'value_card', ...$values];
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function panel(string $uid, string $body, array $values = []): array
    {
        return ['_uid' => $uid, '_block' => 'rich_panel', 'body' => $body, ...$values];
    }

    /** @return array<string, mixed> */
    private static function part(string $uid, string $heading, bool $hidden = false): array
    {
        return ['_uid' => $uid, '_block' => 'menu_part', 'heading' => $heading, 'nav' => $heading] + ($hidden ? ['_hidden' => true] : []);
    }

    public function test_the_reserved_key(): void
    {
        $this->assertSame('_hidden', BlockLists::HIDDEN);
        $this->assertTrue(BlockLists::isHidden(['_block' => 'x', '_hidden' => true]));
        $this->assertFalse(BlockLists::isHidden(['_block' => 'x']));
        $this->assertFalse(BlockLists::isHidden(['_block' => 'x', '_hidden' => false]));
        $this->assertFalse(BlockLists::isHidden(['_block' => 'x', '_hidden' => 'yes']), 'only true hides');
    }

    public function test_a_hidden_block_is_not_rendered_nor_the_blocks_in_it(): void
    {
        $page = [
            self::panel(self::A, '<p>Shown</p>', ['cards' => [self::card(self::C, ['note' => '<b>card shown</b>']), self::card(self::D, ['note' => '<b>card hidden</b>', '_hidden' => true])]]),
            self::panel(self::B, '<p>Hidden</p>', ['_hidden' => true, 'cards' => [self::card('eeeeeeeeeeeeeeee', ['note' => '<b>inside hidden</b>'])]]),
        ];

        $html = $this->render('{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('<div class="panel"><p>Shown</p><aside><b>card shown</b></aside></div>', $html, 'a hidden data-only child is left out of its parent\'s values');
        $this->assertStringNotContainsString('Hidden', $html);
        $this->assertStringNotContainsString('hidden', $html);
        $this->assertSame('', $this->render('{{ blocks(page) }}', ['page' => [self::panel(self::A, '<p>x</p>', ['_hidden' => true])]]));
    }

    public function test_a_hidden_section_has_no_menu_entry(): void
    {
        $menu = new BlockMenu(new BlockRegistry([MenuPart::class]), new DefaultBlockLocale(new Locales(['de'], 'de')));

        $this->assertEquals(
            [new MenuEntry('kontakt', 'Kontakt', self::B)],
            $menu->entries([self::part(self::A, 'Über mich', hidden: true), self::part(self::B, 'Kontakt')], 'de'),
        );
    }

    public function test_a_hidden_sections_anchor_stays_taken(): void
    {
        $rule = new UniqueAnchors(new BlockRegistry([MenuPart::class]));

        $problems = $rule->inList([self::part(self::A, 'Kontakt', hidden: true), self::part(self::B, 'Kontakt')], new Locales(['de'], 'de'), 'sections.');

        $this->assertSame(['sections.' . self::B . '.hash'], array_keys($problems), 'showing the hidden one again could not break the page');
    }

    #[DataProvider('storages')]
    public function test_the_flag_is_kept_on_save_and_false_is_dropped(string $type): void
    {
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get($type), ['uuid' => 'p1', 'title' => 'T', 'sections' => [
            self::panel(self::A, '<p>a</p>', ['_hidden' => true, 'cards' => [self::card(self::C, ['_hidden' => true]), self::card(self::D, ['_hidden' => false])]]),
            self::panel(self::B, '<p>b</p>', ['_hidden' => false]),
        ]]));

        $sections = $this->data()->findType($type, 'p1')?->get('sections');
        $sections = is_string($sections) ? json_decode($sections, true) : $sections;
        $this->assertTrue($sections[0]['_hidden'] ?? null);
        $this->assertTrue($sections[0]['cards'][0]['_hidden'] ?? null, 'nested too');
        $this->assertArrayNotHasKey('_hidden', $sections[0]['cards'][1], 'false: shown, nothing stored');
        $this->assertArrayNotHasKey('_hidden', $sections[1]);
    }

    public function test_the_api_writes_and_reads_the_flag(): void
    {
        $def = $this->types()->get('spage');
        $input = $this->app()->container()->get(RecordInput::class);
        $this->data()->saveType($input->create($def, ['uuid' => 'p1', 'title' => 'T', 'sections' => [self::panel(self::A, '<p>a</p>', ['_hidden' => true]), self::panel(self::B, '<p>b</p>')]]));

        $read = $this->app()->container()->get(RecordOutput::class)->toArray($this->data()->findIn($def, 'p1'));
        $this->assertTrue($read['sections'][0]['_hidden'] ?? null);
        $this->assertArrayNotHasKey('_hidden', $read['sections'][1]);

        // Shown again by the API: "_hidden": false.
        $record = $this->data()->findIn($def, 'p1');
        $this->data()->saveType($input->update($record, ['sections' => [self::panel(self::A, '<p>a</p>', ['_hidden' => false])]]));
        $read = $this->app()->container()->get(RecordOutput::class)->toArray($this->data()->findIn($def, 'p1'));
        $this->assertArrayNotHasKey('_hidden', $read['sections'][0]);
    }

    public function test_templates_reading_record_values_do_not_see_hidden_blocks(): void
    {
        $registry = $this->app()->container()->get(BlockRegistry::class);
        $fields = $this->types()->get('page')->fields;

        $values = $registry->visibleBlocksIn(['sections' => [self::panel(self::A, 'a', ['cards' => [self::card(self::C, ['_hidden' => true])]]), self::panel(self::B, 'b', ['_hidden' => true])]], $fields);

        $this->assertSame([self::A], array_column($values['sections'], '_uid'));
        $this->assertSame([], $values['sections'][0]['cards']);
    }

    public function test_a_hidden_block_gives_no_search_words_nor_visible_references(): void
    {
        $field = $this->types()->get('page')->fields['sections'];
        $value = $this->data()->fieldKinds()->valueOf($field);
        $this->assertInstanceOf(BlocksFieldValue::class, $value);
        $list = [
            self::panel(self::A, '<p>shownword</p>', ['cards' => [self::card(self::C, ['note' => '<p>nestedhidden</p>', 'author' => 'x2', '_hidden' => true])]]),
            self::panel(self::B, '<p>hiddenword</p>', ['_hidden' => true, 'cards' => [self::card(self::D, ['note' => '<p>insidehidden</p>', 'author' => 'x1'])]]),
        ];

        $words = implode(' ', $value->searchText($list, $field));
        $this->assertStringContainsString('shownword', $words);
        $this->assertStringNotContainsString('hiddenword', $words);
        $this->assertStringNotContainsString('insidehidden', $words, 'nor the blocks in a hidden one');
        $this->assertStringNotContainsString('nestedhidden', $words, 'a hidden nested block');

        $this->assertSame([], $value->visibleReferences($list, $field), 'what the page shows references nothing');
        $this->assertSame(['person' => ['x2', 'x1']], $value->references($list, $field), 'references() keeps them: media\'s usage check counts them');
    }

    public function test_described(): void
    {
        $this->assertStringContainsString('"_hidden": true', BlocksFieldValue::SHAPES['blocks']);
        $this->assertStringContainsString('"_hidden": true', ContentDescription::SHAPES['area_map']);
    }
}
