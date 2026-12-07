<?php

declare(strict_types=1);

namespace Preflow\Data\Html;

use Preflow\Data\Condition;
use Preflow\Data\DataManager;
use Preflow\Data\Query;
use Preflow\Data\TypeDefinition;
use Preflow\Data\Values\ListsRichText;

/**
 * Stored rich text that RichTextTidy would change (0.102.2), the check behind `preflow
 * richtext:check [type] [--fix]`. Since 0.102.2 every rich text write tidies what an editor left
 * (empty lines at the start and end, <div> paragraphs); text stored before keeps it until it is
 * saved again. find() lists every such value with why; fix() writes them again.
 *
 * find() reads the records of every table the $types give (working copies and published copies,
 * each table once) CHUNK at a time in the order of their ids. For each field whose value lists its
 * rich text (Values\ListsRichText: a rich text field, the rich text inside blocks at any depth) it
 * checks each piece, each locale of a translatable field apart, with RichTextTidy::reasons().
 * System keys a package stores rich text in are checked too (StoredCleaning::systemKeyRichText():
 * preflow/blocks' "_areas", a page's areas), on the types the package names; a hit names the key
 * as its field ("page home: _areas › main.<uid>.body").
 * Tables without such a field (revisions, which keep their copies as JSON text) are never read
 * for it, and never written.
 *
 * fix() first writes a backup: one JSON file in $backupDir with each row it is about to change,
 * whole and as the storage returned it (storage, table, type, id, the fields it rewrites, the row).
 * Then, per record, it writes those fields again through the data layer
 * (DataManager::updateWhen()), whose write step tidies them as every save does: the same on JSON
 * files, SQLite and MySQL, the page cache told of each write. Only those fields are written: the
 * record's version (_version), publish keys and change date stay, so a published record whose
 * working and published copies both get the same fix still reads as published. A write is
 * conditional on the stored text being what was read (on SQL, where the value is text) and on an
 * unchanged version, where the record keeps one: a record changed in between is left. Whatever is
 * still untidy afterwards is returned as "left" (a value whose type has no write step that
 * tidies, a record changed in between).
 *
 * @since 0.102.2
 */
final class RichTextCheck
{
    /** How many records are read at a time. */
    public const int CHUNK = 200;

    /** @param \Closure(): list<TypeDefinition> $types the types (and further tables of a type) to read */
    public function __construct(
        private readonly DataManager $dm,
        private readonly \Closure $types,
        private readonly int $chunk = self::CHUNK,
    ) {
        if ($chunk < 1) {
            throw new \InvalidArgumentException('A batch holds at least one record.');
        }
    }

    /**
     * Every rich text value RichTextTidy would change, in table and id order.
     *
     * @return list<array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>}>
     * @throws \InvalidArgumentException $type names no type
     */
    public function find(?string $type = null): array
    {
        $hits = [];
        foreach ($this->untidy($type) as [, , $rowHits]) {
            array_push($hits, ...$rowHits);
        }

        return $hits;
    }

    /**
     * find() as lines: "post p1: body [de] — leading empty line, div paragraphs", a further table
     * of a type named with it ("post (posts__published) p1: …"), a place inside a value after
     * "›" ("page home: sections › <uid>.body").
     *
     * @return list<string>
     */
    public function lines(?string $type = null): array
    {
        $first = $this->firstTables();

        return array_map(fn (array $hit): string => $this->labelled($hit, $first), $this->find($type));
    }

    /**
     * One hit of find() as a line (see lines()).
     *
     * @param array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>} $hit
     */
    public function line(array $hit): string
    {
        return $this->labelled($hit, $this->firstTables());
    }

    /** @return array<string, string> type key => its first table (the working copies) */
    private function firstTables(): array
    {
        $first = [];
        foreach (($this->types)() as $def) {
            $first[$def->key] ??= $def->table;
        }

        return $first;
    }

    /**
     * @param array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>} $hit
     * @param array<string, string> $first
     */
    private function labelled(array $hit, array $first): string
    {
        $label = ($first[$hit['type']] ?? $hit['table']) === $hit['table'] ? $hit['type'] : $hit['type'] . ' (' . $hit['table'] . ')';

        return $label . ' ' . $hit['id'] . ': ' . $hit['field']
            . ($hit['path'] !== '' ? ' › ' . $hit['path'] : '')
            . ($hit['locale'] !== null ? ' [' . $hit['locale'] . ']' : '')
            . ' — ' . implode(', ', $hit['reasons']);
    }

