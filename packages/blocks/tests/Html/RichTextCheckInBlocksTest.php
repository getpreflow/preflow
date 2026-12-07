<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Html;

use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Blocks\Values\AreasFieldValue;
use Preflow\Blocks\Values\BlocksFieldValue;
use Preflow\Data\DataManager;
use Preflow\Data\Html\RichTextCheck;
use Preflow\Data\Values\ListsRichText;

/**
 * Blocks list the rich text they hold (Values\ListsRichText, 0.102.1), so `preflow
 * richtext:check` (Html\RichTextCheck) finds a rich text that starts with an empty paragraph
 * inside a block, a nested block, an area, and per locale, by its path in the field.
 */
final class RichTextCheckInBlocksTest extends BlocksAppTestCase
{
    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccc';
    private const string D = 'dddddddddddddddd';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Blocks\\BlocksServiceProvider::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Columns\\GridLayouts::class];\n");
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\RichText\\RichCard::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Columns\\Grid::class]];\n");
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['title' => ['type' => 'string'], 'sections' => ['type' => 'blocks'], 'columns' => ['type' => 'areas', 'layouts' => 'grid']],
        ]));
    }

    private function data(): DataManager
    {
        return $this->app()->container()->get(DataManager::class);
    }

    public function test_blocks_and_areas_list_their_rich_text(): void
    {
        $fields = $this->data()->getTypeRegistry()->get('page')->fields;
        $this->assertInstanceOf(ListsRichText::class, $this->data()->fieldKinds()->valueOf($fields['sections']));
        $this->assertInstanceOf(BlocksFieldValue::class, $this->data()->fieldKinds()->valueOf($fields['sections']));
        $this->assertInstanceOf(AreasFieldValue::class, $this->data()->fieldKinds()->valueOf($fields['columns']));
        $this->assertInstanceOf(ListsRichText::class, $this->data()->fieldKinds()->valueOf($fields['columns']));
    }

    public function test_a_leftover_inside_blocks_is_found_by_its_path_and_locale(): void
    {
        $driver = $this->data()->driver('json');
        $driver->save('page', 'p1', ['uuid' => 'p1', 'title' => 'Home',
            'sections' => [
                ['_uid' => self::A, '_block' => 'rich_card', 'body' => '<p>Fine</p>', 'lead' => ['en' => '<p>Fine</p>', 'de' => '<div><br>Kaputt<br><br></div>'],
                    'children' => [['_uid' => self::B, '_block' => 'rich_card', 'body' => '<p><br>Nested</p>']]],
                // A hidden block is still stored (and can be shown again): it counts.
                ['_uid' => self::C, '_block' => 'rich_card', '_hidden' => true, 'body' => '<p>&nbsp;</p><p>Hidden</p>'],
            ],
            'columns' => ['layout' => '1-1', 'areas' => ['c1' => [['_uid' => self::D, '_block' => 'rich_card', 'body' => '<div><br>Column</div>']]]],
        ]);
        // As JSON text, as a SQL driver returns it.
        $driver->save('page', 'p2', ['uuid' => 'p2', 'sections' => (string) json_encode([['_uid' => self::A, '_block' => 'rich_card', 'body' => '<p><br>Text</p>']])]);
        $driver->save('page', 'p3', ['uuid' => 'p3', 'sections' => [['_uid' => self::A, '_block' => 'rich_card', 'body' => '<p>Fine</p>', 'title' => '<p><br>a string is no rich text</p>']]]);

        $report = new RichTextCheck($this->data(), fn (): array => [$this->data()->getTypeRegistry()->get('page')]);

        $this->assertSame([
            'page p1: sections › ' . self::A . '.lead [de] — leading empty line, div paragraphs',
            'page p1: sections › ' . self::A . '.children.' . self::B . '.body — leading empty line',
            'page p1: sections › ' . self::C . '.body — leading empty line',
            'page p1: columns › areas.c1.' . self::D . '.body — leading empty line, div paragraphs',
            'page p2: sections › ' . self::A . '.body — leading empty line',
        ], $report->lines());
    }
}
