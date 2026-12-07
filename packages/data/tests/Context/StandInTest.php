<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Context;

use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\TypeRegistry;
use Preflow\Testing\ContextFactory;

/**
 * A preview's stand-in (RenderContext::standingIn()) answers DataManager::findType() for its type
 * and id while the preview's context runs; another id, another type, a query and every read after
 * the preview read what is stored.
 */
final class StandInTest extends TestCase
{
    private string $dir;

    private DataManager $dm;

    protected function setUp(): void
    {
        Contexts::reset();
        $this->dir = sys_get_temp_dir() . '/preflow_stand_in_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/models', 0777, true);
        foreach (['item' => 'items', 'other' => 'others'] as $key => $table) {
            file_put_contents($this->dir . "/models/{$key}.json", json_encode([
                'key' => $key, 'table' => $table, 'storage' => 'default',
                'fields' => ['title' => ['type' => 'string']],
            ]));
        }
        $this->dm = new DataManager(['default' => new JsonFileDriver($this->dir . '/json')], 'default', new TypeRegistry($this->dir . '/models', new Locales(['en'], 'en')));
        foreach (['i1' => 'Stored one', 'i2' => 'Stored two'] as $id => $title) {
            $this->dm->saveType($this->item($id, $title), validate: false);
        }
        $this->dm->saveType(new DynamicRecord($this->dm->getTypeRegistry()->get('other'), ['uuid' => 'i1', 'title' => 'Other']), validate: false);
    }

    protected function tearDown(): void
    {
        Contexts::reset();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function item(string $id, string $title): DynamicRecord
    {
        return new DynamicRecord($this->dm->getTypeRegistry()->get('item'), ['uuid' => $id, 'title' => $title]);
    }

    private function preview(): RenderContext
    {
        return ContextFactory::forTest()->workingCopies()->capturing()->skippingWrites()->because(Purpose::Preview);
    }

    private function title(string $type, string $id): ?string
    {
        return $this->dm->findType($type, $id)?->get('title');
    }

    public function test_a_stand_in_answers_find_for_its_type_and_id_only(): void
    {
        $ctx = $this->preview()->standingIn('item', 'i1', $this->item('i1', 'Unsaved'));

        Contexts::run($ctx, function (): void {
            $this->assertSame('Unsaved', $this->title('item', 'i1'));
            $this->assertSame('i1', $this->dm->findType('item', 'i1')?->getId());
            $this->assertSame('Stored two', $this->title('item', 'i2'), 'another id of the same type');
            $this->assertSame('Other', $this->title('other', 'i1'), 'the same id of another type');
        });
    }

    public function test_a_stand_in_without_an_id_is_read_with_the_id_it_stands_in_for(): void
    {
        $draft = new DynamicRecord($this->dm->getTypeRegistry()->get('item'), ['title' => 'Unsaved']);

        Contexts::run($this->preview()->standingIn('item', 'i1', $draft), function () use ($draft): void {
            $found = $this->dm->findType('item', 'i1');
            $this->assertSame('i1', $found?->getId());
            $found?->set('title', 'Changed by the render');
            $this->assertSame('Unsaved', $this->title('item', 'i1'), 'each read gets its own copy');
            $this->assertNull($draft->getId(), 'the given record is left as it was');
        });
    }

    public function test_a_stand_in_ends_with_its_context(): void
    {
        $ctx = $this->preview()->standingIn('item', 'i1', $this->item('i1', 'Unsaved'));

        Contexts::run(ContextFactory::forTest(), function () use ($ctx): void {
            Contexts::within($ctx, fn () => $this->assertSame('Unsaved', $this->title('item', 'i1')));
            $this->assertSame('Stored one', $this->title('item', 'i1'), 'after the stretch, in the same frame');
        });
        Contexts::run($ctx, fn () => $this->assertSame('Unsaved', $this->title('item', 'i1')));
        $this->assertSame('Stored one', $this->title('item', 'i1'), 'outside every render');
        Contexts::run(ContextFactory::forTest(), fn () => $this->assertSame('Stored one', $this->title('item', 'i1')));
        $this->assertSame('Stored one', $this->dm->driver('default')->findOne('items', 'i1')['title'] ?? null, 'nothing was written');
    }

    public function test_a_stand_in_is_refused_outside_a_preview_purpose(): void
    {
        $this->expectException(\LogicException::class);
        ContextFactory::forTest()->standingIn('item', 'i1', $this->item('i1', 'Unsaved'));
    }

    public function test_a_stand_in_that_is_not_a_record_of_its_type_is_refused_at_the_read(): void
    {
        foreach ([
            'not a record' => new \stdClass(),
            'another type' => new DynamicRecord($this->dm->getTypeRegistry()->get('other'), ['uuid' => 'i1']),
            'another id' => $this->item('i2', 'Two'),
        ] as $case => $record) {
            Contexts::run($this->preview()->standingIn('item', 'i1', $record), function () use ($case): void {
                try {
                    $this->dm->findType('item', 'i1');
                    $this->fail("{$case}: refused");
                } catch (\LogicException $e) {
                    $this->assertStringContainsString('item i1', $e->getMessage(), $case);
                }
            });
        }
    }

    public function test_queries_are_not_affected(): void
    {
        Contexts::run($this->preview()->standingIn('item', 'i1', $this->item('i1', 'Unsaved')), function (): void {
            $titles = array_map(static fn (DynamicRecord $r): string => $r->get('title'), $this->dm->queryType('item')->get()->items());
            sort($titles);
            $this->assertSame(['Stored one', 'Stored two'], $titles, 'documented limit: lists and queries read the stored rows');
        });
    }
}
