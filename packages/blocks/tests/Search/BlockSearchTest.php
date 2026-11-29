<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Search;

use Preflow\Blocks\BlockConfigException;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Layouts\PageLayouts;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Blocks\Tests\Fixtures\Search\LabelValue;
use Preflow\Blocks\Values\AreasFieldValue;
use Preflow\Blocks\Values\BlocksFieldValue;
use Preflow\Blocks\Tests\Fixtures\Search\TextSearchable;
use Preflow\Data\Condition;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Records\RecordInput;
use Preflow\Data\Search\RecordSearch;
use Preflow\Data\Search\SearchTexts;
use Preflow\Data\Values\HoldsSearchText;

/**
 * What blocks give to the search text of a type that searches its values (0.95, "searchValues":
 * true): the text kinds inside blocks (rich text without tags), the words of a block field whose
 * value gives words (a link's label), nested blocks and areas at any depth, and a page's "_areas";
 * never code, a field that says "searchable": false, one declared hidden, or one its show_when hides.
 */
final class BlockSearchTest extends BlocksAppTestCase
{
    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Blocks\\BlocksServiceProvider::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Columns\\GridLayouts::class];\n");
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Search\\SearchCard::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Columns\\Grid::class], 'layouts' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Standard::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Promo::class]];\n");
        $fields = ['title' => ['type' => 'string'], 'sections' => ['type' => 'blocks'], 'columns' => ['type' => 'areas', 'layouts' => 'grid']];
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid', 'searchValues' => true, 'fields' => $fields,
        ]));
        $this->write('config/models/note.json', (string) json_encode([
            'key' => 'note', 'table' => 'note', 'storage' => 'json', 'id_field' => 'uuid', 'fields' => $fields,
        ]));
        $this->write('config/models/landing.json', (string) json_encode([
            'key' => 'landing', 'table' => 'landing', 'storage' => 'json', 'id_field' => 'uuid', 'searchValues' => true,
            'fields' => ['title' => ['type' => 'string'], 'slug' => ['type' => 'string']],
            'layouts' => ['allowed' => ['standard', 'promo'], 'default' => 'standard', 'pinned' => ['home' => 'promo']],
        ]));
    }

    private function data(): DataManager
    {
        $data = $this->app()->container()->get(DataManager::class);
        $data->fieldKinds()->value('label', new LabelValue());

        return $data;
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function card(string $uid, array $values = []): array
    {
        return ['_uid' => $uid, '_block' => 'search_card', ...$values];
    }

    /** @param array<string, mixed> $values */
    private function seed(string $type, string $id, array $values): void
    {
        $data = $this->data();
        $data->saveType(DynamicRecord::fromArray($data->getTypeRegistry()->get($type), ['uuid' => $id, ...$values]), validate: false);
    }

    private function searchText(string $type, string $id): ?string
    {
        $def = $this->data()->getTypeRegistry()->get($type);
        $stored = $this->data()->driver($def->storage)->findOne($def->table, $id, $def->idField) ?? [];

        return $stored[SearchTexts::FIELD] ?? null;
    }

    /** @return list<string> the ids loose search finds */
    private function found(string $type, string $term): array
    {
        return array_map(static fn (DynamicRecord $r): string => (string) $r->getId(), $this->data()->queryType($type)->searchLoose($term)->get()->items());
    }

    public function test_block_text_and_nested_values_are_indexed(): void
    {
        $this->assertInstanceOf(HoldsSearchText::class, $this->data()->fieldKinds()->valueOf($this->data()->getTypeRegistry()->get('page')->fields['sections']));
        $this->assertInstanceOf(BlocksFieldValue::class, $this->data()->fieldKinds()->valueOf($this->data()->getTypeRegistry()->get('page')->fields['sections']));
        $this->assertInstanceOf(AreasFieldValue::class, $this->data()->fieldKinds()->valueOf($this->data()->getTypeRegistry()->get('page')->fields['columns']));
        $this->assertInstanceOf(HoldsSearchText::class, $this->data()->fieldKinds()->valueOf($this->data()->getTypeRegistry()->get('page')->fields['columns']));

        $this->seed('page', 'p1', [
            'title' => 'About',
            'sections' => [self::card(self::A, [
                'heading' => ['en' => 'Harbour tours', 'de' => 'Hafenrundfahrten'],
                'intro' => "Boats\n   leave hourly",
                'body' => '<p>Fish &amp; <strong>chips</strong></p><p>on&nbsp;deck</p>',
                'snippet' => 'console.log("quokkacode")',
                'more' => ['href' => '/tickets', 'label' => 'Buy lighthouse tickets'],
                'children' => [self::card(self::B, ['heading' => ['en' => 'Nested pelican']])],
            ])],
            'columns' => ['layout' => '1-1', 'areas' => ['c1' => [self::card(self::C, ['intro' => 'Column walrus'])]]],
        ]);

        $text = (string) $this->searchText('page', 'p1');
        $lines = explode("\n", $text);
        foreach (['Harbour tours', 'Hafenrundfahrten', 'Boats leave hourly', 'Buy lighthouse tickets', 'Nested pelican', 'Column walrus'] as $piece) {
            $this->assertContains($piece, $lines, "the search text holds \"{$piece}\"");
        }
        $this->assertStringContainsString('Fish & chips', $text, 'rich text without tags, entities decoded');
        $this->assertStringContainsString('on deck', $text);
        $this->assertStringNotContainsString('<', $text, 'no markup');
        $this->assertStringNotContainsString('quokkacode', $text, 'code is no words');
        $this->assertStringNotContainsString('About', $text, 'text fields are searched in their own columns');

        foreach (['lighthouse', 'pelican', 'walrus', 'Hafenrundfahrten', 'chips'] as $word) {
            $this->assertSame(['p1'], $this->found('page', $word), "loose search finds the page by \"{$word}\"");
        }
        $this->assertSame([], $this->found('page', 'quokkacode'));

        // A type that does not ask keeps no search text: as before 0.95.
        $this->seed('note', 'n1', ['title' => 'Note', 'sections' => [self::card(self::A, ['intro' => 'Lonely walrus'])]]);
        $this->assertNull($this->searchText('note', 'n1'));
        $this->assertSame([], $this->found('note', 'walrus'));
    }

    public function test_block_field_with_searchable_false_config_left_out(): void
    {
        $this->seed('page', 'p1', ['title' => 'About', 'sections' => [self::card(self::A, [
            'heading' => ['en' => 'Shown heading'],
            'aside' => 'internal marmot',
            'secret' => 'hidden badger',
        ])]]);

        $text = (string) $this->searchText('page', 'p1');
        $this->assertStringContainsString('Shown heading', $text);
        $this->assertStringNotContainsString('marmot', $text, 'config searchable false leaves the field out');
        $this->assertStringNotContainsString('badger', $text, 'a field declared hidden gives no words');
        $this->assertSame([], $this->found('page', 'marmot'));
        $this->assertSame([], $this->found('page', 'badger'));
    }

    public function test_hidden_block_field_words_are_not_indexed_until_shown(): void
    {
        $this->seed('page', 'p1', ['title' => 'About', 'sections' => [self::card(self::A, [
            'has_extra' => false,
            'extra' => 'zebrapath',
            'children' => [self::card(self::B, ['has_extra' => false, 'extra' => 'nestedyak'])],
        ])]]);
        $this->assertStringNotContainsString('zebrapath', (string) $this->searchText('page', 'p1'));
        $this->assertSame([], $this->found('page', 'zebrapath'), 'hidden by show_when: no hit');
        $this->assertSame([], $this->found('page', 'nestedyak'), 'in a nested block too');

        // A write while it stays hidden keeps the stored value and still gives no words.
        $data = $this->data();
        $input = $this->app()->container()->get(RecordInput::class);
        $record = $data->findType('page', 'p1') ?? self::fail('no page');
        $data->saveType($input->update($record, ['sections' => [self::card(self::A, [
            'has_extra' => false,
            'extra' => null,
            'children' => [self::card(self::B, ['has_extra' => false])],
        ])]]));
        $this->assertSame('zebrapath', $data->findType('page', 'p1')?->get('sections')[0]['extra'] ?? null, 'kept from the stored block');
        $this->assertSame([], $this->found('page', 'zebrapath'));

        // The editor switches it back on and saves (its form posts the field's value again): found.
        $record = $data->findType('page', 'p1') ?? self::fail('no page');
        $data->saveType($input->update($record, ['sections' => [self::card(self::A, [
            'has_extra' => true,
            'extra' => 'zebrapath',
            'children' => [self::card(self::B, ['has_extra' => true, 'extra' => 'nestedyak'])],
        ])]]));

        $this->assertSame(['p1'], $this->found('page', 'zebrapath'));
        $this->assertSame(['p1'], $this->found('page', 'nestedyak'));
    }

    public function test_page_areas_words_with_search_values(): void
    {
        $this->seed('landing', 'l1', ['title' => 'Home', 'slug' => 'home', PageLayouts::LAYOUT => 'standard', PageLayouts::AREAS => [
            'main' => [self::card(self::A, ['intro' => 'Area otter', 'more' => ['href' => '/x', 'label' => 'Area link heron'], 'aside' => 'area marmot'])],
        ]]);

        $text = (string) $this->searchText('landing', 'l1');
        $this->assertStringContainsString('Area otter', $text);
        $this->assertStringContainsString('Area link heron', $text);
        $this->assertStringNotContainsString('marmot', $text);
        $this->assertSame(['l1'], $this->found('landing', 'otter'));
        $this->assertSame(['l1'], $this->found('landing', 'heron'));

        // A write of the areas alone recomputes the text.
        $data = $this->data();
        $record = $data->findType('landing', 'l1') ?? self::fail('no landing');
        $record->set(PageLayouts::AREAS, ['main' => [self::card(self::A, ['intro' => 'Area beaver'])]]);
        $data->saveType($record, validate: false);
        $this->assertSame([], $this->found('landing', 'otter'));
        $this->assertSame(['l1'], $this->found('landing', 'beaver'));

        // RecordSearch (the admin's search) finds it too.
        $this->assertSame(['l1'], array_map(static fn ($hit): string => $hit->id, $this->app()->container()->get(RecordSearch::class)->search('beaver', ['landing'])));
    }

    /**
     * "_areas" counts only for a type with page layouts: a full save of another type carries every key
     * its words come from, so it reads nothing stored first (a partial write would).
     */
    public function test_areas_are_no_search_source_of_a_type_without_page_layouts(): void
    {
        $search = $this->data()->searchTexts();
        $types = $this->data()->getTypeRegistry();

        $this->assertSame(['sections', 'columns'], $search->sources($types->get('page')), 'its own fields only');
        $this->assertSame([PageLayouts::AREAS, PageLayouts::LAYOUT, 'slug'], $search->sources($types->get('landing')), 'the areas, the layout and the pinned slug');
    }

    public function test_unplaced_column_words_are_not_indexed_until_shown(): void
    {
        $grid = static fn (string $layout): array => ['layout' => $layout, 'areas' => [
            'c1' => [self::card(self::A, ['intro' => 'Shown walrus'])],
            'c2' => [self::card(self::B, ['intro' => 'Unplaced narwhal'])],
        ]];
        // "full" shows c1 only: c2 is kept but never rendered, so it gives no words.
        $this->seed('page', 'p1', ['title' => 'About', 'columns' => $grid('full'), 'sections' => [
            ['_uid' => self::C, '_block' => 'grid', 'columns' => ['layout' => 'full', 'areas' => ['c1' => [], 'c2' => [self::card('dddddddddddddddd', ['intro' => 'Nested orca'])]]]],
        ]]);
        $this->assertSame(['p1'], $this->found('page', 'walrus'));
        $this->assertSame([], $this->found('page', 'narwhal'), 'an area the layout does not show');
        $this->assertSame([], $this->found('page', 'orca'), 'in an areas field inside a block too');

        // Switched to two columns: the area shows, its words count.
        $data = $this->data();
        $def = $data->getTypeRegistry()->get('page');
        $this->assertTrue($data->updateWhen($def, 'p1', Condition::all(), ['columns' => $grid('1-1'), 'sections' => [
            ['_uid' => self::C, '_block' => 'grid', 'columns' => ['layout' => '1-1', 'areas' => ['c1' => [], 'c2' => [self::card('dddddddddddddddd', ['intro' => 'Nested orca'])]]]],
        ]]));
        $this->assertSame(['p1'], $this->found('page', 'narwhal'));
        $this->assertSame(['p1'], $this->found('page', 'orca'));
    }

    public function test_page_areas_words_follow_the_layout(): void
    {
        // "standard" shows main only; the hero area is kept for "promo".
        $areas = ['hero' => [self::card(self::A, ['intro' => 'Hero puffin'])], 'main' => [self::card(self::B, ['intro' => 'Main otter'])]];
        $this->seed('landing', 'l1', ['title' => 'About', 'slug' => 'about', PageLayouts::LAYOUT => 'standard', PageLayouts::AREAS => $areas]);
        $this->assertSame(['l1'], $this->found('landing', 'otter'));
        $this->assertSame([], $this->found('landing', 'puffin'), 'an area the page layout does not show');

        // A write of "_layout" alone recomputes the text from the stored areas.
        $data = $this->data();
        $def = $data->getTypeRegistry()->get('landing');
        $this->assertTrue($data->updateWhen($def, 'l1', Condition::all(), [PageLayouts::LAYOUT => 'promo']));
        $this->assertSame(['l1'], $this->found('landing', 'puffin'));
        $this->assertTrue($data->updateWhen($def, 'l1', Condition::all(), [PageLayouts::LAYOUT => 'standard']));
        $this->assertSame([], $this->found('landing', 'puffin'), 'switched back: gone again');

        // The slug of a pinned type decides the layout too: "home" is pinned to promo.
        $this->assertTrue($data->updateWhen($def, 'l1', Condition::all(), ['slug' => 'home']));
        $this->assertSame(['l1'], $this->found('landing', 'puffin'), 'a write of the slug alone recomputes the text');
    }

    public function test_a_block_field_searchable_that_is_no_boolean_is_refused(): void
    {
        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage('Block "text_searchable": field "note": "searchable" is true or false, got "false"; write \'searchable\' => false (or true) in its config.');
        new BlockRegistry([TextSearchable::class]);
    }
}
