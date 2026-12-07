<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Content;

use Preflow\Folio\Tests\Support\TempRoots;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\Query;
use Preflow\Data\ResultSet;
use Preflow\Data\StorageDriver;
use Preflow\Data\TypeRegistry;
use Preflow\Folio\Content\ContentLocale;
use Preflow\Folio\Content\Singletons;
use Preflow\Folio\Content\TypeCatalog;
use Preflow\Testing\ContextFactory;

final class SingletonsTest extends TestCase
{
    protected function tearDown(): void
    {
        Contexts::reset();
    }

    public function test_memoized_per_request(): void
    {
        $dir = TempRoots::path('sgl_');
        mkdir($dir . '/models', 0777, true);
        file_put_contents($dir . '/models/site.json', json_encode([
            'key' => 'site', 'table' => 'site', 'storage' => 'json', 'id_field' => 'uuid', 'singleton' => true,
            'fields' => ['name' => ['type' => 'string']],
        ]));
        $inner = new JsonFileDriver($dir . '/store');
        $spy = new class ($inner) implements StorageDriver {
            public int $finds = 0;

            public function __construct(private JsonFileDriver $inner) {}

            public function findOne(string $type, string|int $id, string $idField = 'uuid'): ?array
            {
                $this->finds++;
                return $this->inner->findOne($type, $id, $idField);
            }

            public function findMany(string $type, Query $query): ResultSet { return $this->inner->findMany($type, $query); }
            public function save(string $type, string|int $id, array $data, string $idField = 'uuid'): void { $this->inner->save($type, $id, $data, $idField); }
            public function delete(string $type, string|int $id, string $idField = 'uuid'): void { $this->inner->delete($type, $id, $idField); }
            public function exists(string $type, string|int $id, string $idField = 'uuid'): bool { return $this->inner->exists($type, $id, $idField); }
            public function lastInsertId(): string|int { return $this->inner->lastInsertId(); }
            public function rawQuery(string $sql, array $bindings = []): array { return []; }
        };
        $registry = new TypeRegistry($dir . '/models');
        $dm = new DataManager(drivers: ['json' => $spy], defaultDriver: 'json', typeRegistry: $registry);
        $dm->saveType(DynamicRecord::fromArray($registry->get('site'), ['uuid' => 'site', 'name' => 'S']), validate: false);

        $singletons = new Singletons($dm, new TypeCatalog($dir . '/models'), new ContentLocale(Locales::single('en')));

        // Memoised per render frame (and context); a frame of its own reads again.
        Contexts::run(ContextFactory::forTest(), function () use ($singletons, $spy): void {
            $this->assertSame('S', $singletons->get('site')['name']);
            $this->assertSame('S', $singletons->get('site')['name']);
            $this->assertSame(1, $spy->finds);
            $this->assertNull($singletons->get('nope'));
        });
        Contexts::run(ContextFactory::forTest(), fn () => $singletons->get('site'));
        $this->assertSame(2, $spy->finds);
    }

    public function test_memoised_settings_are_still_a_read_of_every_page(): void
    {
        $dir = TempRoots::path('sgl_');
        mkdir($dir . '/models', 0777, true);
        file_put_contents($dir . '/models/site.json', json_encode([
            'key' => 'site', 'table' => 'site', 'storage' => 'json', 'id_field' => 'uuid', 'singleton' => true,
            'fields' => ['name' => ['type' => 'string']],
        ]));
        $registry = new TypeRegistry($dir . '/models');
        $dm = new DataManager(drivers: ['json' => new JsonFileDriver($dir . '/store')], defaultDriver: 'json', typeRegistry: $registry);
        $dm->saveType(DynamicRecord::fromArray($registry->get('site'), ['uuid' => 'site', 'name' => 'S']), validate: false);
        $log = new \Preflow\Folio\Tests\Support\ReadLog();
        $dm->observe($log);
        $singletons = new Singletons($dm, new TypeCatalog($dir . '/models'), new ContentLocale(Locales::single('en')));

        Contexts::run(ContextFactory::forTest(), static function () use ($singletons): void {
            $singletons->get('site');
            $singletons->get('site');
            $singletons->record('site');
        });

        $this->assertSame(['site#site', 'site#site', 'site#site'], $log->take());
        exec('rm -rf ' . escapeshellarg($dir));
    }

    /** A preview's stand-in (RenderContext::standingIn()) never shares a memo with a normal read of the same frame. */
    public function test_a_stand_in_never_shares_the_memo_of_a_normal_read(): void
    {
        $dir = TempRoots::path('sgl_');
        mkdir($dir . '/models', 0777, true);
        file_put_contents($dir . '/models/site.json', json_encode([
            'key' => 'site', 'table' => 'site', 'storage' => 'json', 'id_field' => 'uuid', 'singleton' => true,
            'fields' => ['name' => ['type' => 'string']],
        ]));
        $registry = new TypeRegistry($dir . '/models');
        $dm = new DataManager(drivers: ['json' => new JsonFileDriver($dir . '/store')], defaultDriver: 'json', typeRegistry: $registry);
        $dm->saveType(DynamicRecord::fromArray($registry->get('site'), ['uuid' => 'site', 'name' => 'Stored']), validate: false);
        $singletons = new Singletons($dm, new TypeCatalog($dir . '/models'), new ContentLocale(Locales::single('en')));
        $draft = DynamicRecord::fromArray($registry->get('site'), ['uuid' => 'site', 'name' => 'Unsaved']);

        Contexts::run(ContextFactory::forTest(), function () use ($singletons, $draft): void {
            $preview = Contexts::current()->workingCopies()->capturing()->skippingWrites()->because(Purpose::Preview);
            $this->assertSame('Stored', $singletons->get('site')['name']);
            $this->assertSame('Unsaved', Contexts::within($preview->standingIn('site', 'site', $draft), fn () => $singletons->get('site')['name']));
            $this->assertSame('Stored', $singletons->get('site')['name']);
            $this->assertSame('Stored', $singletons->record('site')?->get('name'));
            $this->assertSame('Stored', Contexts::within($preview, fn () => $singletons->get('site')['name']), 'the same preview without the stand-in');
        });
        Contexts::run(ContextFactory::forTest(), function () use ($singletons, $draft): void {
            $preview = Contexts::current()->workingCopies()->capturing()->skippingWrites()->because(Purpose::Preview);
            $this->assertSame('Unsaved', Contexts::within($preview->standingIn('site', 'site', $draft), fn () => $singletons->get('site')['name']), 'a preview first');
            $this->assertSame('Stored', $singletons->get('site')['name']);
        });
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
