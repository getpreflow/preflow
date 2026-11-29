<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Describe\Description;
use Preflow\Data\Describe\DescriptionContributors;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\Driver\SqliteDriver;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\Records\RecordInput;
use Preflow\Data\Records\RecordOutput;
use Preflow\Data\Records\RecordParts;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\Search\LooseFields;
use Preflow\Data\Search\SearchTexts;
use Preflow\Data\Tests\Search\Fixtures\LabelValue;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\TypeRegistry;
use Preflow\Data\Condition;
use Preflow\Validation\ValidationException;
use Preflow\Validation\RuleFactory;
use Preflow\Validation\ValidatorFactory;

require_once __DIR__ . '/Fixtures/LabelValue.php';

/**
 * The search text of a record (Search\SearchTexts, "_search", 0.95): opt-in per type
 * ("searchValues") or per field ("searchable": true), the words of the fields whose value gives
 * words (HoldsSearchText), written by every typed write, never output, described or accepted.
 */
final class SearchTextsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_search_texts_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/models', 0755, true);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    /** A manager on JSON files (or SQLite) whose "label" fields give words. */
    private function dm(string $storage = 'json', ?Locales $locales = null): DataManager
    {
        $driver = $storage === 'json'
            ? new JsonFileDriver($this->dir . '/data')
            : new SqliteDriver(self::pdo($this->dir . '/db.sqlite'));
        $dm = new DataManager(['default' => $driver], 'default', new TypeRegistry($this->dir . '/models', $locales ?? Locales::single('en')));
        $dm->fieldKinds()->value('label', new LabelValue());

        return $dm;
    }

    private static function pdo(string $file): \PDO
    {
        $pdo = new \PDO('sqlite:' . $file);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /** @param array<string, TypeFieldDefinition> $fields */
    private static function type(array $fields, bool $searchValues = true, ?Locales $locales = null): TypeDefinition
    {
        return new TypeDefinition('item', 'items', 'default', [
            'title' => new TypeFieldDefinition('title'),
            ...$fields,
        ], locales: $locales ?? Locales::single('en'), searchValues: $searchValues);
    }

    private static function link(string $label): array
    {
        return ['href' => '/x', 'label' => $label];
    }

    /** @return array<string, mixed> */
    private static function stored(DataManager $dm, TypeDefinition $def, string $id): array
    {
        return $dm->driver($def->storage)->findOne($def->table, $id, $def->idField) ?? [];
    }

    public function test_type_without_opt_in_has_no_search_text_and_no_column(): void
    {
        $dm = $this->dm('sqlite');
        $def = self::type(['link' => new TypeFieldDefinition('link', 'label')], searchValues: false);

        $this->assertFalse($dm->searchTexts()->applies($def));
        $this->assertSame([], $dm->searchTexts()->fields($def));
        $this->assertNull($dm->searchTexts()->of($def, ['link' => self::link('Read more')]));
        $this->assertNotContains(SearchTexts::FIELD, LooseFields::text($def, $dm->fieldKinds()));

        $lines = (new RecordTableSync($dm))->sync($def);
        $this->assertNotContains('added column items._search', $lines);
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', 'link' => self::link('Read more')]), false);
        $this->assertArrayNotHasKey(SearchTexts::FIELD, self::stored($dm, $def, 'a'), 'no column, no key: as before 0.95');
        $this->assertSame([], $dm->queryIn($def)->searchLoose('more')->pluck('uuid'));

        // Switched on: the sync adds the column.
        $on = self::type(['link' => new TypeFieldDefinition('link', 'label')]);
        $this->assertContains('added column items._search', (new RecordTableSync($dm))->sync($on));
    }

    public function test_search_values_type_collects_its_fields_words(): void
    {
        $dm = $this->dm();
        $def = self::type([
            'link' => new TypeFieldDefinition('link', 'label'),
            'n' => new TypeFieldDefinition('n', 'number'),
            'cta' => new TypeFieldDefinition('cta', 'label'),
        ]);

        $this->assertTrue($dm->searchTexts()->applies($def));
        $this->assertSame(['link', 'cta'], $dm->searchTexts()->fields($def), 'only fields whose value gives words; text fields are searched in their own columns');
        $this->assertSame(['title', SearchTexts::FIELD], LooseFields::text($def, $dm->fieldKinds()));

        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'Title', 'link' => self::link("Read\n  more"), 'n' => 3, 'cta' => self::link('Sign up')]), false);
        $this->assertSame("Read more\nSign up", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, 'one piece a line, whitespace collapsed');
        $this->assertSame(['a'], $dm->queryIn($def)->searchLoose('sign')->pluck('uuid'));

        // A type from a model file says it with "searchValues"; anything but true or false is refused.
        file_put_contents($this->dir . '/models/page.json', json_encode(['key' => 'page', 'table' => 'pages', 'searchValues' => true, 'fields' => ['link' => ['type' => 'label']]]));
        $this->assertTrue($this->dm()->getTypeRegistry()->get('page')->searchValues);
        file_put_contents($this->dir . '/models/page.json', json_encode(['key' => 'page', 'table' => 'pages', 'searchValues' => 'yes', 'fields' => []]));
        try {
            $this->dm()->getTypeRegistry()->get('page');
            self::fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Type "page": "searchValues" is true or false.', $e->getMessage());
        }
    }

    public function test_searchable_true_field_alone(): void
    {
        $dm = $this->dm();
        $def = self::type([
            'link' => new TypeFieldDefinition('link', 'label', searchable: true),
            'cta' => new TypeFieldDefinition('cta', 'label'),
            'secret' => new TypeFieldDefinition('secret', 'label', searchable: true, config: ['hidden' => true]),
        ], searchValues: false);

        $this->assertTrue($dm->searchTexts()->applies($def));
        $this->assertSame(['link', 'secret'], $dm->searchTexts()->fields($def), 'a hidden field counts when it says searchable');
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', 'link' => self::link('Read more'), 'cta' => self::link('Sign up'), 'secret' => self::link('Code')]), false);
        $this->assertSame("Read more\nCode", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null);
    }

    public function test_searchable_false_field_left_out(): void
    {
        $dm = $this->dm();
        $def = self::type([
            'link' => new TypeFieldDefinition('link', 'label'),
            'cta' => new TypeFieldDefinition('cta', 'label', searchable: false),
            'secret' => new TypeFieldDefinition('secret', 'label', config: ['hidden' => true]),
        ]);

        $this->assertSame(['link'], $dm->searchTexts()->fields($def), '"searchable": false and a hidden field are left out');
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', 'link' => self::link('Read more'), 'cta' => self::link('Sign up'), 'secret' => self::link('Code')]), false);
        $this->assertSame('Read more', self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null);
        $this->assertSame([], $dm->queryIn($def)->searchLoose('sign')->pluck('uuid'));
    }

    public function test_hidden_by_show_when_not_indexed(): void
    {
        $dm = $this->dm();
        $def = self::type([
            'has_cta' => new TypeFieldDefinition('has_cta', 'boolean'),
            'link' => new TypeFieldDefinition('link', 'label'),
            'cta' => new TypeFieldDefinition('cta', 'label', config: ['show_when' => ['field' => 'has_cta', 'in' => [true]]]),
        ]);

        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', 'has_cta' => false, 'link' => self::link('Read more'), 'cta' => self::link('Sign up')]), false);
        $this->assertSame('Read more', self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, 'hidden: its stored value is kept, its words are not indexed');
        $this->assertSame('Sign up', self::stored($dm, $def, 'a')['cta']['label'] ?? null);

        // A write of the field that decides alone (no field that gives words) still counts.
        $this->assertTrue($dm->updateWhen($def, 'a', Condition::all(), ['has_cta' => true]));
        $this->assertSame("Read more\nSign up", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, 'shown: found');
    }

    public function test_words_of_every_locale(): void
    {
        $locales = new Locales(['en', 'de'], 'en');
        foreach (['json', 'sqlite'] as $storage) {
            $dm = $this->dm($storage, $locales);
            $def = self::type(['link' => new TypeFieldDefinition('link', 'label', translatable: true)], locales: $locales);
            (new RecordTableSync($dm))->sync($def);

            $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', 'link' => ['en' => self::link('Read more'), 'de' => self::link('Weiterlesen'), 'fr' => null]]), false);
            $this->assertSame("Read more\nWeiterlesen", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, $storage);
            $this->assertSame(['a'], $dm->queryIn($def)->searchLoose('weiterlesen')->pluck('uuid'), $storage . ': every locale, whatever the language searched in');

            // Read back from SQL the map is JSON text: the same words.
            $this->assertSame("Read more\nWeiterlesen", $dm->searchTexts()->of($def, self::stored($dm, $def, 'a')), $storage);
        }
    }

    public function test_cut_at_60000_characters_on_a_word(): void
    {
        $dm = $this->dm();
        $def = self::type(['body' => new TypeFieldDefinition('body', 'label')]);
        $words = str_repeat('wörter ', 9000) . 'tail'; // 7 characters a word: 63,004 characters

        $text = $dm->searchTexts()->of($def, ['body' => ['words' => $words]]);

        $this->assertNotNull($text);
        $this->assertLessThanOrEqual(SearchTexts::MAX_CHARS, mb_strlen($text));
        $this->assertGreaterThan(SearchTexts::MAX_CHARS - 10, mb_strlen($text), 'cut close to the limit');
        $this->assertStringStartsWith($text, $words);
        $this->assertStringEndsWith('wörter', $text, 'cut before a word, never inside one');
        $this->assertSame(' ', mb_substr($words, mb_strlen($text), 1));

        $this->assertSame(str_repeat('x', SearchTexts::MAX_CHARS), $dm->searchTexts()->of($def, ['body' => ['words' => str_repeat('x', SearchTexts::MAX_CHARS + 5)]]), 'one word past the limit: cut at it');
        $this->assertSame('', $dm->searchTexts()->of($def, ['body' => null]), 'a type that applies, without words: empty, not null');
    }

    public function test_search_text_is_never_output_or_accepted(): void
    {
        file_put_contents($this->dir . '/models/item.json', json_encode([
            'key' => 'item', 'table' => 'items', 'searchValues' => true,
            'fields' => ['title' => ['type' => 'string'], 'link' => ['type' => 'label']],
        ]));
        $dm = $this->dm();
        $def = $dm->getTypeRegistry()->get('item');
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', 'link' => self::link('Read more')]), false);
        $record = $dm->findIn($def, 'a') ?? self::fail('stored');
        $this->assertSame('Read more', $record->get(SearchTexts::FIELD), 'stored beside the fields, as the change date');

        $output = (new RecordOutput($dm, new RecordParts()))->toArray($record);
        $this->assertArrayNotHasKey(SearchTexts::FIELD, $output, 'never output');

        $description = (new Description($dm->getTypeRegistry(), $dm->fieldKinds(), new DescriptionContributors()))->toArray();
        $this->assertStringNotContainsString(SearchTexts::FIELD, (string) json_encode($description), 'never described');

        $input = new RecordInput($dm, new RecordParts(), new ValidatorFactory(new RuleFactory()));
        foreach ([fn () => $input->update($record, [SearchTexts::FIELD => 'guessed']), fn () => $input->create($def, ['_id' => 'b', 'title' => 'B', SearchTexts::FIELD => 'x'])] as $write) {
            try {
                $write();
                self::fail('refused');
            } catch (ValidationException $e) {
                $this->assertSame([SearchTexts::FIELD], array_keys($e->errors()), 'refused as a key the type does not have');
            }
        }
        $this->assertSame('Read more', self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null);
    }

    /** @return iterable<string, array{string}> */
    public static function storages(): iterable
    {
        yield 'json' => ['json'];
        yield 'sqlite' => ['sqlite'];
    }

    #[DataProvider('storages')]
    public function test_partial_write_keeps_other_fields_words(string $storage): void
    {
        $dm = $this->dm($storage);
        $def = self::type(['link' => new TypeFieldDefinition('link', 'label'), 'cta' => new TypeFieldDefinition('cta', 'label')]);
        (new RecordTableSync($dm))->sync($def, ['_version', '_order']);
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', 'link' => self::link('Read more'), 'cta' => self::link('Sign up'), '_version' => 1]), false);

        $this->assertTrue($dm->updateFieldsIfVersion($def, 'a', ['cta' => self::link('Join now')], '_version', 1));
        $this->assertSame("Read more\nJoin now", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, 'the stored record is merged before the text is made');

        $this->assertTrue($dm->updateWhen($def, 'a', Condition::all(), ['link' => self::link('Continue')]));
        $this->assertSame("Continue\nJoin now", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, 'a conditional write');

        $this->assertTrue($dm->updateIf($def, 'a', static fn (): array => ['cta' => self::link('Go')]));
        $this->assertSame("Continue\nGo", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, 'a checked write');

        // A write that carries no field that gives words leaves the text alone (no read, no change).
        $dm->driver('default')->save('items', 'a', [SearchTexts::FIELD => 'as it was'], 'uuid');
        $this->assertTrue($dm->updateFieldsIfVersion($def, 'a', ['_order' => 3, 'title' => 'New'], '_version', 1));
        $this->assertSame('as it was', self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null);

        // A whole record saved again: made from what it holds.
        $dm->saveType($dm->findIn($def, 'a') ?? self::fail('stored'), false);
        $this->assertSame("Continue\nGo", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null);
    }

    /**
     * A system key's words may depend on other values of the record (0.95: the page layout
     * decides which areas show): the step gets the record's values as a third argument, and the
     * keys it names as sources make a write of them alone recompute the text. A step written for
     * two arguments keeps working.
     */
    public function test_system_key_reads_the_record_and_its_sources_recompute(): void
    {
        $dm = $this->dm();
        $def = self::type([]);
        $dm->searchTexts()->systemKey('_notes', static fn (mixed $stored, TypeDefinition $def, array $values): array => ($values['_show'] ?? false) === true ? [(string) $stored] : [], static fn (TypeDefinition $def): array => ['_notes', '_show']);
        $dm->searchTexts()->systemKey('_plain', static fn (mixed $stored, TypeDefinition $def): array => [(string) $stored]);
        $this->assertSame(['_notes', '_show', '_plain'], $dm->searchTexts()->sources($def));
        $this->assertSame([], $dm->searchTexts()->sources(self::type([], searchValues: false)), 'only for a type with searchValues');

        // A key whose sources are [] for a type gives it no words: no write of the type reads for it.
        $dm->searchTexts()->systemKey('_elsewhere', static fn (mixed $stored, TypeDefinition $def): array => [(string) $stored], static fn (TypeDefinition $def): array => []);
        $this->assertSame(['_notes', '_show', '_plain'], $dm->searchTexts()->sources($def));

        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'a', 'title' => 'T', '_notes' => 'Hidden walrus', '_plain' => 'Plain heron', '_elsewhere' => 'Absent gannet', '_show' => false]), false);
        $this->assertSame('Plain heron', self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null);

        $this->assertTrue($dm->updateWhen($def, 'a', Condition::all(), ['_show' => true]));
        $this->assertSame("Hidden walrus\nPlain heron", self::stored($dm, $def, 'a')[SearchTexts::FIELD] ?? null, 'a write of a source alone, merged with the stored record');
    }
}
