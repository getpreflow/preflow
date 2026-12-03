<?php

declare(strict_types=1);

namespace Preflow\Publishing\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Preflow\Data\ChangeDates;
use Preflow\Data\Html\RichTextCheck;
use Preflow\Data\Migration\MigrationRegistry;
use Preflow\Data\Schema\RecordTables;
use Preflow\Publishing\PublishState;

/**
 * `preflow richtext:check --fix` (0.102.2) on a publishing type: the working copy and the
 * published copy of a record are tidied alike, and the record still reads as published: the
 * working `_version`, the snapshot's `_published_version`, both change dates and the revisions
 * stay as they were. Also: a draft save of a published record whose text an editor left untidy
 * stays published (the save tidies; publishing compares both sides tidied).
 */
final class RichTextCheckFixTest extends PublishingAppTestCase
{
    private const string LEFT = '<div><br />Eins<br /><br /></div><p><br /></p>';

    private const string TIDY = '<p>Eins</p>';

    protected function setUp(): void
    {
        parent::setUp();
        $fixtures = var_export(__DIR__ . '/Fixtures', true);
        $this->write('config/data.php', <<<PHP
            <?php
            return [
                'drivers' => [
                    'json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data'],
                    'sqlite' => ['path' => __DIR__ . '/../storage/app.sqlite'],
                ],
                'default' => 'json',
                'models_path' => __DIR__ . '/models',
                'model_paths' => [{$fixtures}],
            ];
            PHP);
        @mkdir($this->dir . '/storage', 0777, true);
        foreach (['article' => 'json', 'sarticle' => 'sqlite'] as $key => $storage) {
            $this->write('config/models/' . $key . '.json', (string) json_encode(['key' => $key, 'table' => $key, 'storage' => $storage, 'publishing' => true, 'fields' => [
                'title' => ['type' => 'string'],
                'body' => ['type' => 'richtext'],
                'intro' => ['type' => 'richtext', 'translatable' => true],
            ]]));
        }
    }

    /** @return array<string, array{string}> */
    public static function storages(): array
    {
        return ['JSON' => ['article'], 'SQLite' => ['sarticle']];
    }

    /** Published, then both copies given the text as an editor left it (stored before 0.102.2). */
    private function publishedWithLeftovers(string $type): void
    {
        if ($type === 'sarticle') {
            ($this->app()->container()->get(MigrationRegistry::class)->steps()['publishing.tables'] ?? throw new \RuntimeException('step'))();
        }
        $this->publisher()->publish($this->working($type, 'a1', ['title' => 'T', 'body' => '<p>x</p>', 'intro' => ['en' => '<p>x</p>']]), 'import');
        $def = $this->dm()->getTypeRegistry()->get($type);
        $driver = $this->dm()->driver($def->storage);
        foreach ([$def->table, $def->table . '__published'] as $table) {
            $row = $driver->findOne($table, 'a1') ?? $this->fail($table);
            $intro = ['en' => self::LEFT, 'de' => '<p><br /></p>'];
            $driver->save($table, 'a1', ['body' => self::LEFT, 'intro' => $def->storage === 'sqlite' ? json_encode($intro) : $intro] + $row);
        }
    }

    private function check(): RichTextCheck
    {
        $container = $this->app()->container();
        $dm = $this->dm();

        return new RichTextCheck($dm, static function () use ($container, $dm): array {
            $defs = array_map(static fn (string $key) => $dm->getTypeRegistry()->get($key), $dm->getTypeRegistry()->keys());
            foreach ($container->get(RecordTables::class)->all() as $entry) {
                $defs[] = $entry['def'];
            }

            return $defs;
        });
    }

    /** @return array<string, mixed> */
    private function raw(string $type, string $table): array
    {
        $def = $this->dm()->getTypeRegistry()->get($type);

        return $this->dm()->driver($def->storage)->findOne($table, 'a1') ?? [];
    }

    #[DataProvider('storages')]
    public function test_fix_keeps_a_published_record_published(string $type): void
    {
        $this->publishedWithLeftovers($type);
        $working = $this->raw($type, $type);
        $snapshot = $this->raw($type, $type . '__published');
        $revisions = $this->publisher()->revisions($type, 'a1');
        $this->assertSame([$type => 3, $type . '__published' => 3], array_count_values(array_column($this->check()->find($type), 'table')));

        $result = $this->check()->fix($this->dir . '/storage/backups', $type);

        $this->assertSame([], $result['left']);
        $this->assertCount(6, $result['fixed']);
        foreach ([$type => $working, $type . '__published' => $snapshot] as $table => $before) {
            $after = $this->raw($type, $table);
            $intro = is_string($after['intro']) ? json_decode($after['intro'], true) : $after['intro'];
            $this->assertSame(self::TIDY, $after['body'], $table);
            $this->assertSame(['en' => self::TIDY, 'de' => ''], $intro, $table);
            $this->assertSame($before['_version'] ?? null, $after['_version'] ?? null, $table . ': version');
            $this->assertSame($before['_published_version'] ?? null, $after['_published_version'] ?? null, $table . ': published version');
            $this->assertSame($before[ChangeDates::FIELD] ?? null, $after[ChangeDates::FIELD] ?? null, $table . ': change date');
        }
        $this->assertSame(['a1' => PublishState::Published], $this->publisher()->states($type));
        $this->assertSame(PublishState::Published, $this->publisher()->state($this->stored($type, 'a1')));
        $this->assertSame([], $this->publisher()->changes($this->stored($type, 'a1')));
        $this->assertEquals($revisions, $this->publisher()->revisions($type, 'a1'), 'revisions untouched');
        $this->assertSame([], $this->check()->find($type));
    }

    public function test_a_draft_save_of_untidy_published_text_stays_published(): void
    {
        $this->publishedWithLeftovers('article');
        $stored = $this->stored('article', 'a1');

        $this->publisher()->saveDraft($stored, (int) $stored->get('_version'));

        $this->assertSame(self::TIDY, $this->raw('article', 'article')['body'], 'the save tidied the working copy');
        $this->assertSame(self::LEFT, $this->raw('article', 'article__published')['body'], 'the published copy is as it was');
        $this->assertSame(PublishState::Published, $this->publisher()->state($this->stored('article', 'a1')));
        $this->assertSame(['a1' => PublishState::Published], $this->publisher()->states('article'));
    }
}
