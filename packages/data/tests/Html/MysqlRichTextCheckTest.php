<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Html;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Preflow\Data\ChangeDates;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\MysqlDriver;
use Preflow\Data\Html\RichTextCheck;
use Preflow\Data\Locales;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Testing\MysqlTestDatabase;

/** RichTextCheck (0.102.2) on MySQL/MariaDB: a translatable value as JSON text, the fix's text condition, the change date kept. */
#[Group('mysql')]
final class MysqlRichTextCheckTest extends TestCase
{
    private \PDO $pdo;

    private DataManager $dm;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->pdo = MysqlTestDatabase::pdo();
        MysqlTestDatabase::dropAllTables($this->pdo);
        $this->dm = new DataManager(['mysql' => new MysqlDriver($this->pdo)], 'mysql');
        (new RecordTableSync($this->dm))->sync(self::post());
        $this->dir = sys_get_temp_dir() . '/preflow_rt_check_mysql_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            MysqlTestDatabase::dropAllTables($this->pdo);
        }
        if ($this->dir === '') {
            return;
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    private static function post(): TypeDefinition
    {
        return new TypeDefinition('post', 'posts', 'mysql', [
            'title' => new TypeFieldDefinition('title'),
            'body' => new TypeFieldDefinition('body', 'richtext', translatable: true),
            'intro' => new TypeFieldDefinition('intro', 'richtext'),
        ], locales: new Locales(['en', 'de'], 'en'));
    }

    public function test_it_finds_and_fixes_on_mysql(): void
    {
        $this->dm->driver('mysql')->save('posts', 'p1', ['uuid' => 'p1', 'title' => 'T',
            'body' => json_encode(['en' => '<p>Fine</p>', 'de' => '<div><br>Grüsse &amp; mehr<br><br></div>']),
            'intro' => '<p>Intro</p><p><br></p>', ChangeDates::FIELD => '2026-01-01T10:00:00+00:00']);
        $check = new RichTextCheck($this->dm, static fn (): array => [self::post()]);

        $this->assertSame([
            'post p1: body [de] — leading empty line, div paragraphs',
            'post p1: intro — trailing empty line',
        ], $check->lines());

        $result = $check->fix($this->dir);

        $this->assertIsString($result['backup']);
        $this->assertCount(2, $result['fixed']);
        $this->assertSame([], $result['left']);
        $row = $this->dm->driver('mysql')->findOne('posts', 'p1') ?? [];
        $this->assertSame(['en' => '<p>Fine</p>', 'de' => '<p>Grüsse &amp; mehr</p>'], json_decode((string) $row['body'], true));
        $this->assertSame('<p>Intro</p>', $row['intro']);
        $this->assertSame('2026-01-01T10:00:00+00:00', $row[ChangeDates::FIELD]);
        $this->assertSame([], $check->find());
        $this->assertSame('<p>Intro</p><p><br></p>', json_decode((string) file_get_contents($result['backup']), true)['rows'][0]['row']['intro'], 'the backup holds the row as it was');
    }
}
