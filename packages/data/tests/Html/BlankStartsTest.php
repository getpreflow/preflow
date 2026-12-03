<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\Html\BlankStarts;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\ListsRichText;

/**
 * Rich text that starts with an empty paragraph (0.102.1, report only): Folio's rich text editor
 * read a stored <p> as "<div><br>…" through 0.102.0 and saved it so. BlankStarts lists every such
 * value, per type, record, field, locale and path inside the field (a value that holds rich text of
 * its own says where: ListsRichText), and never writes.
 */
final class BlankStartsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_blank_starts_' . bin2hex(random_bytes(4));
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

    /** @return iterable<string, array{string, bool}> */
    public static function starts(): iterable
    {
        yield 'div and a break' => ['<div><br>Text<br><br></div>', true];
        yield 'p and a break' => ['<p><br>Text</p>', true];
        yield 'p and a self-closed break, whitespace before' => ["  \n<p><br />Text</p>", true];
        yield 'an empty paragraph of a no-break space' => ['<p>&nbsp;</p><p>Text</p>', true];
        yield 'the no-break space as a character' => ["<p>\u{a0}</p><p>Text</p>", true];
        yield 'an empty paragraph' => ['<p></p><p>Text</p>', true];
        yield 'a paragraph with attributes' => ['<p class="lead"><br>Text</p>', true];
        yield 'text first' => ['<p>Text</p>', false];
        yield 'a break later' => ['<p>Text<br>more</p>', false];
        yield 'a heading' => ['<h1>Title</h1><p><br></p>', false];
        yield 'plain text' => ['Text', false];
        yield 'empty' => ['', false];
        yield 'a pre' => ['<pre><br></pre>', false];
    }

    #[DataProvider('starts')]
    public function test_what_counts_as_a_blank_start(string $html, bool $blank): void
    {
        $this->assertSame($blank, BlankStarts::startsBlank($html));
    }

    private function dm(): DataManager
    {
        $dm = new DataManager(['default' => new JsonFileDriver($this->dir . '/data')], 'default');
        // A value that holds rich text of its own (as blocks do): the paths it gives are reported.
        $dm->fieldKinds()->value('cards', new class implements FieldValue, ListsRichText {
            public function toStored(mixed $input, TypeFieldDefinition $field): mixed { return $input; }
            public function toOutput(mixed $stored, TypeFieldDefinition $field): mixed { return $stored; }
            public function shape(TypeFieldDefinition $field): string { return 'cards'; }
            public function richTexts(mixed $stored, TypeFieldDefinition $field): array
            {
                $out = [];
                foreach (is_array($stored) ? $stored : [] as $i => $card) {
                    $out[] = ['path' => $i . '.body', 'locale' => null, 'html' => (string) ($card['body'] ?? '')];
                }

                return $out;
            }
        });

        return $dm;
    }

    private static function type(): TypeDefinition
    {
        return new TypeDefinition('post', 'posts', 'default', [
            'title' => new TypeFieldDefinition('title'),
            'body' => new TypeFieldDefinition('body', 'richtext', translatable: true),
            'intro' => new TypeFieldDefinition('intro', 'richtext'),
            'cards' => new TypeFieldDefinition('cards', 'cards'),
            'note' => new TypeFieldDefinition('note', 'text'),
        ]);
    }

    public function test_it_lists_each_blank_start_by_record_field_locale_and_path_and_writes_nothing(): void
    {
        $dm = $this->dm();
        $driver = $dm->driver('default');
        $driver->save('posts', 'p1', ['uuid' => 'p1', 'title' => 'One',
            'body' => ['en' => '<p>Fine</p>', 'de' => '<div><br>Kaputt<br><br></div>'],
            'intro' => '<p><br>Intro</p>',
            'cards' => [['body' => '<p>ok</p>'], ['body' => '<p>&nbsp;</p><p>x</p>']],
            'note' => '<p><br>a text field is no rich text</p>',
        ]);
        $driver->save('posts', 'p2', ['uuid' => 'p2', 'title' => 'Two', 'body' => ['en' => '<p>Fine</p>'], 'intro' => '<p>Fine</p>']);
        $before = $this->files();

        $report = new BlankStarts($dm, static fn (): array => [self::type()]);
        $found = $report->find();

        $this->assertSame([
            ['type' => 'post', 'table' => 'posts', 'id' => 'p1', 'field' => 'body', 'locale' => 'de', 'path' => ''],
            ['type' => 'post', 'table' => 'posts', 'id' => 'p1', 'field' => 'intro', 'locale' => null, 'path' => ''],
            ['type' => 'post', 'table' => 'posts', 'id' => 'p1', 'field' => 'cards', 'locale' => null, 'path' => '1.body'],
        ], array_map(static fn (array $hit): array => array_diff_key($hit, ['start' => true]), $found));
        $this->assertSame('<div><br>Kaputt<br><br></div>', $found[0]['start'], 'the start of the value, to recognise it');
        $this->assertSame([
            'post p1: body [de]',
            'post p1: intro',
            'post p1: cards › 1.body',
        ], $report->lines());
        $this->assertSame($before, $this->files(), 'read only');
    }

    public function test_a_type_key_narrows_it_and_an_unknown_one_is_refused(): void
    {
        $dm = $this->dm();
        $dm->driver('default')->save('posts', 'p1', ['uuid' => 'p1', 'intro' => '<p><br>x</p>']);
        $other = new TypeDefinition('page', 'pages', 'default', ['text' => new TypeFieldDefinition('text', 'richtext')]);
        $dm->driver('default')->save('pages', 'a', ['uuid' => 'a', 'text' => '<p><br>y</p>']);
        $report = new BlankStarts($dm, static fn (): array => [self::type(), $other]);

        $this->assertSame(['page a: text'], $report->lines('page'));
        $this->assertCount(2, $report->find());
        $this->expectException(\InvalidArgumentException::class);
        $report->find('nope');
    }

    public function test_a_further_table_of_a_type_is_named(): void
    {
        $dm = $this->dm();
        $published = new TypeDefinition('post', 'posts__published', 'default', ['intro' => new TypeFieldDefinition('intro', 'richtext')]);
        $dm->driver('default')->save('posts__published', 'p1', ['uuid' => 'p1', 'intro' => '<div><br>x</div>']);

        $this->assertSame(['post (posts__published) p1: intro'], (new BlankStarts($dm, static fn (): array => [self::type(), $published]))->lines());
    }

    /** @return array<string, string> */
    private function files(): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $out[$f->getPathname()] = md5_file($f->getPathname()) . '@' . $f->getMTime();
        }
        ksort($out);

        return $out;
    }
}
