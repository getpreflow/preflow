<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Values;

use PHPUnit\Framework\TestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;
use Preflow\Data\Driver\SqliteDriver;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Html\SymfonyHtmlCleaner;
use Preflow\Data\Locales;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\Core\RichTextValue;

/**
 * Every rich text write tidies what an editor left (0.102.2, Html\RichTextTidy): empty lines at
 * the start and end, <div> paragraphs. The output path (toOutput()) does not: stored text renders
 * as stored until it is saved again or `preflow richtext:check --fix` rewrites it.
 */
final class RichTextTidyOnWriteTest extends TestCase
{
    private const string LEFTOVERS = '<div><br />Eins.<br /><br /></div><div>Zwei &amp; drei.<br /><br /></div><p><br /></p>';

    private const string TIDY = '<p>Eins.</p><p>Zwei &amp; drei.</p>';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_tidy_write_' . bin2hex(random_bytes(4));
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

    private static function page(): TypeDefinition
    {
        return new TypeDefinition('page', 'pages', 'default', [
            'title' => new TypeFieldDefinition('title'),
            'body' => new TypeFieldDefinition('body', 'richtext'),
            'intro' => new TypeFieldDefinition('intro', 'richtext', translatable: true),
        ], locales: new Locales(['en', 'de'], 'en'));
    }

    /** @return array<string, DataManager> */
    private function managers(): array
    {
        $pdo = new \PDO('sqlite:' . $this->dir . '/db.sqlite');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $sqlite = new DataManager(['default' => new SqliteDriver($pdo)], 'default');
        (new RecordTableSync($sqlite))->sync(self::page());

        return ['json' => new DataManager(['default' => new JsonFileDriver($this->dir . '/data')], 'default'), 'sqlite' => $sqlite];
    }

    public function test_save_type_tidies_every_locale_on_every_storage(): void
    {
        foreach ($this->managers() as $name => $dm) {
            $dm->saveType(DynamicRecord::fromArray(self::page(), ['uuid' => 'a', 'title' => '<div><br></div>', 'body' => self::LEFTOVERS, 'intro' => ['en' => self::LEFTOVERS, 'de' => '<p><br></p>']]), false);

            $row = $dm->driver('default')->findOne('pages', 'a') ?? [];
            $intro = is_string($row['intro']) ? json_decode($row['intro'], true) : $row['intro'];
            $this->assertSame(self::TIDY, $row['body'], $name);
            $this->assertSame(['en' => self::TIDY, 'de' => ''], $intro, $name . ': each locale');
            $this->assertSame('<div><br></div>', $row['title'], $name . ': a string field is no rich text');
        }
    }

    public function test_a_tidy_value_is_stored_as_the_cleaner_writes_it_and_saving_again_keeps_its_bytes(): void
    {
        $value = new RichTextValue(static fn () => SymfonyHtmlCleaner::standard());
        $field = new TypeFieldDefinition('body', 'richtext');

        $stored = $value->toStored('<div>Zeile<br>zwei &#39;drei&#39;<br><br></div>', $field);

        $this->assertSame('<p>Zeile<br />zwei &#039;drei&#039;</p>', $stored, 'tidied, then cleaned: the cleaner\'s form');
        $this->assertSame($stored, $value->toStored($stored, $field));
        $this->assertSame($stored, $value->clean($stored, $field));
    }

    public function test_clean_tidies_and_output_does_not(): void
    {
        $value = new RichTextValue(static fn () => SymfonyHtmlCleaner::standard());
        $field = new TypeFieldDefinition('body', 'richtext');

        $this->assertSame(['en' => '<p>Text</p>'], $value->clean(['en' => '<p><br />Text</p>'], $field));
        $this->assertSame('<p><br />Text</p>', $value->toOutput('<p><br />Text</p>', $field), 'rendering shows what is stored');
    }
}
