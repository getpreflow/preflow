<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Capabilities;

use PHPUnit\Framework\TestCase;
use Preflow\Core\Debug\DebugCollector;
use Preflow\Data\Driver\SqliteDriver;
use Preflow\Data\QuietQueries;

/** QuietQueries: the PDO drivers stop logging queries to the debug collector for the closure only. */
final class QuietQueriesTest extends TestCase
{
    private DebugCollector $collector;
    private SqliteDriver $driver;

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (v TEXT)');
        $this->collector = new DebugCollector();
        $this->driver = new SqliteDriver($pdo, $this->collector);
    }

    /** @return list<string> */
    private function logged(): array
    {
        return array_map(static fn (array $q): string => json_encode($q['bindings'], JSON_THROW_ON_ERROR), $this->collector->getQueries());
    }

    public function test_queries_in_the_closure_are_not_logged_and_logging_resumes(): void
    {
        $this->assertInstanceOf(QuietQueries::class, $this->driver);
        $this->driver->execute('INSERT INTO t (v) VALUES (?)', ['before']);

        $result = $this->driver->quietly(function (): array {
            $this->driver->execute('INSERT INTO t (v) VALUES (?)', ['secret-write']);

            return $this->driver->rawQuery('SELECT v FROM t WHERE v = ?', ['secret-read']);
        });

        $this->assertSame([], $result);
        $this->driver->rawQuery('SELECT v FROM t WHERE v = ?', ['after']);
        $this->assertSame(['["before"]', '["after"]'], $this->logged());
    }

    public function test_logging_resumes_after_an_exception_and_nesting_keeps_it_off(): void
    {
        try {
            $this->driver->quietly(function (): void {
                $this->driver->quietly(fn () => $this->driver->rawQuery('SELECT ? AS x', ['inner']));
                $this->driver->rawQuery('SELECT ? AS x', ['outer']);
                throw new \RuntimeException('boom');
            });
            $this->fail('the exception passes through');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->driver->rawQuery('SELECT ? AS x', ['after']);

        $this->assertSame(['["after"]'], $this->logged());
    }
}
