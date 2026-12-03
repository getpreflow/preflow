<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests;

use Preflow\Blocks\BlockValueChecks;
use Preflow\Blocks\Tests\Fixtures\RuleSources\NoDraftTitlesProvider;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\TypeRegistry;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationException;
use Preflow\Validation\ValidationRule;

/**
 * Block field values are checked by the core on every validated write (0.92), through a booted app
 * without Folio: BlocksServiceProvider registers BlockValueChecks as a record check, so a seed, an
 * import or a REST save of a page is refused for a block value Folio's form would refuse, with the
 * same keys ("<field>.<uid>.<leaf>", "_areas.<area>.<uid>.<leaf>") and messages.
 */
final class BlockValueChecksTest extends BlocksAppTestCase
{
    private const A = 'aaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbb';
    private const C = 'cccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn [\n"
            . "    'classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\Section::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\SectionQuote::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\QuoteList::class],\n"
            . "    'layouts' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Standard::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Promo::class],\n"
            . "];\n");
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['title' => ['type' => 'string'], 'sections' => ['type' => 'blocks']],
        ]));
        $this->write('config/models/counted.json', (string) json_encode([
            'key' => 'counted', 'table' => 'counted', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['items' => ['type' => 'blocks', 'min' => 1, 'max' => 2], 'lists' => ['type' => 'blocks']],
        ]));
        $this->write('config/models/landing.json', (string) json_encode([
            'key' => 'landing', 'table' => 'landing', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['title' => ['type' => 'string'], 'slug' => ['type' => 'string']],
            'layouts' => ['allowed' => ['promo', 'standard'], 'default' => 'standard'],
        ]));
    }

    public function test_the_checks_are_bound(): void
    {
        $this->assertInstanceOf(BlockValueChecks::class, $this->app()->container()->get(BlockValueChecks::class));
    }

    public function test_required_block_field_is_refused_without_folio(): void
    {
        $record = DynamicRecord::fromArray($this->types()->get('page'), ['uuid' => 'p1', 'title' => 'About', 'sections' => [self::section(self::A, ['title' => ['en' => '', 'de' => 'Nur deutsch']])]]);
        try {
            $this->data()->saveType($record);
            $this->fail('a block without its required title was saved');
        } catch (ValidationException $e) {
            $this->assertSame(['sections.' . self::A . '.title' => ['This field is required.']], $e->errors(), 'required binds the default language');
        }
        $this->assertNull($this->data()->findType('page', 'p1'), 'nothing saved');

        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('page'), ['uuid' => 'p1', 'sections' => json_encode([self::section(self::A)])]));
        $this->assertNotNull($this->data()->findType('page', 'p1'), 'a valid block saves (JSON text too)');
    }

    public function test_nested_block_error_keys(): void
    {
        $quotes = [['_uid' => self::B, '_block' => 'section_quote', 'text' => 'Said'], ['_uid' => self::C, '_block' => 'section_quote', 'text' => '']];

        $this->assertSame(
            ['sections.' . self::A . '.quotes.' . self::C . '.text' => ['This field is required.']],
            $this->errors('page', ['sections' => [self::section(self::A, ['quotes' => $quotes])]]),
        );
    }

    public function test_select_option_inside_a_block_is_checked(): void
    {
        $this->assertSame(['sections.' . self::A . '.size' => ['Must be one of: s, l.']], $this->errors('page', ['sections' => [self::section(self::A, ['size' => 'xl'])]]));
        $this->assertSame([], $this->errors('page', ['sections' => [self::section(self::A, ['size' => 'l'])]]));
    }

    public function test_options_from_reads_the_same_blocks_values(): void
    {
        $sections = [
            self::section(self::A, ['answers' => ['Yes', 'No'], 'answer' => 'No']),
            self::section(self::B, ['answers' => ['Red', 'Blue'], 'answer' => 'Yes']),
            self::section(self::C, ['answers' => [], 'answer' => 'Yes']),
        ];

        $this->assertSame([
            'sections.' . self::B . '.answer' => ['Must be one of: Red, Blue.'],
            'sections.' . self::C . '.answer' => ['No choices yet: add values to Possible answers first.'],
        ], $this->errors('page', ['sections' => $sections]), 'each block against its own values');
    }

    public function test_field_kind_rules_apply_inside_blocks(): void
    {
        $this->data()->fieldKinds()->rules('link', static fn (array $config): array => [new class implements ValidationRule {
            public function validate(mixed $value, ValidationContext $context): true|string|Message
            {
                return is_string($value) && str_starts_with($value, 'javascript:') ? 'Not a safe link.' : true;
            }
        }]);

        $this->assertSame(['sections.' . self::A . '.website' => ['Not a safe link.']], $this->errors('page', ['sections' => [self::section(self::A, ['website' => 'javascript:alert(1)'])]]));
        $this->assertSame([], $this->errors('page', ['sections' => [self::section(self::A, ['website' => 'https://example.com'])]]));
    }

    public function test_hidden_block_field_is_not_checked(): void
    {
        $this->assertSame([], $this->errors('page', ['sections' => [self::section(self::A, ['kind' => 'text', 'button_url' => ''])]]), 'hidden: not required');
        $this->assertSame(['sections.' . self::B . '.button_url' => ['This field is required.']], $this->errors('page', ['sections' => [self::section(self::B, ['kind' => 'link', 'button_url' => ''])]]), 'shown: required');
    }

    public function test_unplaced_area_blocks_are_not_checked(): void
    {
        // "standard" has only "main": the "side" area is kept, not shown, and not checked.
        $this->assertSame([], $this->errors('landing', ['_layout' => 'standard', '_areas' => ['main' => [self::section(self::A)], 'side' => [self::section(self::B, ['title' => ''])]]]));
    }

    public function test_area_block_error_keys(): void
    {
        $this->assertSame(
            ['_areas.main.' . self::A . '.title' => ['This field is required.']],
            $this->errors('landing', ['_layout' => 'promo', '_areas' => json_encode(['hero' => [], 'main' => [self::section(self::A, ['title' => ''])]])]),
        );
    }

    public function test_readonly_field_given_no_rules_is_skipped(): void
    {
        $values = ['sections' => [self::section(self::A, ['title' => ''])]];

        $this->assertSame([], $this->errors('page', $values, ['sections' => []]), 'a field the caller gives no rules (Folio\'s read-only fields) is not checked');
        $this->assertSame(['sections.' . self::A . '.title'], array_keys($this->errors('page', $values, ['title' => []])), 'rules given for another field do not skip it');
    }

    public function test_unknown_blocks_are_skipped(): void
    {
        $this->assertSame([], $this->errors('page', ['sections' => [['_uid' => self::A, '_block' => 'retired', 'title' => '']]]));
    }

    public function test_block_count_without_folio(): void
    {
        $quotes = static fn (int $n): array => array_map(static fn (int $i): array => ['_uid' => str_repeat(dechex($i + 1), 16), '_block' => 'section_quote', 'text' => 'Said'], $n === 0 ? [] : range(0, $n - 1));
        $values = static fn (int $n): array => ['items' => $quotes($n), 'lists' => [['_uid' => self::A, '_block' => 'quote_list', 'quotes' => $quotes($n)]]];
        $errors = function (array $values): array {
            $errors = $this->errors('counted', $values);
            ksort($errors);

            return $errors;
        };

        $this->assertSame(
            ['items' => ['Add at least 1 block.'], 'lists.' . self::A . '.quotes' => ['Add at least 1 block.']],
            $errors($values(0)),
            'min 1: none is refused, at the top and nested in a block',
        );
        $this->assertSame(
            ['items' => ['At most 2 blocks allowed.'], 'lists.' . self::A . '.quotes' => ['At most 2 blocks allowed.']],
            $errors($values(3)),
            'max 2',
        );
        $this->assertSame([], $this->errors('counted', $values(1)));
        $this->assertSame([], $this->errors('counted', $values(2)));
        $this->assertSame(['items' => ['Add at least 1 block.']], $this->errors('counted', ['items' => '', 'lists' => []]), 'an empty text counts none');
        $this->assertSame(['items' => ['Add at least 1 block.']], $this->errors('counted', []), 'nor does no value');
        $this->assertSame(['items' => ['At most 2 blocks allowed.']], $this->errors('counted', ['items' => (string) json_encode($quotes(3))]), 'JSON text is counted');
    }

    public function test_the_count_rule_counts_a_list_or_its_json_text(): void
    {
        $count = new \Preflow\Blocks\Rules\BlockCount(1, 2);
        $context = new ValidationContext('items', []);

        $this->assertSame('validation.blocks.min', $count->validate(null, $context)->key);
        $this->assertSame('validation.blocks.min', $count->validate('', $context)->key);
        $this->assertTrue($count->validate([['_block' => 'a']], $context));
        $this->assertTrue($count->validate('[{"_block":"a"},{"_block":"b"}]', $context));
        $this->assertSame('validation.blocks.max', $count->validate([['_block' => 'a'], ['_block' => 'b'], ['_block' => 'c']], $context)->key);
        $this->assertSame([], \Preflow\Blocks\Rules\BlockCount::of([]), 'no limits: no rule');
        $this->assertEquals([new \Preflow\Blocks\Rules\BlockCount(1, null)], \Preflow\Blocks\Rules\BlockCount::of(['min' => '1']));
    }

    public function test_nested_block_in_another_field_is_refused(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn [\n"
            . "    'classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\Section::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Packages\\LibraryFaq::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Packages\\LibraryFaqItem::class],\n"
            . "    'layouts' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Standard::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Promo::class],\n"
            . "];\n");
        $item = static fn (string $uid): array => ['_uid' => $uid, '_block' => 'faq_item', 'question' => 'Why?'];
        $message = ['"Question" can only be placed inside a block that offers it.'];

        // The form's path (a validated save).
        $this->assertSame([], $this->errors('page', ['sections' => [['_uid' => self::A, '_block' => 'faq', 'items' => [$item(self::B)]]]]), 'inside the block whose field lists it');
        $this->assertSame(['sections.' . self::A . '._block' => $message], $this->errors('page', ['sections' => [$item(self::A)]]), 'a field without "allowed"');
        $this->assertSame(['_areas.main.' . self::A . '._block' => $message], $this->errors('landing', ['_layout' => 'standard', '_areas' => ['main' => [$item(self::A)]]]), 'a page area that does not list it');
        $this->assertSame(
            ['_areas.hero' => ['The area "hero" does not take "faq_item" blocks. Move it to another area or remove it.']],
            $this->errors('landing', ['_layout' => 'promo', '_areas' => ['hero' => [$item(self::A)], 'main' => []]]),
            'an area whose "allowed" leaves it out refuses it once: the area\'s refusal, not a second one for the same block',
        );

        // The API's path (the body through RecordInput, then the save).
        try {
            $this->data()->saveType($this->app()->container()->get(\Preflow\Data\Records\RecordInput::class)->create($this->types()->get('page'), ['uuid' => 'p2', 'sections' => [$item(self::C)]]));
            $this->fail('a nested-only block was written into a field that does not offer it');
        } catch (ValidationException $e) {
            $this->assertSame(['sections.' . self::C . '._block' => $message], $e->errors());
        }
        $this->assertNull($this->data()->findType('page', 'p2'));
    }

    /** @since 0.100.0 a blocks field's "except" (a block attribute's, or a type field's in JSON) refuses the blocks it names. */
    public function test_an_excepted_block_is_refused_on_every_write_path(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn [\n"
            . "    'classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\Section::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\SectionQuote::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\Shelf::class],\n"
            . "];\n");
        $this->write('config/models/board.json', (string) json_encode([
            'key' => 'board', 'table' => 'board', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['items' => ['type' => 'blocks', 'except' => ['section']]],
        ]));
        $shelf = static fn (string $uid, array $items = []): array => ['_uid' => $uid, '_block' => 'shelf', 'items' => $items];
        $here = static fn (string $block): array => ['"' . $block . '" cannot be placed here. Move it elsewhere or remove it.'];

        $this->assertSame([], $this->errors('page', ['sections' => [$shelf(self::A, [self::section(self::B)])]]), 'a block the field does not except');
        $this->assertSame(
            ['sections.' . self::A . '.items.' . self::B . '._block' => $here('Shelf')],
            $this->errors('page', ['sections' => [$shelf(self::A, [$shelf(self::B, [self::section(self::C)])])]]),
            'a shelf in a shelf: refused, and its own blocks are not checked',
        );
        $this->assertSame(['items.' . self::A . '._block' => $here('Section')], $this->errors('board', ['items' => [self::section(self::A, ['title' => ''])]]), 'a type field\'s "except" in JSON');
        $this->assertSame([], $this->errors('board', ['items' => [$shelf(self::A)]]));

        // The API's path (the body through RecordInput, then the save).
        try {
            $this->data()->saveType($this->app()->container()->get(\Preflow\Data\Records\RecordInput::class)->create($this->types()->get('board'), ['uuid' => 'b1', 'items' => [self::section(self::B)]]));
            $this->fail('an excepted block was written');
        } catch (ValidationException $e) {
            $this->assertSame(['items.' . self::B . '._block' => $here('Section')], $e->errors());
        }
        $this->assertNull($this->data()->findType('board', 'b1'));

        // Stored before the field excepted it (written without the checks): kept where it is, a new one refused.
        $stored = ['uuid' => 'b2', 'items' => [self::section(self::A)]];
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('board'), $stored), validate: false);
        $this->assertSame([], $this->errors('board', $stored), 'kept');
        $this->assertSame(['items.' . self::B . '._block' => $here('Section')], $this->errors('board', ['uuid' => 'b2', 'items' => [self::section(self::A), self::section(self::B)]]), 'a new one beside it');
    }

    /**
     * @since 0.101.0 a blocks field's "allowed" (a block attribute's, or a type field's in JSON)
     * refuses every block it does not list on every write path, not only in Folio's picker; one
     * stored before the list changed is kept where it is, as an excepted one is.
     */
    public function test_a_block_the_field_does_not_allow_is_refused_on_every_write_path(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn [\n"
            . "    'classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\Section::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\SectionQuote::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\Shelf::class],\n"
            . "];\n");
        $this->write('config/models/board.json', (string) json_encode([
            'key' => 'board', 'table' => 'board', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['items' => ['type' => 'blocks', 'allowed' => ['shelf']]],
        ]));
        $shelf = static fn (string $uid, array $items = []): array => ['_uid' => $uid, '_block' => 'shelf', 'items' => $items];
        $here = static fn (string $block): array => ['"' . $block . '" cannot be placed here. Move it elsewhere or remove it.'];

        $this->assertSame([], $this->errors('board', ['items' => [$shelf(self::A)]]), 'a block the field allows');
        $this->assertSame(['items.' . self::A . '._block' => $here('Section')], $this->errors('board', ['items' => [self::section(self::A, ['title' => ''])]]), 'a type field\'s "allowed" in JSON; its fields are not checked');
        $this->assertSame([], $this->errors('page', ['sections' => [$shelf(self::A)]]), 'a field without "allowed" takes every block');
        $this->assertSame(
            ['sections.' . self::A . '.quotes.' . self::B . '._block' => $here('Shelf')],
            $this->errors('page', ['sections' => [self::section(self::A, ['quotes' => [$shelf(self::B)]])]]),
            'a block attribute\'s "allowed" (Section::$quotes takes quotes only)',
        );

        // The API's path (the body through RecordInput, then the save).
        try {
            $this->data()->saveType($this->app()->container()->get(\Preflow\Data\Records\RecordInput::class)->create($this->types()->get('board'), ['uuid' => 'b1', 'items' => [self::section(self::B)]]));
            $this->fail('a block the field does not allow was written');
        } catch (ValidationException $e) {
            $this->assertSame(['items.' . self::B . '._block' => $here('Section')], $e->errors());
        }
        $this->assertNull($this->data()->findType('board', 'b1'));

        // Stored before the field's "allowed" left it out (written without the checks): kept where it is, a new one refused.
        $stored = ['uuid' => 'b2', 'items' => [self::section(self::A)]];
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('board'), $stored), validate: false);
        $this->assertSame([], $this->errors('board', $stored), 'kept');
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('board'), $stored));
        $this->assertSame(['items.' . self::B . '._block' => $here('Section')], $this->errors('board', ['uuid' => 'b2', 'items' => [self::section(self::A), self::section(self::B)]]), 'a new one beside it');
    }

    public function test_stored_nested_only_block_is_kept_and_a_new_one_refused(): void
    {
        $this->nestedOnlyFixtures();
        $d = 'dddddddddddddddd';
        $item = static fn (string $uid): array => ['_uid' => $uid, '_block' => 'faq_item', 'question' => 'Why?'];
        $message = ['"Question" can only be placed inside a block that offers it.'];
        // Stored before the fields stopped offering it (written without the checks).
        $stored = ['uuid' => 'd1', 'sections' => [$item(self::A), self::section(self::C, ['quotes' => [$item($d)]])], 'aside' => []];
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('doc'), $stored), validate: false);

        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('doc'), $stored));
        $this->assertSame([], $this->errors('doc', $stored), 'saved unchanged: kept');
        $checks = $this->app()->container()->get(BlockValueChecks::class);
        $unread = static fn (): never => throw new \LogicException('the stored values were read');
        $this->assertSame([], $checks->errors($this->types()->get('doc'), ['uuid' => 'd1', 'sections' => [self::section(self::A)]], [], $unread), 'nothing would be refused: the stored values are not read');
        $this->assertSame([], $checks->errors($this->types()->get('doc'), $stored, [], static fn (): array => $stored), 'given lazily: kept');
        $this->assertSame([], $this->errors('doc', ['uuid' => 'd1', 'sections' => [self::section(self::C, ['quotes' => [$item($d)]]), $item(self::A)]]), 'reordered: kept, the nested one too');
        $this->assertSame(['sections.' . self::B . '._block' => $message], $this->errors('doc', ['uuid' => 'd1', 'sections' => [$item(self::A), $item(self::B)]]), 'a new one beside it is refused');
        $this->assertSame(['aside.' . self::A . '._block' => $message], $this->errors('doc', ['uuid' => 'd1', 'sections' => [], 'aside' => [$item(self::A)]]), 'moved into another field that does not offer it: refused');
        $this->assertSame(['sections.' . self::A . '._block' => $message], $this->errors('doc', ['uuid' => 'd2', 'sections' => [$item(self::A)]]), 'another record: new');

        // A page area, the same.
        $page = ['uuid' => 'l1', 'title' => 'Landing', 'slug' => 'landing', '_layout' => 'standard', '_areas' => ['main' => [$item(self::A)]]];
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('landing'), $page), validate: false);
        $this->assertSame([], $this->errors('landing', $page), 'kept in its area');
        $this->assertSame(['_areas.main.' . self::B . '._block' => $message], $this->errors('landing', ['_areas' => ['main' => [$item(self::A), $item(self::B)]]] + $page), 'a new one in the area is refused');
    }

    public function test_stored_nested_only_block_is_kept_only_under_its_parent_and_as_its_kind(): void
    {
        $this->nestedOnlyFixtures();
        $d = 'dddddddddddddddd';
        $e = 'eeeeeeeeeeeeeeee';
        $item = static fn (string $uid): array => ['_uid' => $uid, '_block' => 'faq_item', 'question' => 'Why?'];
        $message = ['"Question" can only be placed inside a block that offers it.'];
        $stored = ['uuid' => 'd1', 'sections' => [self::section(self::A), self::section(self::C, ['quotes' => [$item($d)]]), self::section($e)]];
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('doc'), $stored), validate: false);

        $this->assertSame(
            ['sections.' . $e . '.quotes.' . $d . '._block' => $message],
            $this->errors('doc', ['uuid' => 'd1', 'sections' => [self::section(self::A), self::section(self::C), self::section($e, ['quotes' => [$item($d)]])]]),
            'moved under another parent block: refused',
        );
        $this->assertSame(
            ['sections.' . self::A . '._block' => $message],
            $this->errors('doc', ['uuid' => 'd1', 'sections' => [$item(self::A), self::section(self::C, ['quotes' => [$item($d)]]), self::section($e)]]),
            'a stored uid whose block changed is new',
        );
    }

    public function test_stored_nested_only_block_in_an_areas_field_is_kept_and_a_new_one_refused(): void
    {
        $this->nestedOnlyFixtures();
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Blocks\\BlocksServiceProvider::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Columns\\GridLayouts::class];\n");
        $this->write('config/models/columned.json', (string) json_encode([
            'key' => 'columned', 'table' => 'columned', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['columns' => ['type' => 'areas', 'layouts' => 'grid']],
        ]));
        $item = static fn (string $uid): array => ['_uid' => $uid, '_block' => 'faq_item', 'question' => 'Why?'];
        $message = ['"Question" can only be placed inside a block that offers it.'];
        $stored = ['uuid' => 'g1', 'columns' => ['layout' => '1-1', 'areas' => ['c1' => [$item(self::A)], 'c2' => []]]];
        $this->data()->saveType(DynamicRecord::fromArray($this->types()->get('columned'), $stored), validate: false);

        $this->assertSame([], $this->errors('columned', $stored), 'kept in its column');
        $this->assertSame(
            ['columns.areas.c1.' . self::B . '._block' => $message],
            $this->errors('columned', ['uuid' => 'g1', 'columns' => ['layout' => '1-1', 'areas' => ['c1' => [$item(self::A), $item(self::B)], 'c2' => []]]]),
            'a new one in the column is refused',
        );
        $this->assertSame(
            ['columns.areas.c2.' . self::A . '._block' => $message],
            $this->errors('columned', ['uuid' => 'g1', 'columns' => ['layout' => '1-1', 'areas' => ['c1' => [], 'c2' => [$item(self::A)]]]]),
            'moved into another column: refused',
        );
    }

    public function test_the_stored_values_are_read_once_however_many_nested_only_blocks_are_kept_or_refused(): void
    {
        $this->nestedOnlyFixtures();
        $d = 'dddddddddddddddd';
        $e = 'eeeeeeeeeeeeeeee';
        $f = 'ffffffffffffffff';
        $item = static fn (string $uid): array => ['_uid' => $uid, '_block' => 'faq_item', 'question' => 'Why?'];
        $message = ['"Question" can only be placed inside a block that offers it.'];
        $stored = ['uuid' => 'd1', 'sections' => [$item(self::A), self::section(self::C, ['quotes' => [$item($d)]])], 'aside' => [$item($e)]];
        $reads = 0;
        $read = static function () use (&$reads, $stored): array {
            ++$reads;

            return $stored;
        };
        // Three kept (two fields, one nested) and three refused (top level, nested, another field).
        $values = ['uuid' => 'd1', 'sections' => [$item(self::A), $item(self::B), self::section(self::C, ['quotes' => [$item($d), $item($f)]])], 'aside' => [$item($e), $item('9999999999999999')]];

        $errors = $this->app()->container()->get(BlockValueChecks::class)->errors($this->types()->get('doc'), $values, [], $read);

        $this->assertSame([
            'sections.' . self::B . '._block' => $message,
            'sections.' . self::C . '.quotes.' . $f . '._block' => $message,
            'aside.9999999999999999._block' => $message,
        ], $errors);
        $this->assertSame(1, $reads, 'the stored record is read once for the whole write');
    }

    public function test_a_rule_source_gets_the_locales_the_block_values_are_checked_in(): void
    {
        $container = $this->app()->container();
        $given = [];
        $container->get(\Preflow\Blocks\BlockRuleSources::class)->add(static function (\Preflow\Data\TypeFieldDefinition $field, \Preflow\Blocks\BlockDefinition $block, \Preflow\Data\Locales $locales) use (&$given): array {
            $given[] = $locales->default;

            return [];
        });
        $checks = $container->get(BlockValueChecks::class);

        $checks->blocks([self::section(self::A, ['title' => ['fr' => 'Bonjour']])], new \Preflow\Data\Locales(['fr', 'de'], 'fr'));
        $this->assertNotSame([], $given);
        $this->assertSame(['fr'], array_values(array_unique($given)), 'the checked locales, not the site\'s');

        $given = [];
        $checks->errors($this->types()->get('page'), ['sections' => [self::section(self::A)]]);
        $this->assertSame([$this->types()->get('page')->locales->default], array_values(array_unique($given)), 'a record\'s: its type\'s locales');
    }

    /** The section and FAQ blocks (faq_item is nested-only), and a type "doc" whose two blocks fields offer none. */
    public function test_a_packages_rule_source_listed_before_blocks_is_applied_and_page_areas_stay_checked(): void
    {
        $this->write('config/providers.php', "<?php\nreturn [\\" . NoDraftTitlesProvider::class . "::class, \\Preflow\\Blocks\\BlocksServiceProvider::class];\n");

        $this->assertSame(
            ['sections.' . self::A . '.title' => ['A section is not titled "Draft".']],
            $this->errors('page', ['sections' => [self::section(self::A, ['title' => 'Draft'])]]),
            'the source\'s rule, its English without a translator',
        );
        $this->assertSame(
            ['_areas.main.' . self::A . '.title' => ['This field is required.']],
            $this->errors('landing', ['_layout' => 'promo', '_areas' => ['hero' => [], 'main' => [self::section(self::A, ['title' => ''])]]]),
            'the page layout areas are checked: the checks are built after every provider booted',
        );
    }

    public function test_a_request_that_writes_nothing_builds_no_checks(): void
    {
        $this->write('config/providers.php', "<?php\nreturn [\\" . NoDraftTitlesProvider::class . "::class, \\Preflow\\Blocks\\BlocksServiceProvider::class];\n");
        $container = $this->app()->container();

        $this->assertTrue($container->bound(BlockValueChecks::class));
        $this->assertFalse($container->resolved(BlockValueChecks::class), 'no value checks built at boot');
        $this->assertFalse($container->resolved(\Preflow\Blocks\BlockRegistry::class), 'nor the block registry');
    }

    private function nestedOnlyFixtures(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn [\n"
            . "    'classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\Section::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Checks\\SectionQuote::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Packages\\LibraryFaq::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Packages\\LibraryFaqItem::class],\n"
            . "    'layouts' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Standard::class, \\Preflow\\Blocks\\Tests\\Fixtures\\Layouts\\Promo::class],\n"
            . "];\n");
        $this->write('config/models/doc.json', (string) json_encode([
            'key' => 'doc', 'table' => 'doc', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['sections' => ['type' => 'blocks'], 'aside' => ['type' => 'blocks']],
        ]));
    }

    /**
     * A valid section, with $values over it.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function section(string $uid, array $values = []): array
    {
        return array_replace(['_uid' => $uid, '_block' => 'section', 'title' => ['en' => 'Hello']], $values);
    }

    private function data(): DataManager
    {
        return $this->app()->container()->get(DataManager::class);
    }

    private function types(): TypeRegistry
    {
        return $this->app()->container()->get(TypeRegistry::class);
    }

    /**
     * The errors of a validated save of these values.
     *
     * @param array<string, mixed> $values
     * @param array<string, list<mixed>> $rules
     * @return array<string, list<string>>
     */
    private function errors(string $type, array $values, array $rules = []): array
    {
        try {
            $this->data()->validate(DynamicRecord::fromArray($this->types()->get($type), $values + ['uuid' => 'p1']), $rules);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return [];
    }
}
