<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Preflow\Testing\MysqlTestDatabase;

#[Group('mysql')]
final class MysqlTestDatabaseTest extends TestCase
{
    public function test_pdo_connects_with_strict_session_mode(): void
    {
        $mode = (string) MysqlTestDatabase::pdo()->query('SELECT @@SESSION.sql_mode')->fetchColumn();

        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode);
        $this->assertStringNotContainsString('ANSI_QUOTES', $mode);
    }

    public function test_drop_all_tables_empties_the_database(): void
    {
        $pdo = MysqlTestDatabase::pdo();
        $pdo->exec('CREATE TABLE t_a (id INT PRIMARY KEY)');
        $pdo->exec('CREATE TABLE t_b (id INT PRIMARY KEY)');

        MysqlTestDatabase::dropAllTables($pdo);

        $count = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function test_found_rows_counts_matched_rows(): void
    {
        $pdo = MysqlTestDatabase::pdo();
        MysqlTestDatabase::dropAllTables($pdo);
        $pdo->exec('CREATE TABLE t_f (id INT PRIMARY KEY, v INT)');
        $pdo->exec('INSERT INTO t_f VALUES (1, 5)');

        $stmt = $pdo->prepare('UPDATE t_f SET v = 5 WHERE id = 1');
        $stmt->execute();

        $this->assertSame(1, $stmt->rowCount());
        MysqlTestDatabase::dropAllTables($pdo);
    }

    /** "^0.93.0 || @dev" matches any version (@dev is anything): only "conflict" keeps out a data release without what the testing package relies on (MysqlTestDatabase's API since 0.25; since 0.77 the storage driver contract's conditional updates and Unicode matching; since 0.78 its capability interfaces; since 0.79 InsertsNew, SelectsColumns and SelectsSubqueries; since 0.84 ChangeDates, ChangeDateBackfill and WriteTimes; since 0.89 the conditional writes updateWhen() and deleteWhen() and Condition, which the storage driver contract runs; since 0.90 the number rule and the overflow refusal of Add and of counters, which it checks; since 0.93 the rich text it expects cleaned before the driver; since 0.95 the search text field _search, which the contract searches). */
    public function test_composer_conflicts_with_data_before_its_api(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

        // The full conflict list is pinned in ComposerConstraintsTest.
        $this->assertSame('<0.95.0', $composer['conflict']['preflow/data'] ?? null);
    }
}
