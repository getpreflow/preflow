<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

use Preflow\Data\Driver\Dialect;
use Preflow\Data\ExclusiveWrites;
use Preflow\Data\Query;
use Preflow\Data\ResultSet;
use Preflow\Data\RunsSql;
use Preflow\Data\Transactions;

/**
 * A storage that records every statement it runs, with the number of the transaction (or lock)
 * open around it: null when none is (the statement commits on its own).
 */
final class StatementSpy implements RunsSql, Transactions, ExclusiveWrites
{
    /** @var list<array{sql: string, transaction: ?int, bindings: int}> */
    public array $statements = [];

    /** Transactions and locks opened, nested ones not counted. */
    public int $transactions = 0;

    private ?int $open = null;

    public function __construct(private readonly RunsSql $db) {}

    public function rawQuery(string $sql, array $bindings = []): array
    {
        $this->statements[] = ['sql' => $sql, 'transaction' => $this->open ?? ($this->db instanceof Transactions && $this->db->inTransaction() ? -1 : null), 'bindings' => count($bindings)];

        return $this->db->rawQuery($sql, $bindings);
    }

    public function execute(string $sql, array $bindings = []): int
    {
        $this->statements[] = ['sql' => $sql, 'transaction' => $this->open ?? ($this->db instanceof Transactions && $this->db->inTransaction() ? -1 : null), 'bindings' => count($bindings)];

        return $this->db->execute($sql, $bindings);
    }

    public function dialect(): Dialect
    {
        return $this->db->dialect();
    }

    public function transaction(\Closure $fn): mixed
    {
        $db = $this->db;

        return $this->around(static fn (): mixed => $db instanceof Transactions ? $db->transaction($fn) : $fn());
    }

    public function inTransaction(): bool
    {
        return $this->db instanceof Transactions && $this->db->inTransaction();
    }

    public function exclusive(string $type, \Closure $fn): mixed
    {
        $db = $this->db;

        return $this->around(static fn (): mixed => $db instanceof ExclusiveWrites ? $db->exclusive($type, $fn) : $fn());
    }

    private function around(\Closure $fn): mixed
    {
        if ($this->open !== null) {
            return $fn();
        }
        $this->open = ++$this->transactions;
        try {
            return $fn();
        } finally {
            $this->open = null;
        }
    }

    public function findOne(string $type, string|int $id, string $idField = 'uuid'): ?array
    {
        return $this->db->findOne($type, $id, $idField);
    }

    public function findMany(string $type, Query $query): ResultSet
    {
        return $this->db->findMany($type, $query);
    }

    public function save(string $type, string|int $id, array $data, string $idField = 'uuid'): void
    {
        $this->db->save($type, $id, $data, $idField);
    }

    public function delete(string $type, string|int $id, string $idField = 'uuid'): void
    {
        $this->db->delete($type, $id, $idField);
    }

    public function exists(string $type, string|int $id, string $idField = 'uuid'): bool
    {
        return $this->db->exists($type, $id, $idField);
    }

    public function lastInsertId(): string|int
    {
        return $this->db->lastInsertId();
    }
}
