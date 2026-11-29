<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Values;

use Preflow\Blocks\Layouts\LayoutConfigException;
use Preflow\Blocks\Layouts\LayoutInput;
use Preflow\Blocks\Layouts\LayoutResource;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Blocks\Values\AreasFieldValue;
use Preflow\Blocks\Values\BlocksFieldValue;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Records\RecordInput;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\CleansOnWrite;
use Preflow\Data\Values\DescribesShapes;
use Preflow\Data\Values\ListsReferences;
use Preflow\Data\Values\MergesInput;
use Preflow\Validation\ValidationException;

/**
 * The values of a blocks field (shape "blocks") and an areas field (shape "areas_value"),
 * registered on the DataManager's FieldKinds by BlocksServiceProvider: each block field read and
 * written through its own value, nested lists included, and the records they reference.
 */
final class BlocksFieldValueTest extends BlocksAppTestCase
{
    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccc';
    private const string G = '9a9a9a9a9a9a9a9a';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Blocks\\BlocksServiceProvider::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Columns\\GridLayouts::class];\n");
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Values\\Card::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Columns\\Grid::class], 'layouts' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Standard::class]];\n");
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['title' => ['type' => 'string'], 'sections' => ['type' => 'blocks'], 'columns' => ['type' => 'areas', 'layouts' => 'grid']],
        ]));
    }

    private static function blocksField(): TypeFieldDefinition
    {
        return new TypeFieldDefinition('sections', 'blocks');
    }

    private static function areasField(): TypeFieldDefinition
    {
        return new TypeFieldDefinition('columns', 'areas', config: ['layouts' => 'grid']);
    }

    private function blocks(): BlocksFieldValue
    {
        $value = $this->app()->container()->get(DataManager::class)->fieldKinds()->valueOf(self::blocksField());
        $this->assertInstanceOf(BlocksFieldValue::class, $value);

        return $value;
    }

    private function areas(): AreasFieldValue
    {
        $value = $this->app()->container()->get(DataManager::class)->fieldKinds()->valueOf(self::areasField());
        $this->assertInstanceOf(AreasFieldValue::class, $value);

        return $value;
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function card(string $uid, array $values = []): array
    {
        return ['_uid' => $uid, '_block' => 'value_card', ...$values];
    }

    public function test_registered_with_their_shapes_and_companions(): void
    {
        $blocks = $this->blocks();
        $areas = $this->areas();

        $this->assertSame('blocks', $blocks->shape(self::blocksField()));
        $this->assertSame('areas_value', $areas->shape(self::areasField()));
        $this->assertInstanceOf(CleansOnWrite::class, $blocks);
        $this->assertInstanceOf(ListsReferences::class, $blocks);
        $this->assertInstanceOf(CleansOnWrite::class, $areas);
        $this->assertInstanceOf(MergesInput::class, $areas);
        $this->assertInstanceOf(ListsReferences::class, $areas);
        $this->assertInstanceOf(DescribesShapes::class, $blocks);
        $this->assertSame(['blocks'], array_keys($blocks->shapes()));
        $this->assertSame(['areas_value'], array_keys($areas->shapes()));
    }

    public function test_blocks_output_reads_nested_values_through_their_kinds(): void
    {
        $stored = (string) json_encode([
            self::card(self::A, ['count' => '3', 'author' => 7, 'images' => '["i1","i2"]', 'body' => ['en' => '<p onclick="x()">Hi</p>', 'de' => '<p>Hallo</p>'], 'kind' => 'plain', 'url' => '/stored-only', 'children' => [
                self::card(self::B, ['count' => '2.50', 'kind' => 'link', 'url' => '/shown']),
            ]]),
            ['_uid' => self::C, '_block' => 'retired', 'count' => '3'],
        ]);

        $out = $this->blocks()->toOutput($stored, self::blocksField());

        $card = $out[0];
        $this->assertSame([self::A, 'value_card'], [$card['_uid'], $card['_block']], 'a block keeps its uid and key');
        $this->assertSame(3, $card['count'], 'a number stored as text reads as a number');
        $this->assertSame('7', $card['author'], 'a relation reads as its id');
        $this->assertSame(['i1', 'i2'], $card['images'], 'a media list stored as JSON text reads as a list');
        $this->assertSame(['en' => '<p>Hi</p>', 'de' => '<p>Hallo</p>'], $card['body'], 'locale maps kept, each locale through the value (rich text cleaned)');
        $this->assertNull($card['url'], 'a field its show_when hides is null');
        $this->assertSame(2.5, $card['children'][0]['count'], 'nested blocks too');
        $this->assertSame('/shown', $card['children'][0]['url']);
        $this->assertSame(['_uid' => self::C, '_block' => 'retired', 'count' => '3'], $out[1], 'an unknown block as stored');
        $this->assertSame([], $this->blocks()->toOutput(null, self::blocksField()), 'no blocks: an empty list');
    }

    public function test_blocks_output_is_a_list_whatever_is_stored(): void
    {
        // Final review finding 5: the shape "blocks" is a list; what is no list reads as none ([]).
        foreach (['not json', 42, true, '{"_uid":"x"'] as $stored) {
            $this->assertSame([], $this->blocks()->toOutput($stored, self::blocksField()), (string) json_encode($stored));
        }
        $this->assertSame([], $this->blocks()->toOutput(['not a block', 3], self::blocksField()), 'entries that are no block are left out');
    }

    public function test_areas_output_gives_layout_areas_and_unplaced_with_values_read(): void
    {
        $stored = ['layout' => '1-1', 'areas' => ['c1' => [self::card(self::A, ['count' => '3'])], 'c2' => [], 'c3' => [self::card(self::B)]]];

        $out = $this->areas()->toOutput((string) json_encode($stored), self::areasField());

        $this->assertSame(['layout', 'resolved', 'areas', 'unplaced'], array_keys($out));
        $this->assertSame('1-1', $out['layout']);
        $this->assertSame(['key' => '1-1', 'fallback' => false], $out['resolved']);
        $this->assertSame(['key' => 'full', 'fallback' => true], $this->areas()->toOutput(['layout' => 'gone', 'areas' => ['c1' => []]], self::areasField())['resolved'], 'a stored key the set lacks: the one with as many areas, marked');
        $this->assertSame(['c1', 'c2'], array_keys($out['areas']));
        $this->assertSame(3, $out['areas']['c1'][0]['count']);
        $this->assertSame(['c3'], array_keys($out['unplaced']));
        $this->assertEquals(new \stdClass(), $this->areas()->toOutput(null, self::areasField())['unplaced'], 'an empty map is an object');
    }

    public function test_areas_value_built_with_a_0_94_layout_resource_names_the_new_argument(): void
    {
        $container = $this->app()->container();
        $value = new AreasFieldValue(
            $this->blocks(),
            static fn (): LayoutResource => $container->get(LayoutResource::class),
            static fn (): LayoutInput => $container->get(LayoutInput::class),
        );

        $this->expectException(LayoutConfigException::class);
        $this->expectExceptionMessage('AreasFieldValue\'s second argument must return AreaLayoutSets (since 0.95; it was a LayoutResource): pass static fn () => $container->get(AreaLayoutSets::class).');
        $value->toOutput(['layout' => 'full', 'areas' => ['c1' => []]], self::areasField());
    }

    public function test_areas_merge_is_the_layout_input_s(): void
    {
        $stored = ['layout' => '1-1', 'areas' => ['c1' => [self::card(self::A)], 'c2' => [self::card(self::B)]]];
        $input = ['areas' => ['c2' => [self::card(self::C)]]];

        $this->assertSame(
            $this->app()->container()->get(LayoutInput::class)->mergeField(self::areasField(), $stored, $input),
            $this->areas()->merge($stored, $input, self::areasField()),
        );
    }

    public function test_to_stored_converts_block_values_and_passes_others_through(): void
    {
        $stored = $this->blocks()->toStored([self::card(self::A, ['count' => '3', 'body' => ['en' => '<p onclick="x()">Hi</p>']])], self::blocksField());

        $this->assertSame('3', $stored[0]['count'], 'a number is stored as given, as 0.92 stored it in a block (0.93 fix round 1); its output is the number');
        $this->assertSame(['en' => '<p>Hi</p>'], $stored[0]['body']);
        $this->assertSame(42, $this->blocks()->toStored(42, self::blocksField()), 'what does not convert passes through for the rules');
        $this->assertSame('not json', $this->blocks()->toStored('not json', self::blocksField()));
    }

    public function test_clean_keeps_clean_values_and_json_text_as_given(): void
    {
        $json = (string) json_encode([self::card(self::A, ['note' => '<p>Fine</p>', 'count' => '3']), 'not a block']);
        $this->assertSame($json, $this->blocks()->clean($json, self::blocksField()), 'nothing to clean: the same text');

        $dirty = (string) json_encode([self::card(self::A, ['note' => '<p onclick="x()">Fine</p>'])]);
        $cleaned = $this->blocks()->clean($dirty, self::blocksField());
        $this->assertIsString($cleaned, 'JSON text stays JSON text');
        $this->assertSame('<p>Fine</p>', json_decode($cleaned, true)[0]['note']);

        $areas = ['layout' => 'full', 'areas' => ['c1' => [self::card(self::A, ['note' => '<p onclick="x()">Fine</p>'])]]];
        $this->assertSame('<p>Fine</p>', $this->areas()->clean($areas, self::areasField())['areas']['c1'][0]['note']);
        $this->assertNull($this->blocks()->clean(null, self::blocksField()));
    }

    public function test_references_of_blocks_and_columns(): void
    {
        $sections = [
            self::card(self::A, ['author' => 'p1', 'images' => ['i1'], 'children' => [self::card(self::B, ['author' => 'p2', 'images' => '["i2","i1"]'])]]),
            ['_uid' => self::G, '_block' => 'grid', 'columns' => ['layout' => 'full', 'areas' => ['c1' => [self::card(self::C, ['author' => 'p3'])], 'c9' => [self::card(self::C, ['images' => ['i3']])]]]],
        ];

        $this->assertSame(['person' => ['p1', 'p2', 'p3'], 'asset' => ['i1', 'i2', 'i3']], $this->blocks()->references((string) json_encode($sections), self::blocksField()), 'every block field, nested blocks and columns (each area), each id once');
        $this->assertSame(['person' => ['p3']], $this->areas()->references(['layout' => 'full', 'areas' => ['c1' => [self::card(self::C, ['author' => 'p3'])]]], self::areasField()));
        $this->assertSame([], $this->blocks()->references(null, self::blocksField()));
    }

    public function test_hidden_block_field_is_not_output(): void
    {
        $sections = [self::card(self::A, ['count' => '1', 'secret' => 'code', 'children' => [self::card(self::B, ['secret' => 'inner'])]])];

        $out = $this->blocks()->toOutput($sections, self::blocksField());

        $this->assertArrayNotHasKey('secret', $out[0], 'a block field declared hidden is not read out');
        $this->assertArrayNotHasKey('secret', $out[0]['children'][0], 'nor in a nested block');
        $this->assertSame(1, $out[0]['count'], 'the other fields are');

        $columns = $this->areas()->toOutput(['layout' => '1-1', 'areas' => ['c1' => [self::card(self::A, ['secret' => 'code'])], 'c3' => [self::card(self::B, ['secret' => 'kept'])]]], self::areasField());
        $this->assertArrayNotHasKey('secret', $columns['areas']['c1'][0], 'nor in an area of an areas field');
        $this->assertArrayNotHasKey('secret', $columns['unplaced']['c3'][0], 'nor in an unplaced one');

        $referencing = [self::card(self::A, ['author' => 'p1', 'keeper' => 'p9'])];
        $this->assertSame(['person' => ['p1']], $this->blocks()->visibleReferences($referencing, self::blocksField()), 'what a hidden field references is not read out');
        $this->assertSame(['person' => ['p1', 'p9']], $this->blocks()->references($referencing, self::blocksField()), 'the usage check still counts it');
    }

    public function test_hidden_block_field_sent_is_refused(): void
    {
        $page = $this->app()->container()->get(DataManager::class)->getTypeRegistry()->get('page');
        try {
            $this->app()->container()->get(RecordInput::class)->create($page, [
                'uuid' => 'p1',
                'sections' => [self::card(self::A, ['secret' => 'guess', 'children' => [self::card(self::B, ['secret' => 'guess'])]])],
                'columns' => ['layout' => 'full', 'areas' => ['c1' => [self::card(self::C, ['secret' => 'guess'])]]],
            ]);
            self::fail('a hidden block field was taken');
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        ksort($errors);

        $this->assertSame([
            'columns.areas.c1.' . self::C . '.secret' => ['The type "Card" has no field "secret".'],
            'sections.' . self::A . '.children.' . self::B . '.secret' => ['The type "Card" has no field "secret".'],
            'sections.' . self::A . '.secret' => ['The type "Card" has no field "secret".'],
        ], $errors);
    }

    public function test_block_written_without_its_hidden_field_keeps_the_stored_value(): void
    {
        $data = $this->app()->container()->get(DataManager::class);
        $page = $data->getTypeRegistry()->get('page');
        $data->saveType(DynamicRecord::fromArray($page, [
            'uuid' => 'p1',
            'sections' => [self::card(self::A, ['secret' => 'kept', 'children' => [self::card(self::B, ['secret' => 'inner'])]])],
            'columns' => ['layout' => 'full', 'areas' => ['c1' => [self::card(self::C, ['secret' => 'column'])]]],
        ]), validate: false);
        $record = $data->findType('page', 'p1') ?? self::fail('no page');

        $written = $this->app()->container()->get(RecordInput::class)->update($record, [
            'sections' => [self::card(self::A, ['count' => '2', 'children' => [self::card(self::B), self::card(self::G)]]), self::card(self::C)],
            'columns' => ['areas' => ['c1' => [self::card(self::C, ['count' => '1'])]]],
        ])->toArray();

        $sections = $written['sections'];
        $this->assertSame('kept', $sections[0]['secret'], 'the stored value of the block with the same uid');
        $this->assertSame('2', $sections[0]['count']);
        $this->assertSame('inner', $sections[0]['children'][0]['secret'], 'in a nested block too');
        $this->assertArrayNotHasKey('secret', $sections[0]['children'][1], 'a new block has none');
        $this->assertArrayNotHasKey('secret', $sections[1], 'nor a block another list stored under its uid');
        $this->assertSame('column', $written['columns']['areas']['c1'][0]['secret'], 'in an areas field\'s area too');
    }

    public function test_field_its_show_when_hides_keeps_the_stored_value_on_a_write(): void
    {
        $data = $this->app()->container()->get(DataManager::class);
        $page = $data->getTypeRegistry()->get('page');
        $data->saveType(DynamicRecord::fromArray($page, [
            'uuid' => 'p1',
            'sections' => [
                self::card(self::A, ['kind' => 'link', 'url' => '/outer', 'children' => [self::card(self::B, ['kind' => 'link', 'url' => '/inner'])]]),
                self::card(self::C, ['kind' => 'link', 'url' => '/left-out']),
            ],
        ]), validate: false);
        $input = $this->app()->container()->get(RecordInput::class);
        $record = $data->findType('page', 'p1') ?? self::fail('no page');

        // The kind switched to plain hides the address: written as null (an API client sends back
        // what it read), as another value, or left out, the stored address stays.
        $written = $input->update($record, ['sections' => [
            self::card(self::A, ['kind' => 'plain', 'url' => null, 'children' => [self::card(self::B, ['kind' => 'plain', 'url' => '/ignored'])]]),
            self::card(self::C, ['kind' => 'plain']),
            self::card(self::G, ['kind' => 'plain', 'url' => '/new-block']),
        ]])->toArray();
        $sections = $written['sections'];
        $this->assertSame('/outer', $sections[0]['url'], 'given null while hidden: the stored value');
        $this->assertSame('/inner', $sections[0]['children'][0]['url'], 'a nested block: given another value while hidden');
        $this->assertSame('/left-out', $sections[1]['url'], 'left out while hidden');
        $this->assertArrayNotHasKey('url', $sections[2], 'a new block keeps nothing for a hidden field');

        // Saved, then shown again: the API reads the kept address back.
        $data->saveType(DynamicRecord::fromArray($page, $written), validate: false);
        $stored = $data->findType('page', 'p1')?->get('sections');
        $this->assertNull($this->blocks()->toOutput($stored, self::blocksField())[0]['url'], 'while hidden the API reads null');
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $this->assertIsArray($stored);
        $stored[0]['kind'] = 'link';
        $this->assertSame('/outer', $this->blocks()->toOutput($stored, self::blocksField())[0]['url'], 'shown again: the kept address');
    }

    public function test_doubled_uid_in_a_blocks_field_is_refused(): void
    {
        $page = $this->app()->container()->get(DataManager::class)->getTypeRegistry()->get('page');
        $message = 'The uid "' . self::A . '" is given to more than one block. Give each block its own "_uid", or leave it out for a new one.';
        $refused = function (array $sections) use ($page): array {
            try {
                $this->app()->container()->get(RecordInput::class)->create($page, ['uuid' => 'p1', 'sections' => $sections]);
            } catch (ValidationException $e) {
                return $e->errors();
            }
            self::fail('a doubled uid was taken');
        };

        $this->assertSame(['sections.1._uid' => [$message]], $refused([self::card(self::A), self::card(self::A)]), 'at the top level, as LayoutInput refuses it');
        $this->assertSame(['sections.1._uid' => [$message]], $refused([self::card(self::B, ['children' => [self::card(self::A)]]), self::card(self::A)]), 'a nested block and a top-level one');
        $this->assertSame(['sections.0.children.1._uid' => [$message]], $refused([self::card(self::A, ['children' => [self::card(self::B), self::card(self::A)]])]), 'a block and one nested in it');
        $this->assertSame(
            ['sections.1.columns.areas.c1.0._uid' => [$message]],
            $refused([self::card(self::A), ['_uid' => self::G, '_block' => 'grid', 'columns' => ['layout' => 'full', 'areas' => ['c1' => [self::card(self::A)]]]]]),
            'in the columns of a block too',
        );

        $written = $this->app()->container()->get(RecordInput::class)->create($page, ['uuid' => 'p2', 'sections' => [self::card(self::A), ['_block' => 'value_card'], ['_block' => 'value_card']]])->toArray();
        $this->assertCount(3, $written['sections'], 'blocks without a uid are not doubled');
    }

    public function test_hidden_value_survives_a_move_to_another_parent(): void
    {
        $data = $this->app()->container()->get(DataManager::class);
        $page = $data->getTypeRegistry()->get('page');
        $data->saveType(DynamicRecord::fromArray($page, [
            'uuid' => 'p1',
            'sections' => [self::card(self::A, ['secret' => 'outer', 'children' => [self::card(self::B, ['secret' => 'inner'])]])],
            'columns' => ['layout' => '1-1', 'areas' => [
                'c1' => [self::card(self::C, ['secret' => 'column', 'children' => [self::card(self::G, ['secret' => 'deep'])]])],
                'c2' => [],
            ]],
        ]), validate: false);
        $record = $data->findType('page', 'p1') ?? self::fail('no page');

        // The nested card moves to the top and the top card into it; in the columns the nested card
        // moves to the other column and its parent into it.
        $written = $this->app()->container()->get(RecordInput::class)->update($record, [
            'sections' => [self::card(self::B, ['children' => [self::card(self::A)]])],
            'columns' => ['areas' => ['c1' => [], 'c2' => [self::card(self::G, ['children' => [self::card(self::C)]])]]],
        ])->toArray();

        $this->assertSame('inner', $written['sections'][0]['secret'], 'a nested block moved to the top keeps its hidden value');
        $this->assertSame('outer', $written['sections'][0]['children'][0]['secret'], 'a top-level block moved into another keeps its');
        $c2 = $written['columns']['areas']['c2'];
        $this->assertSame('deep', $c2[0]['secret'], 'in an areas field: a nested block moved to another area');
        $this->assertSame('column', $c2[0]['children'][0]['secret'], 'and a top-level block moved into a nested list');
    }
}
