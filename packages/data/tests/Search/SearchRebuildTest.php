<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\FrozenClock;
use Preflow\Data\ChangeDates;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\Driver\SqliteDriver;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\Search\SearchRebuild;
use Preflow\Data\Search\SearchTexts;
use Preflow\Data\Tests\Search\Fixtures\LabelValue;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\VersionFields;
use Preflow\Testing\ContextFactory;

require_once __DIR__ . '/Fixtures/LabelValue.php';

/**
 * Records written before their type kept a search text (SearchTexts, 0.95): `preflow search:rebuild`
 * (SearchRebuild::run()) writes theirs, and only that key; `db:check` and `migrate` name the types
 * whose records have none yet (SearchRebuild::missing()).
 */
final class SearchRebuildTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_search_rebuild_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    /** @return iterable<string, array{string}> */
    public static function storages(): iterable
    {
        yield 'json' => ['json'];
        yield 'sqlite' => ['sqlite'];
    }

    private function dm(string $storage): DataManager
    {
        if ($storage === 'json') {
            $driver = new JsonFileDriver($this->dir . '/data');
        } else {
            $pdo = new \PDO('sqlite:' . $this->dir . '/db.sqlite');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $driver = new SqliteDriver($pdo);
        }
        $dm = new DataManager(['default' => $driver], 'default');
        $dm->fieldKinds()->value('label', new LabelValue());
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

        return $dm;
    }

    private static function type(bool $searchValues, string $table = 'items'): TypeDefinition
    {
        return new TypeDefinition('item', $table, 'default', [
            'title' => new TypeFieldDefinition('title'),
            'link' => new TypeFieldDefinition('link', 'label'),
        ], searchValues: $searchValues);
    }

    private static function at(string $at, \Closure $write): mixed
    {
        return Contexts::run(ContextFactory::forTest()->withClock(new FrozenClock(new \DateTimeImmutable($at))), $write);
    }

    /** Three records (two in a published copy's table) written before search was switched on. */
    private function before(DataManager $dm): void
    {
        foreach (['items', 'items__published'] as $table) {
            $off = self::type(false, $table);
            (new RecordTableSync($dm))->sync($off, ['_version']);
            foreach (['a' => 'Read more', 'b' => 'Sign up', 'c' => 'Contact us'] as $id => $label) {
                if ($table === 'items__published' && $id === 'c') {
                    continue;
                }
                self::at('2026-01-0' . (ord($id) - 96) . 'T10:00:00Z', static fn () => $dm->saveType(DynamicRecord::fromArray($off, ['uuid' => $id, 'title' => 'T ' . $id, 'link' => ['href' => '/x', 'label' => $label]]), false));
            }
        }
    }

    /** @return array<string, mixed> */
    private static function stored(DataManager $dm, TypeDefinition $def, string $id): array
    {
        return $dm->driver('default')->findOne($def->table, $id) ?? [];
    }

    #[DataProvider('storages')]
    public function test_rebuild_fills_search_text_without_touching_dates(string $storage): void
    {
        $dm = $this->dm($storage);
        $this->before($dm);
        $on = self::type(true);
        $published = self::type(true, 'items__published');
        (new RecordTableSync($dm))->sync($on, ['_version']);
        (new RecordTableSync($dm))->sync($published, ['_version']);
        $before = [];
        foreach (['a', 'b', 'c'] as $id) {
            $before[$id] = array_intersect_key(self::stored($dm, $on, $id), array_flip([ChangeDates::FIELD, '_version']));
        }
        $this->assertSame('2026-01-01T10:00:00+00:00', $before['a'][ChangeDates::FIELD] ?? null, 'as written');
        $this->assertSame(1, (int) ($before['a']['_version'] ?? 0));

        $this->assertSame([], $dm->queryIn($on)->searchLoose('sign')->pluck('uuid'), 'switched on: not found until the rebuild');

        $rebuild = new SearchRebuild($dm, static fn (): array => [$on, $published, self::type(false, 'other')], chunk: 2);
        $lines = self::at('2026-02-01T10:00:00Z', static fn (): array => $rebuild->run());

        $this->assertSame(['item: 3 records', 'item (items__published): 2 records'], $lines, 'the working copies and the published ones, in batches');
        $this->assertSame(['b'], $dm->queryIn($on)->searchLoose('sign')->pluck('uuid'));
        $this->assertSame(['b'], $dm->queryIn($published)->searchLoose('sign')->pluck('uuid'));
        foreach (['a', 'b', 'c'] as $id) {
            $now = self::stored($dm, $on, $id);
            $this->assertSame($before[$id], array_intersect_key($now, $before[$id]), "{$id}: no change date or version moved");
            $this->assertSame(['href' => '/x', 'label' => ['a' => 'Read more', 'b' => 'Sign up', 'c' => 'Contact us'][$id]], is_string($now['link']) ? json_decode($now['link'], true) : $now['link']);
        }

        $this->assertSame(['item: 0 records', 'item (items__published): 0 records'], $rebuild->run(), 'a second run writes nothing');
        $this->assertSame(['item: 0 records', 'item (items__published): 0 records'], $rebuild->run('item'), 'a type asked for: its working and published copies');
    }

    #[DataProvider('storages')]
    public function test_db_check_lists_records_without_search_text(string $storage): void
    {
        $dm = $this->dm($storage);
        $this->before($dm);
        $on = self::type(true);
        $published = self::type(true, 'items__published');
        (new RecordTableSync($dm))->sync($on, ['_version']);
        (new RecordTableSync($dm))->sync($published, ['_version']);
        $rebuild = new SearchRebuild($dm, static fn (): array => [$on, $published, self::type(false, 'other')]);

        $this->assertSame([
            'item: 3 records have no search text yet; run `preflow search:rebuild item`',
            'item (items__published): 2 records have no search text yet; run `preflow search:rebuild item`',
        ], $rebuild->missing());

        $rebuild->run('item');
        $this->assertSame([], $rebuild->missing(), 'nothing left');

        // A record saved since keeps its text up to date by itself.
        $dm->saveType(DynamicRecord::fromArray($on, ['uuid' => 'd', 'title' => 'D', 'link' => null]), false);
        $this->assertSame('', self::stored($dm, $on, 'd')[SearchTexts::FIELD] ?? null, 'no words: empty, so it is not listed');
        $this->assertSame([], $rebuild->missing());
    }

    public function test_rebuild_names_a_type_that_keeps_no_search_text(): void
    {
        $dm = $this->dm('json');
        $rebuild = new SearchRebuild($dm, static fn (): array => [self::type(true), self::type(false, 'other')]);

        try {
            $rebuild->run('page');
            self::fail('refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('No type "page" keeps a search text; the types that do: item. Switch it on with "searchValues": true in its model file.', $e->getMessage());
        }
    }

    public function test_a_sql_table_without_the_column_is_named(): void
    {
        $dm = $this->dm('sqlite');
        $this->before($dm);

        $this->assertSame(['warning: item: its table items has no _search column yet; run `preflow migrate` first'], (new SearchRebuild($dm, static fn (): array => [self::type(true)]))->run());
        $dm->saveType(DynamicRecord::fromArray(self::type(true), ['uuid' => 'a', 'title' => 'T', 'link' => ['href' => '/x', 'label' => 'L']]), false);
        $this->assertArrayNotHasKey(SearchTexts::FIELD, self::stored($dm, self::type(true), 'a'), 'saved as before until migrate adds the column');
        $this->assertSame(['b'], $dm->queryIn(self::type(true))->searchLoose('T b')->pluck('uuid'), 'and searched as before: no query on a column that is not there');
    }
}
