<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Driver;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Preflow\Data\Driver\MissingTable;
use Preflow\Data\Driver\MysqlDialect;
use Preflow\Testing\MysqlTestDatabase;

/** MySQL's own "table doesn't exist" error, told apart from a missing column (`composer test:mysql`). */
#[Group('mysql')]
final class MysqlMissingTableTest extends TestCase
{
    public function test_mysql_names_the_missing_table_and_nothing_else(): void
    {
        $pdo = MysqlTestDatabase::pdo();
        MysqlTestDatabase::dropAllTables($pdo);
        $pdo->exec('CREATE TABLE present (id INT)');
        $dialect = new MysqlDialect();

        $failure = static function (string $sql) use ($pdo): \PDOException {
            try {
                $pdo->query($sql);
            } catch (\PDOException $e) {
                return $e;
            }
            self::fail('the statement should fail');
        };

        $this->assertSame('user_tokens', $dialect->missingTable($failure('SELECT * FROM user_tokens')));
        $this->assertSame('user_tokens', MissingTable::of($failure('SELECT * FROM user_tokens'), $dialect));
        $this->assertNull($dialect->missingTable($failure('SELECT nope FROM present')));
    }
}
