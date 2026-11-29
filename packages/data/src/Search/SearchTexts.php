<?php

declare(strict_types=1);

namespace Preflow\Data\Search;

use Preflow\Data\FieldKinds;
use Preflow\Data\FieldVisibility;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\HoldsSearchText;

/**
 * The search text of a record (0.95): the words of its structured values (a link's label, a
 * table's cells, the text inside blocks) in one hidden system field, FIELD ("_search"), so loose
 * search, ranked search and a full-text index find them as plain text on every storage
 * (LooseFields::text() takes the field for a type that applies). DataManager::storageValues()
 * writes it on every typed write of such a type; `preflow search:rebuild` (SearchRebuild) fills it
 * for records written before. Opt-in, per type or per field:
 *
 * - "searchValues": true on a type (#[Entity(searchValues: true)]) takes every field whose kind has
 *   a value that gives words (FieldKinds::valueOf() implements Values\HoldsSearchText), but a field
 *   that says "searchable": false and one declared "hidden": true (as LooseFields), and the words
 *   of the system keys packages register (systemKey(): preflow/blocks' "_areas");
 * - "searchable": true on such a field takes that field alone, also on a type without
 *   searchValues (and also when it is hidden).
 *
 * Text fields (FieldKinds::isText()) are no part of it: loose search looks into their own
 * columns. A field its show_when hides gives no words (FieldVisibility, on the record's values).
 * A translatable field gives the words of every locale. The text holds one piece of text per
 * line (a label, a cell), whitespace inside a piece collapsed, each piece once, at most MAX_CHARS
 * characters (cut before the word that would pass them). It is never output, described or
 * accepted by the API: it is no field of the type.
 *
 * DataManager::searchTexts() gives the manager's one.
 *
 * @since 0.95.0
 */
final class SearchTexts
{
    /** The system field that holds a record's search text (long text, never translatable). */
    public const string FIELD = '_search';

    /** The most characters a search text holds. */
    public const int MAX_CHARS = 60000;

    /** @var array<string, \Closure(mixed, TypeDefinition, array<string, mixed>): list<string>> system key => its words */
    private array $systemKeys = [];

    /** @var array<string, \Closure(TypeDefinition): list<string>> system key => the keys its words come from, itself included ([]: none for that type) */
    private array $systemSources = [];

    public function __construct(private readonly FieldKinds $kinds)
    {
    }

    /**
     * The fields of $def whose words go into its search text, in field order (see the class).
     *
     * @return list<string>
     */
    public function fields(TypeDefinition $def): array
    {
        $fields = [];
        foreach ($def->fields as $name => $field) {
            if ($this->contributes($def, $field)) {
                $fields[] = (string) $name;
            }
        }

        return $fields;
    }

    /**
     * Whether records of $def keep a search text: the type says "searchValues": true, or one of
     * its fields gives words alone ("searchable": true). A type that applies gets the FIELD
     * column (RecordTableSync) and is searched in it (LooseFields::text()); any other type is
     * stored and searched as before 0.95.
     */
    public function applies(TypeDefinition $def): bool
    {
        return $def->searchValues || $this->fields($def) !== [];
    }

    /**
     * The keys of a write that change the search text of $def: its fields (fields()), the fields
     * a show_when rule names (they decide what is hidden), and, for a type with searchValues, the
     * registered system keys and the keys their words depend on (systemKey()'s $sources). A write
     * that carries none of them leaves the stored text alone.
     *
     * @return list<string>
     */
    public function sources(TypeDefinition $def): array
    {
        $fields = $this->fields($def);
        if ($fields === [] && !$def->searchValues) {
            return [];
        }

        return array_values(array_unique([
            ...$fields,
            ...($fields === [] ? [] : FieldVisibility::sourcesOf($def)),
            ...($def->searchValues ? $this->systemKeySources($def) : []),
        ]));
    }

    /**
     * The words of the system key $key (one starting with "_", such as "_areas") count in the
     * search text of every type with searchValues whose values hold it: $words gets the stored
     * value (JSON text on SQL included), the type and (an argument a
     * two-parameter closure ignores) all the record's values, and gives the pieces of text.
     * $sources names, for a type, the keys its words come from, the key itself included: when the
     * words also depend on other keys (preflow/blocks: the page's "_layout" decides which areas
     * show), a write of one of them recomputes the text; [] says the key gives that type no words
     * (preflow/blocks: a type without page layouts), so its writes read nothing for it. Without
     * $sources the key counts for every type with searchValues, alone. One step per key;
     * registering a key again replaces its step.
     *
     * @param \Closure(mixed $stored, TypeDefinition $def, array<string, mixed> $values): list<string> $words
     * @param (\Closure(TypeDefinition $def): list<string>)|null $sources the keys the words come from for a type, $key included
     */
    public function systemKey(string $key, \Closure $words, ?\Closure $sources = null): void
    {
        $this->systemKeys[$key] = $words;
        unset($this->systemSources[$key]);
        if ($sources !== null) {
            $this->systemSources[$key] = $sources;
        }
    }

