<?php

declare(strict_types=1);

namespace Preflow\Data\Search;

use Preflow\Data\Condition;
use Preflow\Data\DataManager;
use Preflow\Data\Query;
use Preflow\Data\TypeDefinition;

/**
 * The search texts of records written before their type kept one (SearchTexts, 0.95): a type
 * switched on ("searchValues": true, or a field "searchable": true) finds its existing records by
 * their structured values only once `preflow search:rebuild [type]` (run()) has written theirs.
 * Every save keeps a record's text up to date by itself; run it again after a change of what
 * counts (a field switched on or off).
 *
 * run() reads the records of each type that applies (working copies and their published copies:
 * every table the $types give, each once) CHUNK at a time in the order of their ids and writes the
 * search text of each whose stored one differs, and only that key: a conditional write
 * (DataManager::updateWhen(), while the stored text is still the one read, so a save in between
 * wins), which moves no change date, version or revision. missing() names the types with records
 * that have no search text yet, as `preflow db:check` and `migrate` print it.
 *
 * The types: every type of the registry and every record table the packages register
 * (RecordTables: publishing's published copies), as the application gives them.
 *
 * @since 0.95.0
 */
final class SearchRebuild
{
    /** How many records are read and written at a time. */
    public const int CHUNK = 200;

    /**
     * @param \Closure(): list<TypeDefinition> $types the types whose records may keep a search text
     * @param int $chunk how many records are read and written at a time
     */
    public function __construct(
        private readonly DataManager $dm,
        private readonly \Closure $types,
        private readonly int $chunk = self::CHUNK,
    ) {
        if ($chunk < 1) {
            throw new \InvalidArgumentException('A search rebuild batch holds at least one record.');
        }
    }

    /**
     * Writes the search text of every record of the types that apply ($type: of that type key
     * only, its published copies included), one line per table: "post: 132 records" (the records
     * given a new text; "post (posts__published): …" for a further table of the key), or a
     * warning for a table without the column yet.
     *
     * @return list<string>
     * @throws \InvalidArgumentException $type names no type that keeps a search text
     */
    public function run(?string $type = null): array
    {
        $tables = $this->tables();
        if ($type !== null) {
            $tables = array_values(array_filter($tables, static fn (array $table): bool => $table[0]->key === $type));
            if ($tables === []) {
                $keys = array_values(array_unique(array_map(static fn (array $table): string => $table[0]->key, $this->tables())));
                throw new \InvalidArgumentException("No type \"{$type}\" keeps a search text; the types that do: "
                    . ($keys === [] ? 'none' : implode(', ', $keys)) . '. Switch it on with "searchValues": true in its model file.');
            }
        }
        $lines = [];
        foreach ($tables as [$def, $label]) {
            if (!$this->dm->hasTable($def)) {
                continue; // no table, no records
            }
            if (!$this->dm->hasColumn($def, SearchTexts::FIELD)) {
                $lines[] = "warning: {$label}: its table {$def->table} has no " . SearchTexts::FIELD . ' column yet; run `preflow migrate` first';
                continue;
            }
            $written = $this->rebuild($def);
            $lines[] = "{$label}: {$written} " . ($written === 1 ? 'record' : 'records');
        }

        return $lines;
    }

    /**
     * The tables of the types that apply whose records have no search text yet (never written:
     * a record without words holds an empty one), one line each, for `db:check` and `migrate`.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $lines = [];
        foreach ($this->tables() as [$def, $label]) {
            if (!$this->dm->hasTable($def) || !$this->dm->hasColumn($def, SearchTexts::FIELD)) {
                continue; // migrate adds the column (and says so)
            }
            $count = $this->dm->driver($def->storage)->findMany($def->table, (new Query())->where(SearchTexts::FIELD, null)->limit(1))->total();
            if ($count > 0) {
                $lines[] = "{$label}: {$count} " . ($count === 1 ? 'record has' : 'records have') . " no search text yet; run `preflow search:rebuild {$def->key}`";
            }
        }

        return $lines;
    }

    /**
     * Each table of a type that applies, once, with its label: the type key for the first table
     * of a key, "key (table)" for a further one (a published copy).
     *
     * @return list<array{0: TypeDefinition, 1: string}>
     */
    private function tables(): array
    {
        $search = $this->dm->searchTexts();
        $tables = [];
        $seen = [];
        $keys = [];
        foreach (($this->types)() as $def) {
            $place = $def->storage . '|' . $def->table;
            if (isset($seen[$place]) || !$search->applies($def)) {
                continue;
            }
            $seen[$place] = true;
            $tables[] = [$def, isset($keys[$def->key]) ? "{$def->key} ({$def->table})" : $def->key];
            $keys[$def->key] = true;
        }

        return $tables;
    }

    /** The records of $def given a search text that differs from their stored one: how many. */
    private function rebuild(TypeDefinition $def): int
    {
        $driver = $this->dm->driver($def->storage);
        $search = $this->dm->searchTexts();
        $written = 0;
        $after = null;
        while (true) {
            $query = (new Query())->orderBy($def->idField)->limit($this->chunk);
            if ($after !== null) {
                $query->where($def->idField, '>', $after);
            }
            $rows = $driver->findMany($def->table, $query)->items();
            if ($rows === []) {
                break;
            }
            $after = $rows[count($rows) - 1][$def->idField] ?? null;
            foreach ($rows as $row) {
                $id = $row[$def->idField] ?? null;
                if ((!is_string($id) || $id === '') && !is_int($id)) {
                    continue;
                }
                $text = $search->of($def, $row);
                $stored = $row[SearchTexts::FIELD] ?? null;
                if ($text === null || $text === $stored) {
                    continue;
                }
                $unchanged = $stored === null || $stored === ''
                    ? Condition::isEmpty(SearchTexts::FIELD)
                    : Condition::where(SearchTexts::FIELD, '=', $stored);
                if ($this->dm->updateWhen($def, $id, $unchanged, [SearchTexts::FIELD => $text])) {
                    $written++;
                }
            }
            if ($after === null || count($rows) < $this->chunk) {
                break;
            }
        }

        return $written;
    }
}