    /**
     * Writes every value find() lists again through the data layer, which tidies it, after a
     * backup of the rows to $backupDir (created when missing). Nothing found: nothing written, no
     * backup. $backedUp hears the backup's path as soon as it is written, before any write.
     *
     * "fixed" are the hits written and tidy now, "left" those still untidy after the write, not
     * written because the record changed in between, or not reached. A write that fails stops the
     * run: "error" says why (null when none failed), what was written before stays written and is
     * in "fixed", the rest is in "left"; the backup holds every row as it was before.
     *
     * @param (\Closure(string $path): void)|null $backedUp
     * @return array{backup: ?string, fixed: list<array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>}>, left: list<array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>}>, error: ?string}
     * @throws \RuntimeException the backup cannot be written (then nothing is changed)
     * @throws \InvalidArgumentException $type names no type
     */
    public function fix(string $backupDir, ?string $type = null, ?\Closure $backedUp = null): array
    {
        $found = iterator_to_array($this->untidy($type), false);
        if ($found === []) {
            return ['backup' => null, 'fixed' => [], 'left' => [], 'error' => null];
        }
        $backup = $this->backup($backupDir, $found);
        if ($backedUp !== null) {
            $backedUp($backup);
        }

        $fixed = [];
        $left = [];
        $error = null;
        foreach ($found as [$def, $row, $hits]) {
            if ($error !== null) {
                array_push($left, ...$hits);
                continue;
            }
            try {
                $id = (string) $row[$def->idField];
                $fields = self::fieldsOf($hits);
                $written = $this->dm->updateWhen($def, $row[$def->idField], $this->unchanged($def, $row, $fields), array_intersect_key($row, array_flip($fields)));
                $now = $written ? $this->dm->driver($def->storage)->findOne($def->table, $id, $def->idField) : null;
            } catch (\Throwable $e) {
                $error = $def->table . ' ' . ($row[$def->idField] ?? '?') . ': ' . $e->getMessage();
                array_push($left, ...$hits);
                continue;
            }
            if (!$written) {
                array_push($left, ...$hits);
                continue;
            }
            $remaining = array_map(self::place(...), $now === null ? [] : $this->rowHits($def, $now));
            foreach ($hits as $hit) {
                if (in_array(self::place($hit), $remaining, true)) {
                    $left[] = $hit;
                } else {
                    $fixed[] = $hit;
                }
            }
        }

        return ['backup' => $backup, 'fixed' => $fixed, 'left' => $left, 'error' => $error];
    }

    /**
     * Each record with untidy rich text: its table's definition, the row as stored, its hits.
     *
     * @return \Generator<int, array{0: TypeDefinition, 1: array<string, mixed>, 2: list<array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>}>}>
     */
    private function untidy(?string $type): \Generator
    {
        foreach ($this->tables($type) as $def) {
            if (!$this->dm->hasTable($def) || !$this->holdsRichText($def)) {
                continue;
            }
            foreach ($this->rows($def) as $row) {
                $id = $row[$def->idField] ?? null;
                if (!is_string($id) && !is_int($id)) {
                    continue;
                }
                $hits = $this->rowHits($def, $row);
                if ($hits !== []) {
                    yield [$def, $row, $hits];
                }
            }
        }
    }

    /**
     * The condition a fix's write holds under: the text fields as read, the version as read.
     *
     * @param array<string, mixed> $row
     * @param list<string> $fields
     */
    private function unchanged(TypeDefinition $def, array $row, array $fields): Condition
    {
        $conditions = [];
        foreach ($fields as $field) {
            // Text on SQL (a translatable field or a blocks list as JSON text included); a JSON
            // file holds a map or list there, which no text comparison matches.
            if (is_string($row[$field] ?? null)) {
                $conditions[] = Condition::where($field, '=', $row[$field]);
            }
        }
        $version = $this->dm->versionFieldOf($def);
        if ($version !== null && is_numeric($row[$version] ?? null)) {
            $conditions[] = Condition::where($version, '=', (int) $row[$version]);
        }

        return Condition::all(...$conditions);
    }

