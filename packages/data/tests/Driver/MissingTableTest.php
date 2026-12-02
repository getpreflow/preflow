<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Driver;

use PHPUnit\Framework\TestCase;
use Preflow\Data\Driver\Dialect;
use Preflow\Data\Driver\DetectsMissingTable;
use Preflow\Data\Driver\MissingTable;
use Preflow\Data\Driver\SqliteDialect;

/** "This table does not exist" told apart from every other failure, by the dialect or from the message. */
final class MissingTableTest extends TestCase
{
    private static function failure(\PDO $pdo, string $sql): \PDOException
    {
        try {
            $pdo->query($sql);
        } catch (\PDOException $e) {
            return $e;
        }
        self::fail('the statement should fail');
    }

    public function test_sqlite_names_the_missing_table_and_nothing_else(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE present (id INTEGER)');
        $dialect = new SqliteDialect();
        $this->assertInstanceOf(DetectsMissingTable::class, $dialect);

        $missing = self::failure($pdo, 'SELECT * FROM user_tokens');
        $this->assertSame('user_tokens', $dialect->missingTable($missing));
        $this->assertSame('user_tokens', MissingTable::of($missing, $dialect));
        $this->assertSame('user_tokens', MissingTable::of(self::failure($pdo, 'SELECT * FROM main.user_tokens'), $dialect));

        $other = self::failure($pdo, 'SELECT nope FROM present');
        $this->assertNull($dialect->missingTable($other));
        $this->assertNull(MissingTable::of($other, $dialect));
    }

    public function test_the_cause_is_found_behind_a_wrapping_exception(): void
    {
        $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1 no such table: analytics_meta');
        $wrapped = new \RuntimeException('Table analytics_meta does not exist; run `preflow migrate`.', 0, $pdo);

        $this->assertSame('analytics_meta', MissingTable::of($wrapped));
        $this->assertNull(MissingTable::of(new \RuntimeException('no such table: x')), 'only a database error says so');
    }

    public function test_without_the_capability_the_known_messages_answer(): void
    {
        $dialect = $this->createStub(Dialect::class);
        $cases = [
            "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'site.user_tokens' doesn't exist" => 'user_tokens',
            'SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "public.user_tokens" does not exist' => 'user_tokens',
            'SQLSTATE[HY000]: General error: 1 no such table: user_tokens' => 'user_tokens',
            'SQLSTATE[HY000] [2002] Connection refused' => null,
            "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x' in 'field list'" => null,
        ];
        foreach ($cases as $message => $table) {
            $this->assertSame($table, MissingTable::of(new \PDOException($message), $dialect), $message);
        }
    }

    public function test_a_dialect_with_the_capability_decides(): void
    {
        $dialect = $this->createStubForIntersectionOfInterfaces([Dialect::class, DetectsMissingTable::class]);
        $dialect->method('missingTable')->willReturnCallback(
            static fn (\PDOException $e): ?string => str_contains($e->getMessage(), 'Tabelle fehlt') ? 'orders' : null,
        );

        // A message the fallback does not know, and one it knows but the dialect says is no missing table.
        $this->assertSame('orders', MissingTable::of(new \PDOException('Tabelle fehlt'), $dialect));
        $this->assertNull(MissingTable::of(new \PDOException('no such table: orders'), $dialect));
    }
}
