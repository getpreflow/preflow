<?php

declare(strict_types=1);

namespace Preflow\Data\Driver;

/**
 * A Dialect that recognises its database's "this table does not exist" error, so a caller can
 * tell "not migrated yet" from any other failure (a lost connection, a refused login) and name
 * the fix. Ask through MissingTable::of(), which also covers a dialect without it.
 *
 * An optional interface beside Dialect, so a dialect written before it keeps working unchanged
 * (MissingTable::of() falls back to the messages SQLite, MySQL and PostgreSQL give).
 *
 * @since 0.99.3
 */
interface DetectsMissingTable
{
    /** The missing table's name (without a schema or database prefix) when $e says a table does not exist; null otherwise. */
    public function missingTable(\PDOException $e): ?string;
}
