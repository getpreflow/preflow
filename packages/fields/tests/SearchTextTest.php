<?php

declare(strict_types=1);

namespace Preflow\Fields\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\Driver\SqliteDriver;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\Search\SearchTexts;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\TypeRegistry;
use Preflow\Data\Values\HoldsSearchText;
use Preflow\Fields\EmbedProviders;
use Preflow\Fields\FieldsServiceProvider;

/**
 * What the structured values of preflow/fields give to the search text (0.95, Search\SearchTexts)
 * of a type that searches its values: a link its label (each locale), a table its header and cells
 * (each locale), a location its address. Embed, code, json and date values give nothing.
 */
final class SearchTextTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fields_search_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/models', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    /** @return iterable<string, array{string}> */
    public static function storages(): iterable
    {
        yield 'json' => ['json'];
        yield 'sqlite' => ['sqlite'];
    }

    private function dm(string $storage, bool $searchValues = true): DataManager
    {
        file_put_contents($this->dir . '/models/venue.json', (string) json_encode([
            'key' => 'venue', 'table' => 'venue', 'storage' => $storage, 'id_field' => 'uuid', 'searchValues' => $searchValues,
            'fields' => [
                'name' => ['type' => 'string'],
                'more' => ['type' => 'link'],
                'prices' => ['type' => 'table'],
                'place' => ['type' => 'location'],
                'video' => ['type' => 'embed'],
                'snippet' => ['type' => 'code'],
                'data' => ['type' => 'json'],
                'opens' => ['type' => 'datetime'],
            ],
        ]));
        $driver = $storage === 'json' ? new JsonFileDriver($this->dir . '/data') : new SqliteDriver(new \PDO('sqlite:' . $this->dir . '/app.sqlite'));
        $dm = new DataManager([$storage => $driver], $storage, new TypeRegistry($this->dir . '/models'));
        FieldsServiceProvider::registerKinds($dm->fieldKinds(), static fn (): EmbedProviders => new EmbedProviders());
        if ($storage !== 'json') {
            (new RecordTableSync($dm))->sync($dm->getTypeRegistry()->get('venue'));
        }

        return $dm;
    }

    public function test_link_table_and_location_give_their_words_the_others_none(): void
    {
        $dm = $this->dm('json');
        $kinds = $dm->fieldKinds();
        foreach (['link', 'table', 'location'] as $type) {
            $this->assertInstanceOf(HoldsSearchText::class, $kinds->valueOf(new TypeFieldDefinition('x', $type)), "{$type} gives words");
        }
        foreach (['embed', 'code', 'json', 'datetime', 'time', 'daterange', 'color', 'phone'] as $type) {
            $this->assertNotInstanceOf(HoldsSearchText::class, $kinds->valueOf(new TypeFieldDefinition('x', $type)), "{$type} gives none");
        }
        $this->assertSame(['more', 'prices', 'place'], $dm->searchTexts()->fields($dm->getTypeRegistry()->get('venue')));

        $link = $kinds->valueOf(new TypeFieldDefinition('more', 'link'));
        $this->assertInstanceOf(HoldsSearchText::class, $link);
        $this->assertSame(['Tickets', 'Billette'], $link->searchText(['kind' => 'url', 'target' => 'https://example.com', 'label' => ['en' => 'Tickets', 'de' => 'Billette']], new TypeFieldDefinition('more', 'link')));
        $this->assertSame(['Read more'], $link->searchText('{"kind":"url","target":"/x","label":"Read more"}', new TypeFieldDefinition('more', 'link')), 'JSON text too');
        $this->assertSame([], $link->searchText(['kind' => 'url', 'target' => '/x'], new TypeFieldDefinition('more', 'link')), 'no label, no words: the address is none');
        $this->assertSame([], $link->searchText('nonsense', new TypeFieldDefinition('more', 'link')));

        $table = $kinds->valueOf(new TypeFieldDefinition('prices', 'table'));
        $this->assertInstanceOf(HoldsSearchText::class, $table);
        $this->assertSame(['Size', 'Grösse', 'CHF', 'Small', 'Large', 'Gross'], $table->searchText(['head' => [['en' => 'Size', 'de' => 'Grösse'], 'CHF'], 'rows' => [['Small', ''], [['en' => 'Large', 'de' => 'Gross'], '']]], new TypeFieldDefinition('prices', 'table')));
        $this->assertSame([], $table->searchText(null, new TypeFieldDefinition('prices', 'table')));

        $location = $kinds->valueOf(new TypeFieldDefinition('place', 'location'));
        $this->assertInstanceOf(HoldsSearchText::class, $location);
        $this->assertSame(["Harbour road 1\n8001 Town"], $location->searchText(['lat' => 47.3, 'lng' => 8.5, 'address' => "Harbour road 1\n8001 Town"], new TypeFieldDefinition('place', 'location')));
        $this->assertSame([], $location->searchText(['lat' => 47.3, 'lng' => 8.5], new TypeFieldDefinition('place', 'location')), 'coordinates are no words');
    }

    #[DataProvider('storages')]
    public function test_link_table_and_location_words_are_found(string $storage): void
    {
        $dm = $this->dm($storage);
        $def = $dm->getTypeRegistry()->get('venue');
        $dm->saveType(DynamicRecord::fromArray($def, [
            'uuid' => 'v1',
            'name' => 'Hall',
            'more' => ['kind' => 'url', 'target' => 'https://example.com/zebra', 'label' => ['en' => 'Lighthouse tickets', 'de' => 'Leuchtturmbillette']],
            'prices' => ['head' => ['Seat', 'Price'], 'rows' => [['Balcony walrus', '20']]],
            'place' => ['lat' => 47.3, 'lng' => 8.5, 'address' => 'Pelican quay 4'],
            'snippet' => 'quokkacode',
            'data' => ['marmot' => 'badger'],
        ]), validate: false);

        $ids = static fn (string $term): array => array_map(static fn (DynamicRecord $r): string => (string) $r->getId(), $dm->queryType('venue')->searchLoose($term)->get()->items());
        foreach (['Lighthouse', 'Leuchtturmbillette', 'Seat', 'walrus', 'Pelican'] as $word) {
            $this->assertSame(['v1'], $ids($word), "found by \"{$word}\"");
        }
        foreach (['zebra', 'badger', 'marmot', '47.3'] as $word) {
            $this->assertSame([], $ids($word), "not found by \"{$word}\"");
        }
        $stored = $dm->driver($storage)->findOne('venue', 'v1', 'uuid') ?? [];
        $this->assertStringNotContainsString('quokkacode', (string) ($stored[SearchTexts::FIELD] ?? ''), 'code is searched in its own column, never in the search text');
    }

    public function test_a_type_that_does_not_ask_keeps_none(): void
    {
        $dm = $this->dm('json', searchValues: false);
        $def = $dm->getTypeRegistry()->get('venue');
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'v1', 'name' => 'Hall', 'place' => ['lat' => 1, 'lng' => 2, 'address' => 'Pelican quay 4']]), validate: false);

        $this->assertSame([], $dm->queryType('venue')->searchLoose('Pelican')->get()->items());
        $this->assertArrayNotHasKey(SearchTexts::FIELD, $dm->driver('json')->findOne('venue', 'v1', 'uuid') ?? []);
    }
}
