<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

use Preflow\Data\Driver\Dialect;
use Preflow\Data\Query;
use Preflow\Data\ResultSet;
use Preflow\Data\RunsSql;

/**
 * A storage that runs $then once, right after the first query whose SQL contains $after has
 * answered: another process acting between two of the store's statements (finalise() between a
 * list's read of the open days and its totals read).
 */
final class RacingStorage implements RunsSql
{
    private bool $done = false;

    public function __construct(
        private readonly RunsSql $db,
        private readonly string $after,
        private readonly \Closure $then,
    ) {}

    public function rawQuery(string $sql, array $bindings = []): array
    {
        $rows = $this->db->rawQuery($sql, $bindings);
        if (!$this->done && str_contains($sql, $this->after)) {
            $this->done = true;
            ($this->then)();
        }

        return $rows;
    }

    public function execute(string $sql, array $bindings = []): int
    {
        return $this->db->execute($sql, $bindings);
    }

    public function dialect(): Dialect
    {
        return $this->db->dialect();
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
