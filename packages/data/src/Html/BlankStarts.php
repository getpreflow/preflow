<?php

declare(strict_types=1);

namespace Preflow\Data\Html;

use Preflow\Data\DataManager;
use Preflow\Data\Query;
use Preflow\Data\TypeDefinition;
use Preflow\Data\Values\ListsRichText;

/**
 * Rich text that starts with an empty paragraph (0.102.1), a report for `preflow
 * richtext:blank-starts [type]`. Through 0.102.0 Folio's rich text editor read a stored <p> as
 * "<div><br>…<br><br></div>" and saved it so, which shows an empty first line. This lists every
 * value that starts so, to fix by hand (an editor deletes the empty line once); it never writes.
 *
 * find() reads the records of every table the $types give (working copies and published copies,
 * each table once) CHUNK at a time in the order of their ids. For each field whose value lists
 * its rich text (Values\ListsRichText: a rich text field, and since preflow/blocks 0.102.1 the
 * rich text inside blocks at any depth), it checks each piece, each locale of a translatable field
 * apart. startsBlank() says what counts.
 *
 * @since 0.102.1
 * @deprecated since 0.102.2, removed in 0.103: use RichTextCheck (`preflow richtext:check`), which
 *             finds blank starts with RichTextTidy::reasons() (RichTextTidy::LEADING) and more.
 */
final class BlankStarts
{
    /** How many records are read at a time. */
    public const int CHUNK = 200;

    /** How much of a value a hit keeps, to recognise it by. */
    private const int START_CHARS = 60;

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
     * Whether $html starts (after whitespace) with an empty paragraph: a <p> or <div> whose first
     * content is a line break (<div><br>…, <p><br>…) or that holds nothing but a no-break space or
     * nothing at all (<p>&nbsp;</p>, <p></p>).
     */
    public static function startsBlank(string $html): bool
    {
        return preg_match('~^\s*<(p|div)(?:\s[^>]*)?>\s*(?:<br\s*/?>|(?:&nbsp;|&#160;|&#xa0;|\x{a0})?\s*</\1\s*>)~iu', $html) === 1;
    }

    /**
     * Every rich text value that starts blank, in table and id order.
     *
     * @return list<array{type: string, table: string, id: string, field: string, locale: ?string, path: string, start: string}>
     * @throws \InvalidArgumentException $type names no type
     */
    public function find(?string $type = null): array
    {
        $hits = [];
        foreach ($this->tables($type) as $def) {
            if (!$this->dm->hasTable($def)) {
                continue;
            }
            foreach ($this->rows($def) as $row) {
                $id = $row[$def->idField] ?? null;
                if (!is_string($id) && !is_int($id)) {
                    continue;
                }
                foreach ($this->rowHits($def, $row) as $hit) {
                    $hits[] = ['type' => $def->key, 'table' => $def->table, 'id' => (string) $id] + $hit;
                }
            }
        }

        return $hits;
    }

    /**
     * find() as lines: "post p1: body [de]", "page home: sections › <uid>.body", a further table of
     * a type named with it ("post (posts__published) p1: …").
     *
     * @return list<string>
     */
    public function lines(?string $type = null): array
    {
        $first = [];
        foreach (($this->types)() as $def) {
            $first[$def->key] ??= $def->table;
        }
        $lines = [];
        foreach ($this->find($type) as $hit) {
            $label = $first[$hit['type']] === $hit['table'] ? $hit['type'] : $hit['type'] . ' (' . $hit['table'] . ')';
            $lines[] = $label . ' ' . $hit['id'] . ': ' . $hit['field']
                . ($hit['path'] !== '' ? ' › ' . $hit['path'] : '')
                . ($hit['locale'] !== null ? ' [' . $hit['locale'] . ']' : '');
        }

        return $lines;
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
     * @return list<array{field: string, locale: ?string, path: string, start: string}>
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
                    if (self::startsBlank($piece['html'])) {
                        $hits[] = [
                            'field' => (string) $name,
                            'locale' => $piece['locale'] ?? ((string) $locale !== '' ? (string) $locale : null),
                            'path' => $piece['path'],
                            'start' => mb_substr($piece['html'], 0, self::START_CHARS),
                        ];
                    }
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
