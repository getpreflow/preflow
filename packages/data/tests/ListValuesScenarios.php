<?php

declare(strict_types=1);

namespace Preflow\Data\Tests;

use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;

/**
 * @since 0.101.0 a field whose value is a list (FieldKinds::holdsList(): tags, a multiple relation,
 * a multiple asset) reads as a list on every storage: SQL drivers store it as JSON text, and the
 * DataManager decodes it on the way to the record, as the JSON driver hands it over. A text field
 * holding the same characters stays text. Run on JSON files, SQLite and MySQL.
 */
trait ListValuesScenarios
{
    protected DataManager $dm;

    abstract protected function storage(): string;

    protected function note(): TypeDefinition
    {
        $def = new TypeDefinition('note', 'note', $this->storage(), [
            'title' => new TypeFieldDefinition('title'),
            'related' => new TypeFieldDefinition('related', 'relation', config: ['relation' => ['to' => 'note', 'multiple' => true]]),
            'parent' => new TypeFieldDefinition('parent', 'relation', config: ['relation' => ['to' => 'note']]),
            'tags' => new TypeFieldDefinition('tags', 'tags'),
            'images' => new TypeFieldDefinition('images', 'asset', config: ['asset' => ['multiple' => true]]),
        ]);
        if ($this->storage() !== 'json') {
            (new RecordTableSync($this->dm))->sync($def);
        }

        return $def;
    }

    private function saveNote(TypeDefinition $def): void
    {
        $this->dm->saveType(DynamicRecord::fromArray($def, [
            'uuid' => 'n1',
            'title' => '["a","b"]',
            'related' => ['n2', 'n3'],
            'parent' => 'n2',
            'tags' => ['red', 'blue'],
            'images' => ['m1'],
        ]), false);
    }

    /** @param array<string, mixed> $values */
    private function assertListShape(array $values, string $where): void
    {
        $this->assertSame(['n2', 'n3'], $values['related'] ?? null, $where . ': a multiple relation');
        $this->assertSame(['red', 'blue'], $values['tags'] ?? null, $where . ': tags');
        $this->assertSame(['m1'], $values['images'] ?? null, $where . ': a multiple asset');
        $this->assertSame('n2', $values['parent'] ?? null, $where . ': a single relation stays an id');
        $this->assertSame('["a","b"]', $values['title'] ?? null, $where . ': a text field stays text');
    }

    public function test_a_list_field_reads_as_a_list_on_every_storage(): void
    {
        $def = $this->note();
        $this->saveNote($def);

        $this->assertListShape($this->dm->findIn($def, 'n1')?->toArray() ?? [], 'findIn()');
        $this->assertListShape($this->dm->queryIn($def)->get()->items()[0]->toArray(), 'queryIn()->get()');
        $this->assertListShape($this->dm->queryIn($def)->first()?->toArray() ?? [], 'first()');
        $this->assertListShape($this->dm->findIn($def, 'n1')?->localized('en')->toArray() ?? [], 'localized()');
    }

    public function test_a_record_read_and_saved_again_keeps_its_values(): void
    {
        $def = $this->note();
        $this->saveNote($def);
        $read = $this->dm->findIn($def, 'n1');
        $this->assertNotNull($read);

        $this->dm->saveType($read, false);

        $this->assertListShape($this->dm->findIn($def, 'n1')?->toArray() ?? [], 'saved again');
    }
}
