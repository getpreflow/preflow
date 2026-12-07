<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Data\ChangeDates;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\Driver\SqliteDriver;
use Preflow\Data\Html\RichTextCheck;
use Preflow\Data\Html\RichTextTidy;
use Preflow\Data\Locales;
use Preflow\Data\Observe\DataObserver;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\ListsRichText;

/**
 * `preflow richtext:check` (0.102.2): every stored rich text value RichTextTidy would change, with
 * why, per type, table, record, field, path and language; with fix(), those values written again
 * through the data layer (which tidies them) after a backup of the rows, on every storage, without
 * moving a record's version or change date.
 */
final class RichTextCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_rt_check_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/data', 0755, true);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    /** @return array<string, array{string}> */
    public static function storages(): array
    {
        return ['JSON' => ['json'], 'SQLite' => ['sqlite']];
    }

    private static function post(string $table = 'posts'): TypeDefinition
    {
        return new TypeDefinition('post', $table, 'default', [
            'title' => new TypeFieldDefinition('title'),
            'body' => new TypeFieldDefinition('body', 'richtext', translatable: true),
            'intro' => new TypeFieldDefinition('intro', 'richtext'),
            '_version' => new TypeFieldDefinition('_version', 'number'),
        ], locales: new Locales(['en', 'de'], 'en'));
    }

    private function dm(string $storage): DataManager
    {
        if ($storage === 'json') {
            return new DataManager(['default' => new JsonFileDriver($this->dir . '/data')], 'default');
        }
        $pdo = new \PDO('sqlite:' . $this->dir . '/db.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $dm = new DataManager(['default' => new SqliteDriver($pdo)], 'default');
        foreach ([self::post(), self::post('posts__published')] as $def) {
            (new RecordTableSync($dm))->sync($def);
        }

        return $dm;
    }

    /** Rows as an editor left them, written straight to the driver (as stored before 0.102.2). */
    private static function seed(DataManager $dm): void
    {
        $driver = $dm->driver('default');
        $at = [ChangeDates::FIELD => '2026-01-01T10:00:00+00:00'];
        $driver->save('posts', 'p1', ['uuid' => 'p1', 'title' => '<div><br></div>', '_version' => 4,
            'body' => self::encoded($dm, ['en' => '<p>Fine</p>', 'de' => '<div><br>Kaputt<br><br></div>']),
            'intro' => '<p>Intro &amp; mehr</p><p><br></p>'] + $at);
        $driver->save('posts', 'p2', ['uuid' => 'p2', 'title' => 'Two', '_version' => 1, 'body' => self::encoded($dm, ['en' => '<p>Fine</p>']), 'intro' => '<p>Fine</p>'] + $at);
        $driver->save('posts__published', 'p1', ['uuid' => 'p1', 'title' => '<div><br></div>', '_version' => 4,
            'body' => self::encoded($dm, ['en' => '<p>Fine</p>', 'de' => '<div><br>Kaputt<br><br></div>']),
            'intro' => '<p>Intro &amp; mehr</p><p><br></p>'] + $at);
    }

    /** @param array<string, string> $map */
    private static function encoded(DataManager $dm, array $map): mixed
    {
        return $dm->driver('default') instanceof SqliteDriver ? json_encode($map) : $map;
    }

    private function check(DataManager $dm): RichTextCheck
    {
        return new RichTextCheck($dm, static fn (): array => [self::post(), self::post('posts__published')]);
    }

    /** @return array<string, mixed> */
    private static function row(DataManager $dm, string $table, string $id): array
    {
        return $dm->driver('default')->findOne($table, $id) ?? [];
    }

    #[DataProvider('storages')]
    public function test_it_lists_each_value_with_why_and_writes_nothing(string $storage): void
    {
        $dm = $this->dm($storage);
        self::seed($dm);
        $before = [self::row($dm, 'posts', 'p1'), self::row($dm, 'posts__published', 'p1')];

        $check = $this->check($dm);

        $this->assertSame([
            ['type' => 'post', 'table' => 'posts', 'id' => 'p1', 'field' => 'body', 'locale' => 'de', 'path' => '', 'reasons' => [RichTextTidy::LEADING, RichTextTidy::DIV_PARAGRAPHS]],
            ['type' => 'post', 'table' => 'posts', 'id' => 'p1', 'field' => 'intro', 'locale' => null, 'path' => '', 'reasons' => [RichTextTidy::TRAILING]],
            ['type' => 'post', 'table' => 'posts__published', 'id' => 'p1', 'field' => 'body', 'locale' => 'de', 'path' => '', 'reasons' => [RichTextTidy::LEADING, RichTextTidy::DIV_PARAGRAPHS]],
            ['type' => 'post', 'table' => 'posts__published', 'id' => 'p1', 'field' => 'intro', 'locale' => null, 'path' => '', 'reasons' => [RichTextTidy::TRAILING]],
        ], $check->find());
        $this->assertSame([
            'post p1: body [de] — leading empty line, div paragraphs',
            'post p1: intro — trailing empty line',
            'post (posts__published) p1: body [de] — leading empty line, div paragraphs',
            'post (posts__published) p1: intro — trailing empty line',
        ], $check->lines());
        $this->assertSame($before, [self::row($dm, 'posts', 'p1'), self::row($dm, 'posts__published', 'p1')], 'read only');
        $this->assertDirectoryDoesNotExist($this->dir . '/backups');
    }

    #[DataProvider('storages')]
    public function test_fix_backs_up_the_rows_then_tidies_both_copies_keeping_version_and_change_date(string $storage): void
    {
        $dm = $this->dm($storage);
        self::seed($dm);
        $before = ['posts' => self::row($dm, 'posts', 'p1'), 'posts__published' => self::row($dm, 'posts__published', 'p1')];
        $untouched = self::row($dm, 'posts', 'p2');

        $told = [];
        $result = $this->check($dm)->fix($this->dir . '/backups', null, function (string $path) use (&$told, $dm): void {
            $told[] = $path;
            $this->assertNotSame('<p>Intro &amp; mehr</p>', self::row($dm, 'posts', 'p1')['intro'], 'told before any write');
        });

        $this->assertIsString($result['backup']);
        $this->assertSame([$result['backup']], $told, 'the backup path is given as soon as it is written');
        $this->assertNull($result['error']);
        $this->assertStringStartsWith($this->dir . '/backups/richtext-check-', $result['backup']);
        $backup = json_decode((string) file_get_contents($result['backup']), true);
        $this->assertSame([
            ['storage' => 'default', 'table' => 'posts', 'type' => 'post', 'id' => 'p1', 'fields' => ['body', 'intro'], 'row' => $before['posts']],
            ['storage' => 'default', 'table' => 'posts__published', 'type' => 'post', 'id' => 'p1', 'fields' => ['body', 'intro'], 'row' => $before['posts__published']],
        ], $backup['rows'], 'each changed row, whole and as stored');
        $this->assertCount(4, $result['fixed']);
        $this->assertSame([], $result['left']);

        foreach (['posts', 'posts__published'] as $table) {
            $row = self::row($dm, $table, 'p1');
            $body = is_string($row['body']) ? json_decode($row['body'], true) : $row['body'];
            $this->assertSame(['en' => '<p>Fine</p>', 'de' => '<p>Kaputt</p>'], $body, $table);
            $this->assertSame('<p>Intro &amp; mehr</p>', $row['intro'], $table);
            $this->assertSame('<div><br></div>', $row['title'], $table . ': no rich text, not touched');
            $this->assertSame(4, (int) $row['_version'], $table . ': the version stays');
            $this->assertSame('2026-01-01T10:00:00+00:00', $row[ChangeDates::FIELD] ?? null, $table . ': the change date stays');
        }
        $this->assertSame($untouched, self::row($dm, 'posts', 'p2'), 'a clean record is not written');
        $this->assertSame([], $this->check($dm)->find(), 'nothing left');
    }

    #[DataProvider('storages')]
    public function test_fix_without_findings_writes_nothing_and_no_backup(string $storage): void
    {
        $dm = $this->dm($storage);
        $dm->driver('default')->save('posts', 'p2', ['uuid' => 'p2', 'intro' => '<p>Fine</p>']);

        $result = $this->check($dm)->fix($this->dir . '/backups');

        $this->assertSame(['backup' => null, 'fixed' => [], 'left' => [], 'error' => null], $result);
        $this->assertDirectoryDoesNotExist($this->dir . '/backups');
    }

    public function test_backup_is_readable_by_the_owner_only(): void
    {
        $this->skipOnWindows();
        $old = umask(022);
        try {
            $dm = $this->dm('json');
            self::seed($dm);
            $result = $this->check($dm)->fix($this->dir . '/backups');
        } finally {
            umask($old);
        }

        $this->assertSame(0600, fileperms((string) $result['backup']) & 0777);
        $this->assertSame(0700, fileperms($this->dir . '/backups') & 0777);
    }

    public function test_an_existing_backup_folder_keeps_its_mode(): void
    {
        $this->skipOnWindows();
        mkdir($this->dir . '/backups', 0755);
        chmod($this->dir . '/backups', 0755);
        $dm = $this->dm('json');
        self::seed($dm);

        $this->check($dm)->fix($this->dir . '/backups');

        $this->assertSame(0755, fileperms($this->dir . '/backups') & 0777);
    }

    private function skipOnWindows(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('File modes do not apply on Windows.');
        }
    }

    public function test_fix_reports_each_write_so_cached_pages_are_renewed(): void
    {
        $dm = $this->dm('json');
        self::seed($dm);
        $observer = new class implements DataObserver {
            /** @var list<string> */
            public array $wrote = [];
            public function read(string $storage, string $type, ?string $id): void {}
            public function wrote(string $storage, string $type, ?string $id): void { $this->wrote[] = $type . '/' . $id; }
            public function rawRead(string $storage, string $sql): void {}
            public function rawWrote(string $storage, string $sql): void {}
        };
        $dm->observe($observer);

        $this->check($dm)->fix($this->dir . '/backups');

        $this->assertSame(['posts/p1', 'posts__published/p1'], $observer->wrote);
    }

    public function test_a_value_the_write_path_does_not_tidy_is_left_and_named(): void
    {
        $dm = $this->dm('json');
        // Lists its rich text, but has no write step (no CleansOnWrite): a fix cannot reach it.
        $dm->fieldKinds()->value('cards', new class implements FieldValue, ListsRichText {
            public function toStored(mixed $input, TypeFieldDefinition $field): mixed { return $input; }
            public function toOutput(mixed $stored, TypeFieldDefinition $field): mixed { return $stored; }
            public function shape(TypeFieldDefinition $field): string { return 'cards'; }
            public function richTexts(mixed $stored, TypeFieldDefinition $field): array
            {
                return array_map(static fn (int $i, array $card): array => ['path' => $i . '.body', 'locale' => null, 'html' => (string) ($card['body'] ?? '')], array_keys($stored), $stored);
            }
        });
        $def = new TypeDefinition('deck', 'decks', 'default', ['cards' => new TypeFieldDefinition('cards', 'cards')]);
        $dm->driver('default')->save('decks', 'd1', ['uuid' => 'd1', 'cards' => [['body' => '<p><br>x</p>']]]);

        $result = (new RichTextCheck($dm, static fn (): array => [$def]))->fix($this->dir . '/backups');

        $this->assertSame([], $result['fixed']);
        $this->assertSame([['type' => 'deck', 'table' => 'decks', 'id' => 'd1', 'field' => 'cards', 'locale' => null, 'path' => '0.body', 'reasons' => [RichTextTidy::LEADING]]], $result['left']);
    }

    public function test_a_type_key_narrows_it_and_an_unknown_one_is_refused(): void
    {
        $dm = $this->dm('json');
        self::seed($dm);
        $page = new TypeDefinition('page', 'pages', 'default', ['text' => new TypeFieldDefinition('text', 'richtext')]);
        $dm->driver('default')->save('pages', 'a', ['uuid' => 'a', 'text' => '<p><br>y</p>']);
        $check = new RichTextCheck($dm, static fn (): array => [self::post(), $page]);

        $this->assertSame(['page a: text — leading empty line'], $check->lines('page'));
        $this->expectException(\InvalidArgumentException::class);
        $check->find('nope');
    }

    /**
     * A system key a package stores beside the fields (preflow/blocks' "_areas") gives its rich text
     * through StoredCleaning::systemKeyRichText(): checked and fixed like a field, on the types it
     * applies to, in every table of the type; its write step (systemKey()) does the tidy.
     */
    #[DataProvider('storages')]
    public function test_a_system_key_with_rich_text_is_checked_and_fixed(string $storage): void
    {
        $dm = $this->dm($storage);
        if ($dm->driver('default') instanceof SqliteDriver) {
            foreach (['posts', 'posts__published'] as $table) {
                $dm->raw("ALTER TABLE {$table} ADD COLUMN _notes TEXT");
            }
        }
        $value = \Preflow\Data\Values\Core\RichTextValue::class;
        $rich = new $value(static fn () => \Preflow\Data\Html\SymfonyHtmlCleaner::standard());
        $field = new TypeFieldDefinition('note', 'richtext');
        // "_notes": {"<name>": {"<locale>": html}}, JSON text on SQL.
        $decode = static fn (mixed $v): array => is_string($v) ? (array) json_decode($v, true) : (array) $v;
        $dm->cleaning()->systemKey('_notes', static function (mixed $v) use ($decode, $rich, $field): mixed {
            $map = array_map(static fn (array $locales): array => $rich->clean($locales, $field), $decode($v));

            return is_string($v) ? json_encode($map) : $map;
        });
        $dm->cleaning()->systemKeyRichText('_notes', static function (mixed $v) use ($decode): array {
            $pieces = [];
            foreach ($decode($v) as $name => $locales) {
                foreach ($locales as $locale => $html) {
                    $pieces[] = ['path' => (string) $name, 'locale' => (string) $locale, 'html' => $html];
                }
            }

            return $pieces;
        }, static fn (TypeDefinition $def): bool => $def->key === 'post');
        $notes = ['a' => ['en' => '<p>ok</p>', 'de' => '<div><br>Notiz<br><br></div>']];
        foreach (['posts', 'posts__published'] as $table) {
            $dm->driver('default')->save($table, 'p3', ['uuid' => 'p3', 'intro' => '<p>Fine</p>', '_notes' => $storage === 'sqlite' ? json_encode($notes) : $notes]);
        }

        $this->assertSame([
            'post p3: _notes › a [de] — leading empty line, div paragraphs',
            'post (posts__published) p3: _notes › a [de] — leading empty line, div paragraphs',
        ], $this->check($dm)->lines());

        $result = $this->check($dm)->fix($this->dir . '/backups');

        $this->assertCount(2, $result['fixed']);
        $this->assertSame([], $result['left']);
        foreach (['posts', 'posts__published'] as $table) {
            $this->assertSame(['a' => ['en' => '<p>ok</p>', 'de' => '<p>Notiz</p>']], $decode(self::row($dm, $table, 'p3')['_notes']), $table);
        }
        $this->assertSame([], $this->check($dm)->find());
    }
}