    /**
     * @param list<array{0: TypeDefinition, 1: array<string, mixed>, 2: list<array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>}>}> $found
     */
    private function backup(string $dir, array $found): string
    {
        $parent = dirname($dir);
        if (!is_dir($dir) && !is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
            throw new \RuntimeException("Cannot create the backup folder {$dir}; nothing was changed.");
        }
        // A new backup folder is the owner's alone (the rows are whole records); an existing one is left as it is.
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the backup folder {$dir}; nothing was changed.");
        }
        $rows = [];
        foreach ($found as [$def, $row, $hits]) {
            $rows[] = ['storage' => $def->storage, 'table' => $def->table, 'type' => $def->key, 'id' => (string) $row[$def->idField], 'fields' => self::fieldsOf($hits), 'row' => $row];
        }
        $json = json_encode([
            'what' => 'Rich text rows before `preflow richtext:check --fix` rewrote them: each row whole, as stored.',
            'restore' => 'To undo a row, write it back with its storage driver, not through the DataManager (a write through the data layer tidies the text again): $dm->driver($storage)->save($table, $id, $row, $idField), with the id field of its type (the key of "id" in "row"). Restore only the rows you need; a record edited since loses that edit.',
            'written_at' => date(DATE_ATOM), // clock: stamp
            'rows' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $base = rtrim($dir, '/') . '/richtext-check-' . date('Ymd-His'); // clock: stamp
        $path = $base . '.json';
        for ($n = 2; file_exists($path); $n++) {
            $path = $base . '-' . $n . '.json';
        }
        $tmp = $path . '.tmp';
        // Empty file first, closed to everyone but the owner, then the content: it is never readable by others.
        if (@file_put_contents($tmp, '') !== 0 || !@chmod($tmp, 0600) || @file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write the backup {$path}; nothing was changed.");
        }

        return $path;
    }

    /**
     * @param list<array{field: string}> $hits
     * @return list<string>
     */
    private static function fieldsOf(array $hits): array
    {
        return array_values(array_unique(array_column($hits, 'field')));
    }

    /** @param array{field: string, locale: ?string, path: string} $hit */
    private static function place(array $hit): string
    {
        return $hit['field'] . '|' . ($hit['locale'] ?? '') . '|' . $hit['path'];
    }

    /**
     * Each table of the types once; with $type, that key's tables only.
     *
     * @return list<TypeDefinition>
     */
    private function tables(?string $type): array
    {
        $tables = [];
        $seen = [];
        foreach (($this->types)() as $def) {
            $place = $def->storage . '|' . $def->table;
            if (isset($seen[$place]) || ($type !== null && $def->key !== $type)) {
                continue;
            }
            $seen[$place] = true;
            $tables[] = $def;
        }
        if ($type !== null && $tables === []) {
            throw new \InvalidArgumentException("No type \"{$type}\".");
        }

        return $tables;
    }

    private function holdsRichText(TypeDefinition $def): bool
    {
        if ($this->dm->cleaning()->richTextKeys($def) !== []) {
            return true;
        }
        foreach ($def->fields as $field) {
            if ($this->dm->fieldKinds()->valueOf($field) instanceof ListsRichText) {
                return true;
            }
        }

        return false;
    }

    /** @return \Generator<array<string, mixed>> */
    private function rows(TypeDefinition $def): \Generator
    {
        $driver = $this->dm->driver($def->storage);
        $after = null;
        while (true) {
            $query = (new Query())->orderBy($def->idField)->limit($this->chunk);
            if ($after !== null) {
                $query->where($def->idField, '>', $after);
            }
            $rows = $driver->findMany($def->table, $query)->items();
            if ($rows === []) {
                return;
            }
            yield from $rows;
            $after = $rows[count($rows) - 1][$def->idField] ?? null;
            if ($after === null || count($rows) < $this->chunk) {
                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{type: string, table: string, id: string, field: string, locale: ?string, path: string, reasons: list<string>}>
     */
    private function rowHits(TypeDefinition $def, array $row): array
    {
        $hits = [];
        foreach ($def->fields as $name => $field) {
            $stored = $row[$name] ?? null;
            if ($stored === null) {
                continue;
            }
            $value = $this->dm->fieldKinds()->valueOf($field);
            if (!$value instanceof ListsRichText) {
                continue;
            }
            foreach ($field->translatable ? self::locales($stored) : ['' => $stored] as $locale => $one) {
                foreach ($value->richTexts($one, $field) as $piece) {
                    $reasons = RichTextTidy::reasons($piece['html']);
                    if ($reasons !== []) {
                        $hits[] = [
                            'type' => $def->key,
                            'table' => $def->table,
                            'id' => (string) $row[$def->idField],
                            'field' => (string) $name,
                            'locale' => $piece['locale'] ?? ((string) $locale !== '' ? (string) $locale : null),
                            'path' => $piece['path'],
                            'reasons' => $reasons,
                        ];
                    }
                }
            }
        }

        // System keys a package stores rich text in (preflow/blocks' "_areas"), as it registered them.
        foreach ($this->dm->cleaning()->richTextKeys($def) as $key => $richTexts) {
            if (($row[$key] ?? null) === null) {
                continue;
            }
            foreach ($richTexts($row[$key], $def) as $piece) {
                $reasons = RichTextTidy::reasons($piece['html']);
                if ($reasons !== []) {
                    $hits[] = [
                        'type' => $def->key,
                        'table' => $def->table,
                        'id' => (string) $row[$def->idField],
                        'field' => $key,
                        'locale' => $piece['locale'],
                        'path' => $piece['path'],
                        'reasons' => $reasons,
                    ];
                }
            }
        }

        return $hits;
    }

    /**
     * A translatable value per locale (its map, also as JSON text on SQL); anything else as one
     * value without a locale.
     *
     * @return array<string, mixed>
     */
    private static function locales(mixed $stored): array
    {
        if (is_string($stored) && str_starts_with(ltrim($stored), '{')) {
            $decoded = json_decode($stored, true);
            $stored = is_array($decoded) ? $decoded : $stored;
        }

        return is_array($stored) && $stored !== [] && !array_is_list($stored) ? $stored : ['' => $stored];
    }
}
