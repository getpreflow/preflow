<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Search;

use PHPUnit\Framework\TestCase;
use Preflow\Data\ConditionalUpdates;
use Preflow\Data\Condition;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\Query;
use Preflow\Data\ResultSet;
use Preflow\Data\Search\SearchTexts;
use Preflow\Data\StorageDriver;
use Preflow\Data\Tests\Search\Fixtures\LabelValue;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\TypeRegistry;
use Preflow\Data\VersionFields;

require_once __DIR__ . '/Fixtures/LabelValue.php';

/**
 * How often a typed write reads the stored record for the search text (0.96): at most once, and
 * not at all when the write carries every field the text is made of or its caller holds the row.
 * Counted by a driver that decorates the JSON driver, as the manager sees any driver.
 */
final class SearchTextReadsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_search_reads_' . bin2hex(random_bytes(4));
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

    private static function type(bool $search): TypeDefinition
    {
        return new TypeDefinition('item', 'items', 'default', [
            'title' => new TypeFieldDefinition('title'),
            'a' => new TypeFieldDefinition('a', 'label'),
            'b' => new TypeFieldDefinition('b', 'label'),
            'c' => new TypeFieldDefinition('c', 'label'),
        ], locales: Locales::single('en'), searchValues: $search);
    }

    private static function link(string $label): array
    {
        return ['href' => '/x', 'label' => $label];
    }

    /**
     * The stored reads (findOne and findMany) a scenario makes on a manager over a counting
     * driver, after a record "r" was saved.
     *
     * @param \Closure(DataManager, TypeDefinition): void $scenario
     */
    private function reads(bool $search, bool $conditional, \Closure $scenario, bool $versioned = false): int
    {
        $dir = $this->dir . '/' . bin2hex(random_bytes(3));
        $driver = $conditional ? new CountingConditionalDriver(new JsonFileDriver($dir)) : new CountingDriver(new JsonFileDriver($dir));
        $dm = new DataManager(['default' => $driver], 'default', new TypeRegistry($this->dir . '/models', Locales::single('en')));
        $dm->fieldKinds()->value('label', new LabelValue());
        if ($versioned) {
            $dm->useVersionFields(new class implements VersionFields {
                public function of(TypeDefinition $def): ?string
                {
                    return '_version';
                }

                public function nonContent(TypeDefinition $def): array
                {
                    return [];
                }
            });
        }
        $def = self::type($search);
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'r', 'title' => 'T', 'a' => self::link('one'), 'b' => self::link('two'), 'c' => self::link('three'), '_version' => 1]), false);
        $driver->reads = 0;
        // A driver without ConditionalUpdates says once that its version check is not atomic.
        set_error_handler(static fn (): bool => true, E_USER_NOTICE);
        try {
            $scenario($dm, $def);
        } finally {
            restore_error_handler();
        }

        return $driver->reads;
    }

    public function test_search_text_reads_stored_once_at_most(): void
    {
        $all = static fn (DataManager $dm, TypeDefinition $def) => $dm->updateFieldsIfVersion($def, 'r', ['a' => self::link('x'), 'b' => self::link('y'), 'c' => self::link('z')], '_version', 1);
        $one = static fn (DataManager $dm, TypeDefinition $def) => $dm->updateFieldsIfVersion($def, 'r', ['b' => self::link('y')], '_version', 1);

        // A driver that checks the version in the write: the merge is the only read.
        $this->assertSame(0, $this->reads(true, true, $all), 'every source carried: no read');
        $this->assertSame(1, $this->reads(true, true, $one), 'one source carried: the one read, for the merge');
        // A driver that does not: the version check reads the row, the merge uses that read.
        $this->assertSame(1, $this->reads(true, false, $all), 'the version check is the one read');
        $this->assertSame(1, $this->reads(true, false, $one), 'the version check and the merge share one read');
        // A type without a search text: the same reads as before it existed.
        $this->assertSame(0, $this->reads(false, true, $one));
        $this->assertSame(1, $this->reads(false, false, $one));
    }

    public function test_save_type_of_a_record_the_caller_read_adds_no_read(): void
    {
        $save = static function (DataManager $dm, TypeDefinition $def): void {
            $record = $dm->findIn($def, 'r') ?? self::fail('stored');
            $record->set('b', self::link('changed'));
            $dm->saveType($record, false);
        };
        $this->assertSame($this->reads(false, false, $save), $this->reads(true, false, $save));
        $this->assertSame($this->reads(false, true, $save), $this->reads(true, true, $save));

        // A record that holds some of the fields, over a stored one: with a version field the
        // version check's read serves the merge; without, the merge is the one read.
        $partial = static function (DataManager $dm, TypeDefinition $def): void {
            $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'r', 'title' => 'T2', 'b' => self::link('changed')]), false);
        };
        $this->assertSame($this->reads(false, true, $partial, true), $this->reads(true, true, $partial, true));
        $this->assertSame($this->reads(false, false, $partial, true), $this->reads(true, false, $partial, true));
        $this->assertSame($this->reads(false, false, $partial) + 1, $this->reads(true, false, $partial));
    }

    public function test_conditional_writes_read_at_most_once_more_than_without_a_search_text(): void
    {
        $when = static fn (DataManager $dm, TypeDefinition $def) => $dm->updateWhen($def, 'r', Condition::all(), ['b' => self::link('y')]);
        $if = static fn (DataManager $dm, TypeDefinition $def) => $dm->updateIf($def, 'r', static fn (): array => ['b' => self::link('y')]);
        foreach ([$when, $if] as $write) {
            $this->assertLessThanOrEqual($this->reads(false, true, $write), $this->reads(true, true, $write), 'the row read for the write serves the merge');
        }
    }

    public function test_the_merged_words_are_the_same(): void
    {
        $dir = $this->dir . '/words';
        foreach ([false, true] as $conditional) {
            $driver = $conditional ? new CountingConditionalDriver(new JsonFileDriver($dir . (int) $conditional)) : new CountingDriver(new JsonFileDriver($dir . (int) $conditional));
            $dm = new DataManager(['default' => $driver], 'default', new TypeRegistry($this->dir . '/models', Locales::single('en')));
            $dm->fieldKinds()->value('label', new LabelValue());
            $def = self::type(true);
            $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'r', 'title' => 'T', 'a' => self::link('one'), 'b' => self::link('two'), 'c' => self::link('three'), '_version' => 1]), false);
            $this->assertTrue($dm->updateFieldsIfVersion($def, 'r', ['b' => self::link('y')], '_version', 1));
            $this->assertSame("one\ny\nthree", $driver->findOne('items', 'r')[SearchTexts::FIELD] ?? null);
        }
    }
}

class CountingDriver implements StorageDriver
{
    public int $reads = 0;

    public function __construct(protected readonly JsonFileDriver $inner) {}

    public function findOne(string $type, string|int $id, string $idField = 'uuid'): ?array { ++$this->reads; return $this->inner->findOne($type, $id, $idField); }

    public function findMany(string $type, Query $query): ResultSet { ++$this->reads; return $this->inner->findMany($type, $query); }

    public function save(string $type, string|int $id, array $data, string $idField = 'uuid'): void { $this->inner->save($type, $id, $data, $idField); }

    public function delete(string $type, string|int $id, string $idField = 'uuid'): void { $this->inner->delete($type, $id, $idField); }

    public function exists(string $type, string|int $id, string $idField = 'uuid'): bool { return $this->inner->exists($type, $id, $idField); }

    public function lastInsertId(): string|int { return $this->inner->lastInsertId(); }
}

final class CountingConditionalDriver extends CountingDriver implements ConditionalUpdates
{
    public function updateIfVersion(string $type, string|int $id, array $fields, string $versionField, ?int $expected, string $idField = 'uuid'): bool
    {
        return $this->inner->updateIfVersion($type, $id, $fields, $versionField, $expected, $idField);
    }
}