    /**
     * The registered system keys that give $def words and the keys their words come from.
     *
     * @return list<string>
     */
    private function systemKeySources(TypeDefinition $def): array
    {
        $keys = [];
        foreach (array_keys($this->systemKeys) as $key) {
            array_push($keys, ...(isset($this->systemSources[$key]) ? $this->systemSources[$key]($def) : [$key]));
        }

        return $keys;
    }

    /**
     * The search text of a record of $def holding $values (all of them: a write merges the stored
     * record first), or null for a type that does not apply. '' when nothing gives a word.
     *
     * @param array<string, mixed> $values the record's values, stored or as written
     */
    public function of(TypeDefinition $def, array $values): ?string
    {
        if (!$this->applies($def)) {
            return null;
        }
        $hidden = array_flip(FieldVisibility::hiddenFieldsOf($def, $values));
        $translatable = array_flip($def->translatableFields());
        $pieces = [];
        foreach ($this->fields($def) as $name) {
            $stored = $values[$name] ?? null;
            if ($stored === null || isset($hidden[$name])) {
                continue;
            }
            $field = $def->fields[$name];
            $value = $this->kinds->valueOf($field);
            if (!$value instanceof HoldsSearchText) {
                continue;
            }
            foreach (isset($translatable[$name]) ? self::locales($stored) : [$stored] as $one) {
                if ($one !== null) {
                    array_push($pieces, ...$value->searchText($one, $field));
                }
            }
        }
        if ($def->searchValues) {
            foreach ($this->systemKeys as $key => $words) {
                if (($values[$key] ?? null) !== null && (!isset($this->systemSources[$key]) || $this->systemSources[$key]($def) !== [])) {
                    array_push($pieces, ...$words($values[$key], $def, $values));
                }
            }
        }

        return self::joined($pieces);
    }

    /**
     * Whether $field gives words to the search text of $def: its value gives words, it is no text
     * field (searched in its own column) and not exact; "searchable" decides, and without it the
     * type's searchValues on a field that is not hidden.
     */
    private function contributes(TypeDefinition $def, TypeFieldDefinition $field): bool
    {
        if ($field->exact || $this->kinds->isText($field->type) || !$this->kinds->valueOf($field) instanceof HoldsSearchText) {
            return false;
        }
        if ($field->searchable !== null) {
            return $field->searchable;
        }

        return $def->searchValues && ($field->config['hidden'] ?? false) !== true;
    }

    /**
     * A translatable field's values, one per locale: its map (given as JSON text by a SQL driver,
     * which a record read back holds), or the value itself when it is no map.
     *
     * @return list<mixed>
     */
    private static function locales(mixed $stored): array
    {
        if (is_string($stored) && str_starts_with(ltrim($stored), '{')) {
            $decoded = json_decode($stored, true);
            $stored = is_array($decoded) ? $decoded : $stored;
        }

        return is_array($stored) && !array_is_list($stored) ? array_values($stored) : [$stored];
    }

    /**
     * The pieces as the stored text: whitespace collapsed, empty ones left out, each once, one per
     * line, at most MAX_CHARS characters (cut before the word that would pass them).
     *
     * @param list<mixed> $pieces
     */
    private static function joined(array $pieces): string
    {
        $lines = [];
        foreach ($pieces as $piece) {
            if (!is_string($piece)) {
                continue;
            }
            $line = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($piece, 'UTF-8')));
            if ($line !== '') {
                $lines[$line] = true;
            }
        }
        $text = implode("\n", array_keys($lines));
        if (mb_strlen($text) <= self::MAX_CHARS) {
            return $text;
        }
        $head = mb_substr($text, 0, self::MAX_CHARS + 1);
        // The last whitespace at or before the limit: what comes after it is a word that would pass it.
        if (preg_match('/^(.*)\s/su', $head, $match) === 1 && trim($match[1]) !== '') {
            return rtrim($match[1]);
        }

        return mb_substr($text, 0, self::MAX_CHARS);
    }
}
