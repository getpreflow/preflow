<?php

declare(strict_types=1);

namespace Preflow\Data;

use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\StandIns;
use Preflow\Core\Context\WritePolicy;
use Preflow\Core\Context\Writes;
use Preflow\Data\Attributes\Timestamps;
use Preflow\Data\Observe\DataObserver;
use Preflow\Data\Observe\SqlTables;
use Preflow\Data\Schema\ColumnKind;
use Preflow\Data\Search\LooseFields;
use Preflow\Data\Search\SearchTexts;
use Preflow\Data\Validation\Unique;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationException;
use Preflow\Validation\ValidationResult;
use Preflow\Validation\ValidationRule;
use Preflow\Validation\ValidatorFactory;

/**
 * Every write entry point asks the write policy of the current render (Writes::allowed()) before
 * it reaches a storage driver, so every driver follows it: under Skip (a preview, a view as a
 * role, the SEO audit) nothing is written, the write is reported in the frame, and the entry
 * point returns as if it had written: save(), insert(), update() and saveType() return normally,
 * insertIgnoring() true, insertMany() the number of models given, saveTypeIfVersion() and
 * updateFieldsIfVersion() true, a delete as if nothing matched, execute() 0, raw() [] for a
 * write, incrementIn() the value stored now (0 for a row not stored; an accounting count runs
 * under every policy). Validation runs first, as on a visit. A skipped insert of an
 * auto-increment model leaves its id at 0 (no id is made up); a string id gets its UUID as
 * usual. updateWhen() and deleteWhen() (conditional writes; updateIf() and deleteIf() before
 * 0.89) check the stored record as a visit would and return what it would see. execute() always
 * counts as a write and returns 0, so a conditional write belongs in updateWhen()/deleteWhen(),
 * not in execute(). Under Refuse the write
 * throws WritesRefused (core). transaction() runs its closure; each write inside follows the
 * policy. Outside every render writes run (WritePolicy::Allow).
 */
final class DataManager
{
    /**
     * @param array<string, StorageDriver|\Closure(): StorageDriver> $drivers Named drivers (e.g.,
     *        'sqlite' => SqliteDriver). A closure is called on the first use of its name and its
     *        driver kept; names given the same closure (aliases) share that driver.
     */
    public function __construct(
        private readonly array $drivers,
        private readonly string $defaultDriver = 'default',
        private ?TypeRegistry $typeRegistry = null,
        private readonly ?ValidatorFactory $validatorFactory = null,
    ) {}

    private ?FieldKinds $fieldKinds = null;

    private ?RecordRules $recordRules = null;

    /** @var (\Closure(): ?Html\HtmlCleaner)|null */
    private ?\Closure $htmlCleaner = null;

    private ?Html\HtmlCleaner $defaultHtmlCleaner = null;

    private ?Values\StoredCleaning $cleaning = null;

    private ?SearchTexts $searchTexts = null;

    /** @var (\Closure(): ?TypeLabels)|null */
    private ?\Closure $labels = null;

    /** @var (\Closure(string, string): ?string)|null */
    private ?\Closure $translateLabels = null;
    private string $labelFallback = 'en';

    private ?DataObserver $observer = null;

    private ?VersionFields $versionFields = null;

    /** @var array<string, array<string, bool>> table => "storage|column" => whether it is there, until forgetColumns() */
    private array $columns = [];

    /**
     * Which types keep a version field that every save bumps (VersionFields); null: none.
     *
     * @since 0.77
     */
    public function useVersionFields(?VersionFields $fields): void
    {
        $this->versionFields = $fields;
    }

    /**
     * Whether $def's records have string ids or number ids, as they are stored:
     * - the type's model class decides (TypeDefinition::$idKind, IdKind::ofModel()): a string id
     *   property gets a string id made by the data layer, any other a number from the storage;
     * - else a storage that states its own kind for the type (StatesIdKinds; a SQL driver reads its
     *   table's key column, so a table the sync made, whose key is text, is a string id);
     * - else the declared id field: a field stored as a number (FieldKinds: "number", or a type an
     *   extension stores as one) is written as a number, so the id is Int;
     * - else String: an undeclared id, or one declared as any other field, is text (JSON files
     *   name the record by it).
     *
     * @throws \LogicException when the type's model class states one kind and its storage the
     *         other (an int id property over a text key, a string one over an integer key): the
     *         records cannot be written as the class says, so neither answer is given
     * @since 0.82.0
     */
    public function idKind(TypeDefinition $def): IdKind
    {
        $driver = $this->resolveDriver($def->storage);
        $stated = $driver instanceof StatesIdKinds ? $driver->idKindOf($def) : null;
        if ($def->idKind !== null) {
            if ($stated !== null && $stated !== $def->idKind) {
                throw new \LogicException("Type \"{$def->key}\": its model class has a {$def->idKind->value} id, but storage \"{$def->storage}\" holds {$stated->value} ids in {$def->table}.{$def->idField}: make the id property and the key column the same kind.");
            }

            return $def->idKind;
        }
        if ($stated !== null) {
            return $stated;
        }
        $field = $def->fields[$def->idField] ?? null;

        return $field !== null && $this->fieldKinds()->columnKindOf($field) === ColumnKind::Number ? IdKind::Int : IdKind::String;
    }

    /**
     * The version field records of $def keep (VersionFields), or null.
     *
     * @since 0.77
     */
    public function versionFieldOf(TypeDefinition $def): ?string
    {
        return $this->versionFields?->of($def);
    }

    /** How many keepingChangeDates() calls are open. */
    private int $keepingChangeDates = 0;

    /**
     * Runs $write with the change dates (ChangeDates) the saved records carry kept: a save inside
     * it writes a record's own change date as it is and gives one only to a record without one
     * (now). For writes that bring their dates along: an import, a copy of a record (a published
     * snapshot keeps its type's declared updated field). Nested calls keep it until the outermost
     * returns. Returns what $write returns.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     * @since 0.84.0
     */
    public function keepingChangeDates(\Closure $write): mixed
    {
        $this->keepingChangeDates++;
        try {
            return $write();
        } finally {
            $this->keepingChangeDates--;
        }
    }

    /**
     * The key records of $def keep their change date in (ChangeDates::FIELD), or null where they
     * keep none: a type without change dates (TypeDefinition::$changeDates false), or a storage
     * that does not say it holds the key (it must describe its columns, DescribesColumns: the
     * built-in drivers; JSON takes any key), so a SQL table `preflow migrate` has not given the
     * column yet is written as before, and so is any storage that cannot tell.
     *
     * @since 0.84.0
     */
    public function changeDateOf(TypeDefinition $def): ?string
    {
        if (!$def->changeDates) {
            return null;
        }

        return $this->resolveDriver($def->storage) instanceof DescribesColumns && $this->hasColumn($def, ChangeDates::FIELD) ? ChangeDates::FIELD : null;
    }

    /**
     * The change date a save of $def writes (ChangeDates): the record's own ($given) while
     * keepingChangeDates() is open and it has one; the stored one ($stored) when the save changes
     * nothing ($changed false) and a date is stored; else now, from the render's clock
     * (Contexts::clock()), as ChangeDates::text() writes it.
     *
     * @param array<string, mixed>|null $stored the record as stored (null: none, or not read)
     */
    private function changeDateFor(TypeDefinition $def, string $key, mixed $given, ?array $stored, bool $changed): mixed
    {
        if ($this->keepingChangeDates > 0 && ChangeDates::isSet($given)) {
            // As text() writes it, so a text sort orders it; an unreadable value is kept as given.
            $at = ChangeDates::parse($given);

            return $at !== null ? ChangeDates::text($at) : $given;
        }
        if (!$changed && $stored !== null && ChangeDates::isSet($stored[$key] ?? null)) {
            return $stored[$key];
        }

        return ChangeDates::text(Contexts::clock()->now());
    }

    /** Whether the change date of a save needs the stored record: not while a kept date is given. */
    private function datesFromStore(mixed $given): bool
    {
        return !($this->keepingChangeDates > 0 && ChangeDates::isSet($given));
    }

    /**
     * A closure that puts $record's $key back as it is now (a save that failed or did not write);
     * one that does nothing for a null $key.
     *
     * @return \Closure(): void
     */
    private static function keyRestorer(DynamicRecord $record, ?string $key): \Closure
    {
        if ($key === null) {
            return static function (): void {};
        }
        $had = array_key_exists($key, $record->toArray());
        $before = $record->get($key);

        return static function () use ($record, $key, $had, $before): void {
            $had ? $record->set($key, $before) : $record->remove($key);
        };
    }

    /**
     * Whether the table of $def has $column: asked of a storage with a schema (DescribesColumns);
     * one without (JSON files) takes any key, so true. The answer, either way, is remembered by
     * this DataManager until forgetColumns() (the table sync calls it after it changes a table,
     * migrate after the app's migrations), so a save asks the schema once.
     *
     * @since 0.77
     */
    public function hasColumn(TypeDefinition $def, string $column): bool
    {
        $key = $def->storage . '|' . $column;
        if (isset($this->columns[$def->table][$key])) {
            return $this->columns[$def->table][$key];
        }
        $driver = $this->resolveDriver($def->storage);

        return $this->columns[$def->table][$key] = !$driver instanceof DescribesColumns || $driver->hasColumn($def->table, $column);
    }

    /**
     * Drops what hasColumn() remembers of $table (null: of every table), on every storage; the next
     * call asks the storage again. Code that changes a table's columns calls it (RecordTableSync,
     * `preflow migrate` after the app's migrations).
     *
     * @since 0.84.0
     */
    public function forgetColumns(?string $table = null): void
    {
        if ($table === null) {
            $this->columns = [];
        } else {
            unset($this->columns[$table]);
        }
    }

    /**
     * A token that moves with every write of $def's records through a driver (ChangeTokens), read
     * before the records it guards; null when the storage has none or cannot tell (reuse nothing).
     *
     * @since 0.77
     */
    public function changeToken(TypeDefinition $def): ?string
    {
        $driver = $this->resolveDriver($def->storage);

        return $driver instanceof ChangeTokens ? $driver->changeToken($def->table) : null;
    }

    /**
     * Whether scoreIn() can rank $def's records: its storage implements RankedSearch, the type
     * declares full-text search ("fullText": true) and the storage can score its loose-search
     * text fields (Search\LooseFields::text(); MySQL: a FULLTEXT index over exactly those, which
     * migrate makes). False otherwise, also for a flagged type before migrate made its index.
     *
     * @since 0.78
     */
    public function canScore(TypeDefinition $def): bool
    {
        if (!$def->fullText) {
            return false;
        }
        $driver = $this->resolveDriver($def->storage);
        if (!$driver instanceof RankedSearch) {
            return false;
        }
        $fields = $this->scoredFields($def);

        return $fields !== [] && $driver->canScore($def->table, $fields);
    }

    /**
     * The score of each of $ids (records of $def) for $term, through the storage's RankedSearch
     * over the type's loose-search text fields: higher is better, 0.0 for one that does not
     * match or does not exist; every given id is a key. Scoring orders records a search found,
     * it never finds any. Ask canScore() first. When scoring fails and the storage, asked again,
     * can no longer score the type (its index was dropped or rebuilt since canScore() said yes),
     * every id scores 0.0, so the records keep storage order; any other failure is rethrown.
     *
     * @since 0.78
     *
     * @param list<string|int> $ids
     * @return array<string|int, float>
     * @throws UnsupportedStorage when the storage does not implement RankedSearch
     * @throws \LogicException when it cannot score this type (canScore() is false)
     */
    public function scoreIn(TypeDefinition $def, string $term, array $ids): array
    {
        $driver = $this->resolveDriver($def->storage);
        if (!$driver instanceof RankedSearch) {
            throw new UnsupportedStorage($def->storage, RankedSearch::class, "scoring {$def->key} records needs it");
        }
        if (!$this->canScore($def)) {
            throw new \LogicException("Storage [{$def->storage}] cannot score {$def->key} records: the type needs \"fullText\": true and, on its storage, a full-text index over its text fields (run `preflow migrate`). Ask canScore() first.");
        }
        if ($ids === []) {
            return [];
        }
        $this->reportRead($def->storage, $def->table);
        $fields = $this->scoredFields($def);
        try {
            return $driver->score($def->table, $term, $fields, $ids, $def->idField);
        } catch (\RuntimeException $e) {
            if ($driver->canScore($def->table, $fields)) {
                throw $e;
            }

            return array_fill_keys($ids, 0.0);
        }
    }

    /**
     * The fields ranked search scores $def over: its loose-search text fields (LooseFields::text()),
     * the search text (0.95) only once its table has the column (before migrate the type is
     * scored as before).
     *
     * @return list<string>
     */
    private function scoredFields(TypeDefinition $def): array
    {
        $fields = LooseFields::text($def, $this->fieldKinds());

        return $this->hasColumn($def, SearchTexts::FIELD) ? $fields : array_values(array_diff($fields, [SearchTexts::FIELD]));
    }

    /**
     * Write $fields, and only those, to the record $id of $def while its $versionField holds
     * $expected (a whole number; null: none yet, never 0 for that) — the compare-and-set
     * ConditionalUpdates gives, the same on every built-in driver. $fields may set $versionField
     * itself; nothing else is bumped. Values are stored as saveType() stores them (storageValues()).
     * A driver without ConditionalUpdates gets a read, compare and write, which is not atomic (an
     * E_USER_NOTICE says so, once per driver class).
     *
     * @since 0.77
     *
     * @param array<string, mixed> $fields not empty; never the id field
     * @return bool false when the record is missing or holds another version (nothing written)
     */
    public function updateFieldsIfVersion(TypeDefinition $def, string|int $id, array $fields, string $versionField, ?int $expected): bool
    {
        if (!Writes::allowed($def->storage, $def->table, (string) $id, 'save')) {
            return true;
        }
        $driver = $this->resolveDriver($def->storage);
        if ($driver instanceof ConditionalUpdates) {
            $fields = $this->storageValuesOf($def, $fields, $id);
            $written = $driver->updateIfVersion($def->table, $id, $fields, $versionField, $expected, $def->idField);
        } else {
            self::noticeNotVersioned($driver);
            // The one read serves the version check and the search text's merge.
            $stored = $driver->findOne($def->table, $id, $def->idField);
            $fields = $this->storageValuesOf($def, $fields, $id, $stored, true);
            $value = $stored[$versionField] ?? null;
            $none = $value === null || $value === '';
            $written = $stored !== null && ($expected === null ? $none : !$none && is_scalar($value) && (string) $value === (string) $expected);
            if ($written) {
                $driver->save($def->table, $id, $this->storageValuesOf($def, array_replace($stored, $fields), $id, $stored, true), $def->idField);
            }
        }
        if ($written) {
            $this->reportWrite($def->storage, $def->table, (string) $id);
        }

        return $written;
    }

    /**
     * Report every read and write through this manager to $observer (the page cache); null
     * stops reporting. Writes made around the manager, straight through driver(), are reported
     * by their callers with reportWrite().
     */
    public function observe(?DataObserver $observer): void
    {
        $this->observer = $observer;
    }

    public function observer(): ?DataObserver
    {
        return $this->observer;
    }

    /**
     * Report a read of $table on $storage: one record, or a listing when $id is null. For readers
     * that go around the manager (QueryBuilder reports its own).
     */
    public function reportRead(string $storage, string $table, string|int|null $id = null): void
    {
        if ($this->observer === null && $this->captures === []) {
            return;
        }
        $this->noteRead(['read', $this->storageKey($storage), $table, $id === null ? null : (string) $id]);
    }

    /** @var list<list<array{0: 'read'|'raw', 1: string, 2: string, 3?: ?string}>> open captureReads() */
    private array $captures = [];

    /**
     * Runs $fn and returns what it returned with the reads it made, for a memo that answers
     * later calls from memory (in this request or a later one in the same process): it hands
     * them to replayReads() on every hit, so each page that uses the memo still depends on what
     * it holds. Reads are captured with or without an observer: a memo filled before one is
     * attached still replays them later.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return array{0: T, 1: list<array<int, mixed>>}
     */
    public function captureReads(\Closure $fn): array
    {
        $depth = count($this->captures);
        $this->captures[] = [];
        try {
            $result = $fn();
        } finally {
            $reads = $this->captures[$depth] ?? [];
            array_splice($this->captures, $depth);
        }

        return [$result, $reads];
    }

    /**
     * Reports again reads captured by captureReads() (a memo hit): to the observer, and to every
     * open captureReads(), with or without an observer, so a memo filled from another memo's hit
     * holds the reads too.
     *
     * @param list<array<int, mixed>> $reads
     */
    public function replayReads(array $reads): void
    {
        if ($this->observer === null && $this->captures === []) {
            return;
        }
        foreach ($reads as $read) {
            $this->noteRead($read);
        }
    }

    /** @param array<int, mixed> $read ['read', storage, table, ?id] or ['raw', storage, sql] */
    private function noteRead(array $read): void
    {
        if ($read[0] === 'raw') {
            $this->observer?->rawRead($read[1], $read[2]);
        } else {
            $this->observer?->read($read[1], $read[2], $read[3] ?? null);
        }
        foreach ($this->captures as $i => $_) {
            $this->captures[$i][] = $read;
        }
    }

    /**
     * Report a write of $table on $storage made around the manager (straight through driver(),
     * an import): one record, or many or unknown ones when $id is null.
     */
    public function reportWrite(string $storage, string $table, string|int|null $id = null): void
    {
        $this->observer?->wrote($this->storageKey($storage), $table, $id === null || $id === '' ? null : (string) $id);
    }

    /** @var array<string, string> storage name => the name it is reported under */
    private array $storageKeys = [];

    /**
     * The name a storage is reported under (to the observer, in page cache tags): one driver configured under several names (the
     * default one, an alias) is one storage, reported as 'default' when it is the default
     * driver, else under its first configured name. An unknown name stays as it is.
     */
    public function reportedStorage(string $name): string
    {
        return $this->storageKey($name);
    }

    private function storageKey(string $name): string
    {
        if (isset($this->storageKeys[$name])) {
            return $this->storageKeys[$name];
        }
        $driver = $this->drivers[$name] ?? null;
        $key = $name;
        if ($driver !== null) {
            if (($this->drivers[$this->defaultDriver] ?? null) === $driver) {
                $key = $this->defaultDriver;
            } else {
                foreach ($this->drivers as $other => $candidate) {
                    if ($candidate === $driver) {
                        $key = (string) $other;
                        break;
                    }
                }
            }
        }

        return $this->storageKeys[$name] = $key;
    }

    public function getTypeRegistry(): ?TypeRegistry
    {
        return $this->typeRegistry;
    }

    /**
     * The registry, $registry when there is none yet (a site without a models directory): a
     * package that defines its types in code (the members core) then still has one. An existing
     * registry is never replaced.
     */
    public function ensureTypeRegistry(TypeRegistry $registry): TypeRegistry
    {
        return $this->typeRegistry ??= $registry;
    }

    /**
     * The field kinds of this manager's types, shared by every caller. Since 0.93.0 they start with
     * the core types' values and date's stored rule (Values\CoreValues), richtext's over
     * htmlCleaner(), so a site without any package reads, writes and checks those types like one
     * with Folio.
     */
    public function fieldKinds(): FieldKinds
    {
        if ($this->fieldKinds === null) {
            $this->fieldKinds = new FieldKinds();
            Values\CoreValues::register($this->fieldKinds, fn (): Html\HtmlCleaner => $this->htmlCleaner());
        }

        return $this->fieldKinds;
    }

    /**
     * Where the rich text cleaner comes from: $cleaner gives the bound HtmlCleaner (a site's own),
     * or null for the default; asked on each use (htmlCleaner()). The application sets it to its
     * container's binding.
     *
     * @param \Closure(): ?Html\HtmlCleaner $cleaner
     * @since 0.93.0
     */
    public function htmlCleanerFrom(\Closure $cleaner): void
    {
        $this->htmlCleaner = $cleaner;
    }

    /**
     * The cleaner rich text is cleaned with on every write and read: the one htmlCleanerFrom()
     * gives, else Html\SymfonyHtmlCleaner::standard() (built once per manager, its sanitizer on the
     * first clean).
     *
     * @since 0.93.0
     */
    public function htmlCleaner(): Html\HtmlCleaner
    {
        return ($this->htmlCleaner !== null ? ($this->htmlCleaner)() : null)
            ?? ($this->defaultHtmlCleaner ??= Html\SymfonyHtmlCleaner::standard());
    }

    /**
     * What every typed write cleans before the driver (storageValues()): the fields whose value
     * cleans on write (rich text) and the system keys packages register on it
     * (Values\StoredCleaning::systemKey()).
     *
     * @since 0.93.0
     */
    public function cleaning(): Values\StoredCleaning
    {
        return $this->cleaning ??= new Values\StoredCleaning($this->fieldKinds());
    }

    /**
     * The search texts of this manager's types (SearchTexts, "_search"): which types keep one, the
     * words each record gives, and the system keys packages add words of
     * (SearchTexts::systemKey(): preflow/blocks' "_areas"). storageValues() writes them.
     *
     * @since 0.95.0
     */
    public function searchTexts(): SearchTexts
    {
        return $this->searchTexts ??= new SearchTexts($this->fieldKinds());
    }

    /**
     * The rules packages add for the records of some types (preflow/blocks' page layout rules):
     * run by every validation of a typed record, and those added for drafts by validateStorable().
     *
     * @since 0.92.0
     */
    public function recordRules(): RecordRules
    {
        return $this->recordRules ??= new RecordRules();
    }

    /**
     * Where the people-facing names of types come from: $labels gives the bound TypeLabels (an
     * admin package's), or null; asked when a message names a field (fieldLabels()). The
     * application sets it to its container's binding.
     *
     * @param \Closure(): ?TypeLabels $labels
     * @since 0.92.0
     */
    public function labelsFrom(\Closure $labels): void
    {
        $this->labels = $labels;
    }

    /**
     * The field labels of the bound TypeLabels when it also implements FieldLabels; null otherwise
     * (the core then names a field by its label or its humanized name).
     *
     * @since 0.92.0
     */
    public function fieldLabels(): ?FieldLabels
    {
        $labels = $this->labels !== null ? ($this->labels)() : null;

        return $labels instanceof FieldLabels ? $labels : null;
    }

    /**
     * The names of types and fields for people: the bound TypeLabels (and FieldLabels) where one
     * is bound, else the schema's declared labels, translated when translateLabelsWith() was given
     * a translator. Works without an admin package.
     *
     * @since 0.93.0
     */
    public function labels(): Labels\DataLabels
    {
        return new Labels\DataLabels(
            $this->labels !== null ? ($this->labels)() : null,
            new Labels\DeclaredLabels($this->typeRegistry, $this->translateLabels, $this->labelFallback),
        );
    }

    /**
     * How a key-shaped label ("site.types.job") is translated: $translate gives the text in the
     * locale, null for an unknown key; $fallbackLocale is the language a label given per language
     * falls back to. The application sets it when preflow/i18n is installed.
     *
     * @param \Closure(string, string): ?string $translate
     * @since 0.93.0
     */
    public function translateLabelsWith(\Closure $translate, string $fallbackLocale): void
    {
        $this->translateLabels = $translate;
        $this->labelFallback = $fallbackLocale;
    }

    /**
     * The relations a type declares.
     *
     * @return list<Relation>
     */
    public function relationsOf(string $type): array
    {
        if ($this->typeRegistry === null) {
            return [];
        }
        $relations = [];
        foreach ($this->typeRegistry->get($type)->fields as $field) {
            $relation = Relation::fromField($type, $field, $this->fieldKinds());
            if ($relation !== null) {
                $relations[] = $relation;
            }
        }

        return $relations;
    }

    /**
     * Every relation, across all types, that points at the given type.
     *
     * @return list<Relation>
     */
    public function relationsTo(string $target): array
    {
        if ($this->typeRegistry === null) {
            return [];
        }
        $found = [];
        foreach ($this->typeRegistry->keys() as $type) {
            foreach ($this->relationsOf($type) as $relation) {
                if ($relation->target === $target) {
                    $found[] = $relation;
                }
            }
        }

        return $found;
    }

    /**
     * What deleting these records would do across declared relations, without doing it:
     * records deleted (roots plus "cascade" relations, recursively), records detached
     * ("detach" relations) and records that block the delete ("restrict" relations).
     *
     * @param list<string> $ids
     * @param (\Closure(TypeDefinition): list<TypeDefinition>)|null $copies extra definitions
     *        holding copies of a type's records (e.g. a published shadow table), queried with
     *        the type's relation fields; they count toward restrictions only
     * @param DeletedBy $by Self applies each relation's onSelfDelete rule instead of onDelete
     */
    public function deletePlan(string $type, array $ids, ?\Closure $copies = null, DeletedBy $by = DeletedBy::Staff): DeletePlan
    {
        return (new DeletePlanner($this, $this->requireTypeRegistry()))->plan($type, $ids, $copies, $by);
    }

    /**
     * Carry out a delete plan: detaches (load, remove ids, save without validation),
     * then deletes. A restricted plan is refused with a \RuntimeException before
     * anything changes.
     *
     * SQL writes run in one transaction per PDO connection involved, committed at the
     * end and rolled back on any error (a transaction already open on a connection is
     * left to its owner). JSON-file writes cannot be rolled back: if a later step fails,
     * JSON changes made before it stay.
     */
    public function executeDeletePlan(DeletePlan $plan): void
    {
        (new DeletePlanner($this, $this->requireTypeRegistry()))->execute($plan);
    }

    /**
     * Find a single model by ID.
     *
     * @template T of Model
     * @param class-string<T> $modelClass
     * @return T|null
     */
    public function find(string $modelClass, string|int $id): ?Model
    {
        $meta = ModelMetadata::for($modelClass);
        $def = $this->classType($meta);
        $driver = $this->resolveDriver($meta->storage);

        $data = $driver->findOne($meta->table, $id, $meta->idField);
        $this->reportRead($meta->storage, $meta->table, (string) $id);

        return $data === null ? null : $this->hydrate($meta, $def, $data);
    }

    /**
     * Start a query for a typed model. For a class marked #[Entity(type: …)] whose type the
     * registry holds, the query is the type's: translatable fields compare in the query's
     * locale, searchLoose() reaches related records, and it yields objects of the class.
     *
     * @template T of Model
     * @param class-string<T> $modelClass
     * @return QueryBuilder<T>
     */
    public function query(string $modelClass): QueryBuilder
    {
        $meta = ModelMetadata::for($modelClass);
        $driver = $this->resolveDriver($meta->storage);
        $def = $this->classType($meta);
        if ($def === null) {
            return new QueryBuilder($driver, $meta, $modelClass, $this);
        }

        return QueryBuilder::forModelType($driver, $meta, $def, $this, fn (array $row): Model => $this->hydrate($meta, $def, $row));
    }

    /** @var \WeakMap<Model, string>|null objects loaded by findAs()/queryAs(), with the table they came from */
    private ?\WeakMap $readOnly = null;

    /**
     * Load a model class from another table of the same shape (a published copy, an archive)
     * as find() loads it from its own. The object is read-only: it is not the record of the
     * class's table, so no write takes it (isReadOnly()).
     *
     * @template T of Model
     * @param class-string<T> $modelClass
     * @return T|null
     */
    public function findAs(string $modelClass, string|int $id, string $table): ?Model
    {
        $meta = ModelMetadata::for($modelClass);
        $def = $this->classType($meta);
        $data = $this->resolveDriver($meta->storage)->findOne($table, $id, $meta->idField);
        $this->reportRead($meta->storage, $table, (string) $id);

        return $data === null ? null : $this->markReadOnly($this->hydrate($meta, $def, $data), $table);
    }

    /**
     * Query a model class in another table of the same shape, as query() does in its own; the
     * objects it yields are read-only (findAs()).
     *
     * @template T of Model
     * @param class-string<T> $modelClass
     * @return QueryBuilder<T>
     */
    public function queryAs(string $modelClass, string $table): QueryBuilder
    {
        $meta = ModelMetadata::for($modelClass);
        $def = $this->classType($meta);

        return QueryBuilder::forModelType(
            $this->resolveDriver($meta->storage),
            $meta,
            $def,
            $this,
            fn (array $row): Model => $this->markReadOnly($this->hydrate($meta, $def, $row), $table),
            $table,
        );
    }

    /** Whether $model was loaded from another table (findAs(), queryAs()) and so cannot be written. */
    public function isReadOnly(Model $model): bool
    {
        return $this->readOnly !== null && isset($this->readOnly[$model]);
    }

    /**
     * @template T of Model
     * @param T $model
     * @return T
     */
    private function markReadOnly(Model $model, string $table): Model
    {
        $this->readOnly ??= new \WeakMap();
        $this->readOnly[$model] = $table;

        return $model;
    }

    private function assertWritable(Model $model): void
    {
        if ($this->isReadOnly($model)) {
            throw new \LogicException(sprintf(
                '%s was loaded read-only (from table %s) and cannot be saved.',
                $model::class,
                $this->readOnly[$model],
            ));
        }
    }

    /**
     * The type a model class is: its #[Entity(type: …)] key's definition in the registry, or
     * null for an ordinary model, which keeps today's typed-model behaviour. A class marked
     * with a key the registry does not know is an error, never the ordinary path: that would
     * write every public property, replace whole JSON records (dropping Folio's columns) and
     * give no Folio id.
     *
     * @throws \LogicException for a type-marked class the registry (or a missing one) does not know
     */
    private function classType(ModelMetadata $meta): ?TypeDefinition
    {
        if ($meta->type === null) {
            return null;
        }
        if ($this->typeRegistry === null || !$this->typeRegistry->has($meta->type)) {
            throw new \LogicException(
                "Model class {$meta->modelClass} is marked as the type \"{$meta->type}\", but "
                . ($this->typeRegistry === null ? 'the data manager has no type registry' : 'the type registry does not know that key')
                . ': put the class under data.model_paths (config/data.php), or register it with the registry.',
            );
        }

        return $this->typeRegistry->get($meta->type);
    }

    /**
     * Execute a raw SQL query and return results.
     * Use for JOINs, subqueries, aggregates, and complex WHERE clauses
     * that QueryBuilder can't express.
     *
     * Under a write policy that skips or refuses writes, a statement that may write (anything but
     * a plain read: SqlTables::writes()) is a 'raw' write: skipped, it returns []. That errs on the
     * safe side: a read-only PRAGMA, SET or EXPLAIN DELETE counts as a write there too.
     *
     * @param string $sql Raw SQL query
     * @param array<int|string, mixed> $bindings Parameter bindings
     * @param string $storage Driver name (defaults to 'default')
     * @return array<int, array<string, mixed>> Array of associative arrays
     */
    public function raw(string $sql, array $bindings = [], string $storage = 'default'): array
    {
        $driver = $this->sql($storage, 'raw() needs a storage that runs SQL');
        if (Writes::policy() !== WritePolicy::Allow && SqlTables::writes($sql) && !$this->rawWriteAllowed($storage, $sql)) {
            return [];
        }
        if ($this->observer === null && $this->captures === []) {
            return $driver->rawQuery($sql, $bindings);
        }
        if (!SqlTables::writes($sql)) {
            $rows = $driver->rawQuery($sql, $bindings);
            $this->noteRead(['raw', $this->storageKey($storage), $sql]);

            return $rows;
        }
        try {
            return $driver->rawQuery($sql, $bindings);
        } finally {
            $this->observer?->rawWrote($this->storageKey($storage), $sql); // also after a failure: part may be written
        }
    }

    /**
     * Execute a raw SQL write (UPDATE, DELETE, an upsert) and return the affected rows. A storage
     * that does not implement RunsSql throws UnsupportedStorage (a LogicException). A statement
     * that changes a table (ALTER, CREATE, DROP, RENAME) forgets the columns remembered
     * (forgetColumns(), and the driver's when it remembers them: RemembersColumns).
     *
     * @param array<int|string, mixed> $bindings Parameter bindings
     */
    public function execute(string $sql, array $bindings = [], string $storage = 'default'): int
    {
        $driver = $this->sql($storage, 'execute() needs a storage that runs SQL');
        if (!$this->rawWriteAllowed($storage, $sql)) {
            return 0;
        }

        try {
            return $driver->execute($sql, $bindings);
        } finally {
            $this->observer?->rawWrote($this->storageKey($storage), $sql); // also after a failure: part may be written
            if (preg_match('/^\s*(ALTER|CREATE|DROP|RENAME)\b/i', $sql) === 1) {
                $this->forgetColumns();
                if ($driver instanceof RemembersColumns) {
                    $driver->forgetColumns();
                }
            }
        }
    }

    /**
     * Runs $fn in one transaction per storage driver among $storages that has Transactions
     * (names aliasing one driver count once), nested in the given order: the first is
     * outermost, so the last commits first. A storage without transactions (JSON files) simply
     * runs the writes. A storage already in a transaction joins it: commit and rollback stay
     * with its owner. When $fn throws, every transaction this call began rolls back and the
     * failure is rethrown.
     *
     * A commit that fails after another storage this call began has committed throws
     * PartialCommit (naming the committed storages, the failure as previous): those writes stay.
     *
     * @template T
     * @param list<string> $storages storage names as configured
     * @param \Closure(): T $fn
     * @return T
     * @throws PartialCommit
     * @since 0.78
     */
    public function transaction(array $storages, \Closure $fn): mixed
    {
        /** @var array<int, array{0: string, 1: Transactions}> $drivers by driver object, first name kept */
        $drivers = [];
        foreach ($storages as $name) {
            $driver = $this->resolveDriver($name);
            if ($driver instanceof Transactions) {
                $drivers[spl_object_id($driver)] ??= [$name, $driver];
            }
        }

        /** @var list<string> $committed */
        $committed = [];
        $run = $fn;
        foreach (array_reverse($drivers) as [$name, $driver]) {
            $inner = $run;
            $run = static function () use ($name, $driver, $inner, &$committed): mixed {
                if ($driver->inTransaction()) {
                    return $driver->transaction($inner); // joined: the owner commits
                }
                $result = $driver->transaction($inner);
                $committed[] = $name;

                return $result;
            };
        }

        try {
            return $run();
        } catch (\Throwable $e) {
            // Only a commit can fail once an inner storage has committed ($fn has returned by then).
            if ($committed !== []) {
                throw new PartialCommit($committed, $e);
            }
            throw $e;
        }
    }

    /** The write policy for raw SQL that writes, reported under the first table it names. */
    private function rawWriteAllowed(string $storage, string $sql): bool
    {
        if (Writes::policy() === WritePolicy::Allow) {
            return true; // the statement is read only when the policy asks
        }

        return Writes::allowed($storage, (SqlTables::of($sql) ?? [])[0] ?? 'sql', null, 'raw');
    }

    private function sql(string $storage, string $needs): RunsSql
    {
        $driver = $this->resolveDriver($storage);
        if (!$driver instanceof RunsSql) {
            throw new UnsupportedStorage($storage, RunsSql::class, $needs);
        }

        return $driver;
    }

    /**
     * Save a model.
     *
     * A class marked #[Entity(type: …)] whose type the registry holds is saved as its type is
     * (writeClassType()).
     *
     * @throws ValidationException when $validate and the model fails its rules, and (validated
     *         or not) when the storage refuses a unique field's duplicate (nothing saved)
     * @throws \LogicException for an object loaded read-only (findAs(), queryAs())
     */
    public function save(Model $model, bool $validate = true, array $rules = [], ?string $scenario = null): void
    {
        $this->assertWritable($model);
        $meta = ModelMetadata::for($model::class);
        $def = $this->classType($meta);
        if ($def === null) {
            $this->stamp($model, $meta); // a class-backed type stores what its type says
        }
        if ($def !== null) {
            $this->writeClassType($model, $meta, $def, 'save', $validate, $rules, $scenario);

            return;
        }

        $this->giveStringId($model, $meta);
        if ($validate) {
            $this->validateModel($model, $rules, $scenario);
        }

        $driver = $this->resolveDriver($meta->storage);
        $data = $this->canonicalModel($meta, $this->modelData($meta, $model));
        $id = $data[$meta->idField] ?? null;
        $isEmpty = $id === null || $id === '' || $id === 0 || $id === '0';
        if (!Writes::allowed($meta->storage, $meta->table, $isEmpty ? null : (string) $id, 'save')) {
            return;
        }

        $this->guardedModel($meta, $data, fn () => $driver->save($meta->table, $id ?? '', $data, $meta->idField));

        if ($isEmpty) {
            $this->takeInsertId($driver, $meta, $model);
        }
        $this->wroteModel($meta, $model);
    }

    /**
     * Insert a new model. Sets the auto-generated ID on the model.
     * Use this when you explicitly want INSERT behavior (not upsert).
     *
     * A model with an int id left at 0 gets the id the storage generates; a non-zero int id the
     * caller set is written as it is (since 0.80.0), as a string id is.
     *
     * A model with an id that is stored already is never written over: insert() throws a
     * \RuntimeException, also when another writer stores the id between the check and the write
     * (on a storage with InsertsNew, as every built-in one has; any other storage is checked,
     * then written, and a second writer can get in between). Use insertIgnoring() to skip such a
     * model instead.
     *
     * @throws \RuntimeException when a record with the model's id exists
     * @throws \LogicException for an object loaded read-only (findAs(), queryAs())
     */
    public function insert(Model $model, bool $validate = true, array $rules = [], ?string $scenario = null): void
    {
        $this->insertModel($model, $validate, $rules, $scenario, false);
    }

    /**
     * Insert a new model only when no record has its id: true when it was written, false when the
     * id exists (the stored record is untouched, and no event or observer report is made for the
     * skipped model). For rows that may repeat, such as an event log or a visit counted once:
     * the check and the write are one step on a storage with InsertsNew, so two requests
     * inserting one id never overwrite each other. Validation, the generated id and events are
     * as for insert(). A model whose int id is left at 0 gets a new id from the storage and is
     * always written; a non-zero int id the caller set is skipped when stored (since 0.80.0).
     *
     * A duplicate on another unique field is still a ValidationException.
     *
     * @throws \LogicException for an object loaded read-only (findAs(), queryAs())
     * @since 0.79.0
     */
    public function insertIgnoring(Model $model, bool $validate = true, array $rules = [], ?string $scenario = null): bool
    {
        return $this->insertModel($model, $validate, $rules, $scenario, true);
    }

    /**
     * Insert many models in one go: every model is inserted as insert() does (or, with
     * $ignoreDuplicates, as insertIgnoring() does), in one transaction on the storages that have
     * transactions. Returns the number of models written.
     *
     * Without $ignoreDuplicates a model whose id exists throws, and nothing of the batch is kept
     * on a storage with transactions (the SQL drivers); a storage without them (JSON files) keeps
     * the models written before it. Two models of the batch with one id count as a duplicate.
     *
     * @param iterable<Model> $models
     * @throws \RuntimeException when a record with a model's id exists and $ignoreDuplicates is false
     * @since 0.79.0
     */
    public function insertMany(iterable $models, bool $ignoreDuplicates = false): int
    {
        $models = is_array($models) ? array_values($models) : iterator_to_array($models, false);
        $storages = [];
        foreach ($models as $model) {
            $meta = ModelMetadata::for($model::class);
            $storages[] = $this->classType($meta)?->storage ?? $meta->storage;
        }

        return $this->transaction(array_values(array_unique($storages)), function () use ($models, $ignoreDuplicates): int {
            $written = 0;
            foreach ($models as $model) {
                if ($this->insertModel($model, true, [], null, $ignoreDuplicates)) {
                    $written++;
                }
            }

            return $written;
        });
    }

    /** @return bool false only for a skipped duplicate ($ignore); a duplicate throws otherwise */
    private function insertModel(Model $model, bool $validate, array $rules, ?string $scenario, bool $ignore): bool
    {
        $this->assertWritable($model);
        $meta = ModelMetadata::for($model::class);
        $def = $this->classType($meta);
        if ($def === null) {
            $this->stamp($model, $meta); // a class-backed type stores what its type says
        }
        if ($def !== null) {
            return $this->writeClassType($model, $meta, $def, $ignore ? 'ignore' : 'insert', $validate, $rules, $scenario);
        }

        $this->giveStringId($model, $meta);
        if ($validate) {
            $this->validateModel($model, $rules, $scenario);
        }

        $driver = $this->resolveDriver($meta->storage);
        $data = $this->canonicalModel($meta, $this->modelData($meta, $model));
        $stringId = self::hasStringId($meta);
        $given = $data[$meta->idField] ?? null;
        if (!Writes::allowed($meta->storage, $meta->table, self::emptyId($given) ? null : (string) $given, 'save')) {
            return true; // as if written, also for an id that is stored (ruling R9)
        }
        if ($stringId || !self::emptyId($data[$meta->idField] ?? null)) {
            // A string id is never the storage's to give: the given one, or the new UUID. A
            // non-zero int id the caller set is written as it is (since 0.80.0), only while no
            // record has it.
            $id = $stringId ? (string) $data[$meta->idField] : $data[$meta->idField];
            if ($driver->exists($meta->table, $id, $meta->idField)) {
                return $this->duplicateId($model, $id, $ignore);
            }
            $written = true;
            $this->guardedModel($meta, $data, function () use ($driver, $meta, $id, $data, &$written): void {
                if ($driver instanceof InsertsNew) {
                    // The id is checked again in the write itself: a writer in between loses nothing.
                    $written = $driver->insertNew($meta->table, $data, $meta->idField);

                    return;
                }
                $driver->save($meta->table, $id, $data, $meta->idField);
            });
            if (!$written) {
                return $this->duplicateId($model, $id, $ignore);
            }
            $this->wroteModel($meta, $model);

            return true;
        }

        // Force INSERT by passing empty ID (PdoDriver strips the ID field and does plain INSERT)
        $this->guardedModel($meta, $data, fn () => $driver->save($meta->table, 0, $data, $meta->idField));

        $this->takeInsertId($driver, $meta, $model);
        $this->wroteModel($meta, $model);

        return true;
    }

    /** The error insert() gives for an id that is stored: false for insertIgnoring(). */
    private function duplicateId(Model $model, string|int $id, bool $ignore): false
    {
        if ($ignore) {
            return false;
        }

        throw new \RuntimeException('Cannot insert ' . $model::class . " {$id}: a record with this id exists. Use save() or update().");
    }

    /**
     * A plain model whose string id is empty (or not set) gets a UUID v4 before its first write,
     * as a class-backed type gets its id: the storage gives only auto-increment numbers.
     */
    private function giveStringId(Model $model, ModelMetadata $meta): void
    {
        if (!self::hasStringId($meta)) {
            return;
        }
        $prop = new \ReflectionProperty($model, $meta->idField);
        if ($prop->isInitialized($model) && !self::emptyId($model->{$meta->idField})) {
            return;
        }
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $model->{$meta->idField} = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * #[Timestamps] on a plain model: the created property (createdAt or created_at) when it is
     * empty, the updated one (updatedAt or updated_at) always, each where the model has it, as
     * the property's type takes the time: a date, 'Y-m-d H:i:s' text or the Unix time.
     */
    private function stamp(Model $model, ModelMetadata $meta): void
    {
        if (!$meta->hasTimestamps) {
            return;
        }
        $now = new \DateTimeImmutable(); // clock: stamp
        foreach ([[Timestamps::CREATED_NAMES, false], [Timestamps::UPDATED_NAMES, true]] as [$names, $always]) {
            $name = Timestamps::propertyOf($model::class, $names);
            if ($name === null) {
                continue;
            }
            $prop = new \ReflectionProperty($model, $name);
            if (!$prop->isPublic() || $prop->isStatic() || $prop->isReadOnly()) {
                continue;
            }
            if (!$always && $prop->isInitialized($model) && $model->{$name} !== null && $model->{$name} !== '' && $model->{$name} !== 0) {
                continue;
            }
            $type = $prop->getType();
            $kind = $type === null ? 'mixed' : ($type instanceof \ReflectionNamedType ? $type->getName() : null);
            $value = match ($kind) {
                'string', 'mixed' => $now->format('Y-m-d H:i:s'),
                'int' => $now->getTimestamp(),
                \DateTimeImmutable::class, \DateTimeInterface::class => $now, // stored as text (DateTimeTransformer)
                default => null, // \DateTime and others: no value that is stored and read back
            };
            if ($value !== null) {
                $model->{$name} = $value;
            }
        }
    }

    /**
     * Update an existing model. Throws if ID is empty.
     * Use this when you explicitly want UPDATE behavior (not upsert).
     *
     * @throws \LogicException for an object loaded read-only (findAs(), queryAs())
     */
    public function update(Model $model, bool $validate = true, array $rules = [], ?string $scenario = null): void
    {
        $this->assertWritable($model);
        $meta = ModelMetadata::for($model::class);
        $def = $this->classType($meta);
        if ($def === null) {
            $this->stamp($model, $meta); // a class-backed type stores what its type says
        }
        if ($def !== null) {
            $this->writeClassType($model, $meta, $def, 'update', $validate, $rules, $scenario);

            return;
        }

        if ($validate) {
            $this->validateModel($model, $rules, $scenario);
        }

        $driver = $this->resolveDriver($meta->storage);
        $data = $this->canonicalModel($meta, $this->modelData($meta, $model));
        $id = $data[$meta->idField] ?? null;

        if (self::emptyId($id)) {
            throw new \RuntimeException("Cannot update model without an ID. Use insert() for new records.");
        }
        if (!Writes::allowed($meta->storage, $meta->table, (string) $id, 'save')) {
            return;
        }

        $this->guardedModel($meta, $data, fn () => $driver->save($meta->table, $id, $data, $meta->idField));
        $this->reportWrite($meta->storage, $meta->table, (string) $id);
    }

    /**
     * Delete a model by class+ID or by model instance.
     *
     * @param class-string<Model>|Model $modelClassOrInstance
     * @throws \LogicException for an object loaded read-only (findAs(), queryAs())
     */
    public function delete(string|Model $modelClassOrInstance, string|int|null $id = null): void
    {
        if ($modelClassOrInstance instanceof Model) {
            $this->assertWritable($modelClassOrInstance);
            $meta = ModelMetadata::for($modelClassOrInstance::class);
            $driver = $this->resolveDriver($meta->storage);
            $data = $modelClassOrInstance->toArray();
            $modelId = $data[$meta->idField] ?? throw new \RuntimeException("Model missing ID field [{$meta->idField}].");
            if (!Writes::allowed($meta->storage, $meta->table, (string) $modelId, 'delete')) {
                return;
            }
            $driver->delete($meta->table, $modelId, $meta->idField);
            $this->reportWrite($meta->storage, $meta->table, (string) $modelId);
            return;
        }

        // Original path: class + ID
        if ($id === null) {
            throw new \RuntimeException('ID is required when deleting by class name.');
        }
        $meta = ModelMetadata::for($modelClassOrInstance);
        if (!Writes::allowed($meta->storage, $meta->table, (string) $id, 'delete')) {
            return;
        }
        $driver = $this->resolveDriver($meta->storage);
        $driver->delete($meta->table, $id, $meta->idField);
        $this->reportWrite($meta->storage, $meta->table, (string) $id);
    }

    private static function emptyId(mixed $id): bool
    {
        return $id === null || $id === '' || $id === 0 || $id === '0';
    }

    /** Sets the id the storage generated for the model just inserted, if it gave one. */
    private function takeInsertId(StorageDriver $driver, ModelMetadata $meta, Model $model): void
    {
        $newId = $driver->lastInsertId();
        if ($newId !== '' && $newId !== 0) {
            $model->{$meta->idField} = is_int($newId) ? $newId : (is_numeric($newId) ? (int) $newId : $newId);
        }
    }

    /**
     * A save, insert or update of a class-backed type, as saveType() writes its record: the
     * type's validation (its rules, a translatable field per locale, unique fields per locale,
     * bounded columns) plus the class's own (scenario rules, rules()), the values as saveType()
     * stores them, and nothing else: only the id and the type's fields are written, so the
     * columns the class does not declare (Folio's _version, _publish_at, …) stay as stored.
     * An empty string id gets the id Folio gives a new record (32 hex characters).
     *
     * @param 'save'|'insert'|'ignore'|'update' $mode 'ignore': insert() that skips an id that exists
     * @return bool false only for a skipped duplicate (mode 'ignore')
     */
    private function writeClassType(Model $model, ModelMetadata $meta, TypeDefinition $def, string $mode, bool $validate, array $rules, ?string $scenario): bool
    {
        $values = $this->classTypeValues($model, $def);
        $dateKey = $this->changeDateOf($def);
        if ($dateKey !== null) {
            // A first write gets now; a save of a stored record decides on what is stored, below. (A
            // class has no property for the system key: nothing is given, so nothing is kept.)
            $values[$dateKey] = $this->changeDateFor($def, $dateKey, null, null, true);
        }
        $record = new DynamicRecord($def, $values);
        $driver = $this->resolveDriver($def->storage);

        if ($validate) {
            $this->validateDynamicRecord($record, $rules, $model, $this->classRules($model, $meta, $scenario));
        }

        $id = $record->toArray()[$def->idField] ?? null;
        $given = !self::emptyId($id);
        if (!$given) {
            if ($mode === 'update') {
                throw new \RuntimeException("Cannot update model without an ID. Use insert() for new records.");
            }
            if (self::hasStringId($meta)) {
                $id = bin2hex(random_bytes(16));
                $model->{$def->idField} = $id;
                $record->set($def->idField, $id);
            }
        }
        if (!Writes::allowed($def->storage, $def->table, self::emptyId($id) ? null : (string) $id, 'save')) {
            return true; // as if written, also for an id that is stored (ruling R9)
        }
        $inserting = $mode === 'insert' || $mode === 'ignore';
        if ($inserting && $given && $driver->findOne($def->table, $id, $def->idField) !== null) {
            return $this->duplicateId($model, $id, $mode === 'ignore');
        }

        $versionField = $this->versionFieldOf($def);
        $stored = null;
        $held = false;
        if ($dateKey !== null && $versionField === null && !$inserting && !self::emptyId($id)) {
            $stored = $driver->findOne($def->table, $id, $def->idField);
            $held = true;
            $record->set($dateKey, $this->changeDateFor($def, $dateKey, null, $stored, $stored === null || $this->contentChanged($def, $this->storageData($record, $stored, $held), $stored, '')));
        }
        $data = $this->storageData($record, $stored, $held);
        $written = true;
        $this->guarded($record, function () use ($driver, $def, $id, &$data, $versionField, $inserting, $given, $dateKey, &$written): void {
            if ($inserting && $given && $driver instanceof InsertsNew) {
                // Checked again in the write itself: a writer in between is a duplicate, not an overwrite.
                $written = $driver->insertNew($def->table, $this->settled($def, $versionField === null ? $data : [...$data, $versionField => 1]), $def->idField);

                return;
            }
            if (self::emptyId($id)) {
                // An auto-increment id: the storage gives it (a first write, version 1).
                $driver->save($def->table, 0, $this->settled($def, $versionField === null ? $data : [...$data, $versionField => 1]), $def->idField);

                return;
            }
            if ($versionField !== null) {
                $this->saveClassBumped($driver, $def, $id, $data, $versionField, $dateKey);

                return;
            }
            $driver->save($def->table, $id, $this->settled($def, $data), $def->idField);
        });
        if (!$written) {
            return $this->duplicateId($model, $id, $mode === 'ignore');
        }
        // The model holds what was stored, as a saved record does (holdStored()).
        foreach ($this->cleanedChanges($def, $values) as $name => $value) {
            $model->{$name} = $value;
        }

        if (self::emptyId($id)) {
            $this->takeInsertId($driver, $meta, $model);
        }
        $this->forgetSkipped($model, array_keys($values));
        $this->wroteModel($meta, $model);

        return true;
    }

    /**
     * A class-backed save of a type with a version field: its fields written over the stored record
     * (the other columns kept) with the stored version + 1 when a value differs (contentChanged()),
     * else with the stored version; checked in the write (ConditionalUpdates) and tried again when
     * another save got in between; a first write is version 1. As saveBumped(), a record busy on
     * every try is written anyway.
     *
     * @param array<string, mixed> $data
     */
    private function saveClassBumped(StorageDriver $driver, TypeDefinition $def, string|int $id, array &$data, string $versionField, ?string $dateKey = null): void
    {
        for ($attempt = 1; ; $attempt++) {
            $stored = $driver->findOne($def->table, $id, $def->idField);
            $value = $stored[$versionField] ?? null;
            $current = $value === null || $value === '' ? null : (int) $value;
            $changed = $stored === null || $this->contentChanged($def, $data, $stored, $versionField);
            if ($dateKey !== null) {
                $data[$dateKey] = $this->changeDateFor($def, $dateKey, null, $stored, $changed);
            }
            // Unchanged: the stored version stays (none stays none).
            $version = $changed ? [$versionField => ($current ?? 0) + 1] : ($current === null ? [] : [$versionField => $current]);
            if ($stored === null || !$driver instanceof ConditionalUpdates || $attempt >= self::BUMP_ATTEMPTS) {
                $driver->save($def->table, $id, $this->storageValuesOf($def, [...$data, ...$version], $id, $stored, true), $def->idField);

                return;
            }
            $fields = array_diff_key($this->storageValuesOf($def, [...$data, ...$version], $id, $stored, true), [$def->idField => true]);
            if ($driver->updateIfVersion($def->table, $id, $fields, $versionField, $current, $def->idField)) {
                return;
            }
        }
    }

    /**
     * The values a class-backed model writes: its id and the type's fields, as the properties
     * hold them (a property that is no field is no column).
     *
     * @return array<string, mixed>
     */
    private function classTypeValues(Model $model, TypeDefinition $def): array
    {
        $vars = get_object_vars($model); // public, initialized properties (called from outside the class)
        $skipped = $this->skipped !== null && isset($this->skipped[$model]) ? $this->skipped[$model] : [];
        $values = [];
        foreach ([$def->idField, ...array_keys($def->fields)] as $name) {
            if (!array_key_exists($name, $vars)) {
                continue;
            }
            if (array_key_exists($name, $skipped) && $skipped[$name] === [true, $vars[$name]]) {
                continue; // the read could not take the stored value and the code left the default: keep what is stored
            }
            $values[$name] = $vars[$name];
        }

        return $values;
    }

    /**
     * Per model read by hydrate(), the fields whose stored value the property could not take,
     * with the value the property was left with ([initialized, value]). A typed save writes
     * such a field only once the code changed it: else the default would replace the stored
     * value nobody looked at.
     *
     * @var \WeakMap<Model, array<string, array{bool, mixed}>>|null
     */
    private ?\WeakMap $skipped = null;

    /** @param list<string> $written fields a save wrote: from now on the property's value is what is stored */
    private function forgetSkipped(Model $model, array $written): void
    {
        if ($this->skipped === null || !isset($this->skipped[$model])) {
            return;
        }
        $left = array_diff_key($this->skipped[$model], array_flip($written));
        if ($left === []) {
            unset($this->skipped[$model]);
        } else {
            $this->skipped[$model] = $left;
        }
    }

    /**
     * The class's own rules, added to its type's: the #[Validate] rules for the scenario (as
     * validateModel() takes them, so `on:` rules apply) and rules().
     *
     * @return array<string, list<mixed>>
     */
    private function classRules(Model $model, ModelMetadata $meta, ?string $scenario): array
    {
        $rules = $scenario !== null ? $meta->validationRulesForScenario($scenario) : $meta->validationRules;
        if (method_exists($model, 'rules')) {
            foreach ($model->rules() as $name => $fieldRules) {
                $rules[$name] = [...($rules[$name] ?? []), ...(array) $fieldRules];
            }
        }

        return $rules;
    }

    /** Whether the model's id property holds a string (Folio's ids), not an auto-increment number. */
    private static function hasStringId(ModelMetadata $meta): bool
    {
        return IdKind::ofModel($meta->modelClass, $meta->idField) === IdKind::String;
    }

    /** @var array<class-string, array<string, ?\ReflectionType>> */
    private array $propertyTypes = [];

    /**
     * A model from a stored row. An ordinary model is filled as it is; a class-backed type
     * reads what its type stores: a translatable field's locale map (JSON text on SQL) as an
     * array, and numbers and yes/no (text on JSON storage, integers on SQL) as the property's
     * type, and an array field's JSON text (SQL) as an array. A NULL a property cannot take
     * leaves its default; so does any value it cannot take (but text an array property cannot
     * take throws UnreadableValue: its default would lose a list), and a typed save then keeps the
     * stored value until the code sets the property (see $skipped).
     *
     * @param array<string, mixed> $data
     */
    private function hydrate(ModelMetadata $meta, ?TypeDefinition $def, array $data): Model
    {
        $model = new ($meta->modelClass)();
        if ($def === null) {
            $model->fill($data);

            return $model;
        }

        $types = $this->propertyTypes[$meta->modelClass] ??= $this->publicPropertyTypes($meta->modelClass);
        $translatable = array_flip($def->translatableFields());
        $skipped = [];
        foreach ($data as $name => $value) {
            if (!array_key_exists($name, $types)) {
                continue;
            }
            if (isset($meta->transformers[$name])) {
                $value = $meta->transformers[$name]->fromStorage($value);
            }
            if (isset($translatable[$name]) && is_string($value)) {
                $map = LocaleValue::map($value, $def->locales);
                $value = $map === [$def->locales->default => $value] ? $value : $map;
            }
            if ($value === 'null' && self::takesArray($types[$name])) {
                $value = null; // JSON null: an array field with no value
            }
            [$assign, $converted] = self::asPropertyType($types[$name], $value);
            if ($assign) {
                $model->{$name} = $converted;
            } elseif (self::losesAList($types[$name], $value)) {
                $id = $data[$meta->idField] ?? null;
                throw new UnreadableValue($def->key, $name, is_scalar($id) ? (string) $id : null, $meta->modelClass . '::$' . $name);
            } else {
                $skipped[] = $name;
            }
        }
        if ($skipped !== []) {
            $vars = get_object_vars($model);
            $this->skipped ??= new \WeakMap();
            $this->skipped[$model] = array_combine($skipped, array_map(
                static fn (string $name): array => [array_key_exists($name, $vars), $vars[$name] ?? null],
                $skipped,
            ));
        }

        return $model;
    }

    /** @return array<string, ?\ReflectionType> */
    private function publicPropertyTypes(string $class): array
    {
        $types = [];
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            if (!$prop->isStatic() && !$prop->isReadOnly()) {
                $types[$prop->getName()] = $prop->getType();
            }
        }

        return $types;
    }

    /**
     * A stored value as the property's type: whether to assign it, and the value. A value the
     * type takes is assigned as it is; else it is converted where that is lossless (numeric
     * text to a number, a number to text, '0', 'false' and '' to false, JSON text of an array
     * to the array). A value that cannot be converted (text in a number field, 4.5 for an int)
     * leaves the property's default, as a NULL the property cannot take does: one odd row
     * never breaks a read the type would make.
     *
     * @return array{bool, mixed}
     */
    private static function asPropertyType(?\ReflectionType $type, mixed $value): array
    {
        if ($type === null) {
            return [true, $value];
        }
        $names = $type instanceof \ReflectionUnionType
            ? array_map(static fn (\ReflectionType $t): string => $t instanceof \ReflectionNamedType ? $t->getName() : '', $type->getTypes())
            : [$type instanceof \ReflectionNamedType ? $type->getName() : ''];
        if ($value === null) {
            return $type->allowsNull() ? [true, null] : [false, null];
        }
        if (in_array('mixed', $names, true) || self::takes($names, $value)) {
            return [true, $value];
        }
        foreach ($names as $name) {
            $converted = match ($name) {
                'int' => is_numeric($value) && (float) $value == (int) $value ? (int) $value : (is_bool($value) ? (int) $value : null),
                'float' => is_numeric($value) ? (float) $value : null,
                'bool' => is_scalar($value) ? !in_array(is_string($value) ? strtolower(trim($value)) : $value, ['0', 'false', '', 0, 0.0], true) : null,
                'string' => is_int($value) || is_float($value) ? (string) $value : null,
                // SQL storage holds an array field (assets, blocks, a multiple relation) as JSON text
                'array' => is_string($value) && is_array($decoded = json_decode($value, true)) ? $decoded : null,
                default => null,
            };
            if ($converted !== null) {
                return [true, $converted];
            }
        }
        if ($value === '') {
            return self::asPropertyType($type, null); // an empty number field: as NULL
        }

        return [false, null];
    }

    /**
     * Whether a value an `array` property cannot take holds data that its default would lose: any
     * value but null and '' (since 0.77 such a read throws UnreadableValue instead of skipping;
     * JSON "null" was read as null before).
     */
    private static function losesAList(?\ReflectionType $type, mixed $value): bool
    {
        return $value !== null && $value !== '' && self::takesArray($type);
    }

    /** Whether the property's type (or one in its union) is array. */
    private static function takesArray(?\ReflectionType $type): bool
    {
        if ($type === null) {
            return false;
        }
        $names = $type instanceof \ReflectionUnionType
            ? array_map(static fn (\ReflectionType $t): string => $t instanceof \ReflectionNamedType ? $t->getName() : '', $type->getTypes())
            : [$type instanceof \ReflectionNamedType ? $type->getName() : ''];

        return in_array('array', $names, true);
    }

    /** @param list<string> $names whether a property of these built-in types takes $value as it is */
    private static function takes(array $names, mixed $value): bool
    {
        $kind = match (true) {
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_bool($value) => 'bool',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => null,
        };
        if ($kind === null) {
            foreach ($names as $name) {
                if ($name !== '' && $value instanceof $name) {
                    return true;
                }
            }

            return false;
        }

        return in_array($kind, $names, true)
            || ($kind === 'int' && in_array('float', $names, true))
            || ($kind === 'bool' && (in_array('true', $names, true) && $value === true || in_array('false', $names, true) && $value === false));
    }

    /**
     * Find a single dynamic record by type and ID. In a preview with a stand-in for this type and
     * id (RenderContext::standingIn(), since 0.103.0) it is that record instead (standIn()).
     */
    public function findType(string $type, string $id): ?DynamicRecord
    {
        return $this->standIn($type, $id) ?? $this->findIn($this->requireTypeRegistry()->get($type), $id);
    }

    /**
     * The record the current preview reads instead of the stored $type $id
     * (RenderContext::standingIn()): a copy of it, with $id as its id when it has none, so a
     * render that changes what it read never changes the stand-in. The copy is shallow: a
     * record's values are arrays and scalars, which copy on write, so give standingIn() a fresh
     * record (as Folio's settings preview does), not one the caller keeps changing. Null where
     * the current context has no stand-in for them, and outside every render (a script reads
     * what is stored).
     *
     * findType() and LiveContent::find() read it before they ask the storage, so every driver
     * gives the same answer without knowing about previews. findIn() (a definition built in code:
     * a check before a write, the publish state) and queries read what is stored. A stand-in is not
     * reported as a read (DataObserver, captureReads()): nothing was read from a storage.
     *
     * @since 0.103.0
     *
     * @throws \LogicException when the stand-in is not a DynamicRecord of $type with $id (or no id)
     */
    public function standIn(string $type, string $id): ?DynamicRecord
    {
        $record = Contexts::peek()?->get(StandIns::class)?->for($type, $id);
        if ($record === null) {
            return null;
        }
        if (!$record instanceof DynamicRecord || $record->getType()->key !== $type) {
            $given = $record instanceof DynamicRecord ? "a record of type '{$record->getType()->key}'" : get_debug_type($record);
            throw new \LogicException("The stand-in for {$type} {$id} must be a DynamicRecord of type '{$type}', got {$given} (RenderContext::standingIn()).");
        }
        $given = $record->getId();
        if ($given !== null && $given !== $id) {
            throw new \LogicException("The stand-in for {$type} {$id} holds the id '{$given}' (RenderContext::standingIn()).");
        }
        $copy = clone $record;
        if ($given === null) {
            $copy->set($record->getType()->idField, $id);
        }

        return $copy;
    }

    /**
     * Find a record of a given definition (e.g. one built in code, such as a
     * shadow table) without going through the registry.
     */
    public function findIn(TypeDefinition $typeDef, string|int $id): ?DynamicRecord
    {
        $data = $this->resolveDriver($typeDef->storage)->findOne($typeDef->table, $id, $typeDef->idField);
        $this->reportRead($typeDef->storage, $typeDef->table, (string) $id);

        return $data === null ? null : $this->recordOf($typeDef, $data);
    }

    /**
     * A row as a driver returned it, as the record a read gives: the value of a field that holds
     * a list (FieldKinds::holdsList(): tags, a multiple relation, a multiple asset) as a list when
     * a SQL driver returned it as JSON text, so every storage reads the same shape (the JSON
     * driver's). Anything else stays as stored (a text field holding "[…]" stays text; blocks and
     * translatable maps are read by their own values). Every typed read (findIn(), findType(),
     * queryType()/queryIn(), the records updateWhen()/deleteWhen() return) goes through it.
     *
     * @param array<string, mixed> $row
     * @since 0.101.0
     */
    public function recordOf(TypeDefinition $def, array $row): DynamicRecord
    {
        $kinds = $this->fieldKinds();
        foreach ($def->fields as $name => $field) {
            $value = $row[$name] ?? null;
            if (!is_string($value) || $value === '' || $value[0] !== '[' || $field->translatable || !$kinds->holdsList($field)) {
                continue;
            }
            $decoded = json_decode($value, true);
            if (is_array($decoded) && array_is_list($decoded)) {
                $row[$name] = $decoded;
            }
        }

        return DynamicRecord::fromArray($def, $row);
    }

    /**
     * Start a query for a dynamic type.
     */
    public function queryType(string $type): QueryBuilder
    {
        return $this->queryIn($this->requireTypeRegistry()->get($type));
    }

    public function queryIn(TypeDefinition $typeDef): QueryBuilder
    {
        return QueryBuilder::forType($this->resolveDriver($typeDef->storage), $typeDef, $this);
    }

    /**
     * Save a dynamic record.
     *
     * Unique fields: validation checks them (Unique), and the storage guards them whether
     * validated or not (the unique index on a storage with UniqueIndexes; translatable fields and
     * other storages are checked in the save, under the type's lock where the storage has one,
     * ExclusiveWrites). A duplicate is a ValidationException
     * with validation.unique on the field ("field.locale" for another locale's value).
     *
     * Once written, the record holds what was stored: the rich text the write cleaned is put back
     * on it (holdStored(), since 0.93.1), as saveTypeIfVersion() and a class-backed save do.
     *
     * @throws ValidationException (nothing saved)
     */
    public function saveType(DynamicRecord $record, bool $validate = true, array $rules = []): void
    {
        $typeDef = $record->getType();

        if ($validate) {
            $this->validateDynamicRecord($record, $rules);
        }

        $driver = $this->resolveDriver($typeDef->storage);
        $id = $record->getId();

        if ($id === null) {
            throw new \RuntimeException("DynamicRecord must have an ID ({$typeDef->idField}) before saving.");
        }
        if (!Writes::allowed($typeDef->storage, $typeDef->table, (string) $id, 'save')) {
            return;
        }

        $versionField = $this->versionFieldOf($typeDef);
        $dateKey = $this->changeDateOf($typeDef);
        $restore = self::keyRestorer($record, $dateKey);
        try {
            if ($versionField === null && $dateKey !== null && $this->datesFromStore($record->get($dateKey))) {
                // A save that changes nothing keeps the stored date (an unchanged record is written to
                // the same bytes). The read and the write run under the type's lock off SQL, as the
                // backfill's locked write does (on SQL it is one conditional statement).
                $step = function () use ($driver, $record, $typeDef, $id, $dateKey): void {
                    $stored = $driver->findOne($typeDef->table, $id, $typeDef->idField);
                    $changed = $stored === null || $this->contentChanged($typeDef, $this->storageData($record, $stored, true), $stored, '');
                    $record->set($dateKey, $this->changeDateFor($typeDef, $dateKey, $record->get($dateKey), $stored, $changed));
                    $this->guarded($record, fn () => $driver->save($typeDef->table, $id, $this->storageData($record, $stored, true), $typeDef->idField));
                };
                $driver instanceof ExclusiveWrites && !$driver instanceof RunsSql ? $driver->exclusive($typeDef->table, $step) : $step();
            } elseif ($versionField === null) {
                if ($dateKey !== null) {
                    $record->set($dateKey, $this->changeDateFor($typeDef, $dateKey, $record->get($dateKey), null, true));
                }
                $this->guarded($record, fn () => $driver->save($typeDef->table, $id, $this->storageData($record), $typeDef->idField));
            } else {
                $this->guarded($record, fn () => $this->saveBumped($driver, $record, $id, $versionField, $dateKey));
            }
        } catch (\Throwable $e) {
            $restore();
            throw $e;
        }
        $this->holdStored($record);
        $this->reportWrite($typeDef->storage, $typeDef->table, (string) $id);
    }

    /**
     * Whether a value $data writes differs from the stored row: the keys written, but the id, the
     * version field and the type's other keys that are no content (VersionFields::nonContent()).
     * Compared as stored, the same on every driver: JSON text decoded, empty values (null, '', an
     * empty list) alike, numbers of number fields by value, yes/no fields by their truth, other
     * scalars as text.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stored
     */
    private function contentChanged(TypeDefinition $def, array $data, array $stored, string $versionField): bool
    {
        // $data is cleaned (storageValues()); a row stored before 0.93.0 holds its rich text as it
        // was given: the same text cleaned is no change (0.93.1). Cleaned only when it differs.
        return $this->differs($def, $data, $stored, $versionField)
            && $this->differs($def, $data, $this->cleaning()->apply($def, $stored), $versionField);
    }

    /**
     * contentChanged() without the second look.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stored
     */
    private function differs(TypeDefinition $def, array $data, array $stored, string $versionField): bool
    {
        // The change date (ChangeDates) is no content: it follows whether the rest changed. Nor is
        // the search text (SearchTexts, 0.95): it follows the fields, and one a rebuild has not
        // written yet is no change.
        $skip = array_flip([$def->idField, $versionField, ChangeDates::FIELD, SearchTexts::FIELD, ...($this->versionFields?->nonContent($def) ?? [])]);
        foreach (array_diff_key($data, $skip) as $key => $value) {
            $kind = isset($def->fields[$key]) ? $this->fieldKinds()->columnKindOf($def->fields[$key]) : null;
            if (self::asStored($value, $kind) !== self::asStored($stored[$key] ?? null, $kind)) {
                return true;
            }
        }

        return false;
    }

    /** A value as contentChanged() compares it. */
    private static function asStored(mixed $value, ?ColumnKind $kind): mixed
    {
        if (is_string($value) && $value !== '' && ($value[0] === '[' || $value[0] === '{')) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : $value;
        }
        if ($kind === ColumnKind::Boolean) {
            return in_array($value, [true, 1, '1'], true);
        }
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_array($value)) {
            $value = array_map(static fn (mixed $item): mixed => self::asStored($item, null), $value);
            if (!array_is_list($value)) {
                ksort($value);
            }

            return $value;
        }
        if ($kind === ColumnKind::Number && is_numeric($value)) {
            return (float) $value;
        }

        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string) $value,
            default => $value,
        };
    }

    /** How often a bumping save tries the stored version + 1 before it writes over a busy record. */
    private const int BUMP_ATTEMPTS = 3;

    /**
     * saveType() of a type with a version field (VersionFields): written as the stored version + 1
     * when a written value differs from the stored one (contentChanged()), else with the stored
     * version; checked in the write (VersionedStorage) and tried again when another save got in
     * between; the record holds the version written. A record saved by others on every try is
     * written anyway (deciding on what is stored then): a save never fails for being busy.
     */
    private function saveBumped(StorageDriver $driver, DynamicRecord $record, string|int $id, string $versionField, ?string $dateKey): void
    {
        $def = $record->getType();
        $had = array_key_exists($versionField, $record->toArray());
        $before = $record->get($versionField);
        $given = $dateKey === null ? null : $record->get($dateKey);
        try {
            for ($attempt = 1; ; $attempt++) {
                $stored = $driver->findOne($def->table, $id, $def->idField);
                $current = (int) ($stored[$versionField] ?? 0);
                $changed = $stored === null || $this->contentChanged($def, $this->storageData($record, $stored, true), $stored, $versionField);
                $record->set($versionField, $changed ? $current + 1 : $current);
                if ($dateKey !== null) {
                    // The date moves with the version: a save that keeps the version keeps the date.
                    $record->set($dateKey, $this->changeDateFor($def, $dateKey, $given, $stored, $changed));
                }
                if (!$driver instanceof VersionedStorage || $attempt >= self::BUMP_ATTEMPTS) {
                    $driver->save($def->table, $id, $this->storageData($record, $stored, true), $def->idField);

                    return;
                }
                if ($driver->saveIfVersion($def->table, $id, $this->storageData($record, $stored, true), $versionField, $current, $def->idField)) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            $had ? $record->set($versionField, $before) : $record->remove($versionField);
            throw $e;
        }
    }

    /**
     * Save a dynamic record only if its stored version is still $expected (compare-and-set):
     * the record is written with $versionField = $next (default $expected + 1), and of two
     * writers holding the same version exactly one gets through. A missing or empty stored
     * version counts as 0; a record not stored yet is inserted when $expected is 0.
     *
     * Atomic on every built-in driver (VersionedStorage). Any other driver gets a plain
     * read, compare and write, which is not (an E_USER_NOTICE says so, once per driver class).
     * SQL drivers match only a canonical integer string as the stored version ('5', not '05').
     *
     * @return bool false when someone else saved in between: nothing was written and the
     *              record's version is left as it was (removed again if it had none)
     * @throws ValidationException when $validate and the record fails its rules (nothing saved)
     */
    public function saveTypeIfVersion(DynamicRecord $record, int $expected, ?int $next = null, string $versionField = '_version', bool $validate = true, array $rules = []): bool
    {
        $typeDef = $record->getType();
        if ($validate) {
            $this->validateDynamicRecord($record, $rules);
        }
        $id = $record->getId() ?? throw new \RuntimeException("DynamicRecord must have an ID ({$typeDef->idField}) before saving.");
        $driver = $this->resolveDriver($typeDef->storage);

        if (!Writes::allowed($typeDef->storage, $typeDef->table, (string) $id, 'save')) {
            // As if written: the record holds the version a write gives it (ruling R9). Under
            // Refuse the check throws before the record is touched.
            $record->set($versionField, $next ?? $expected + 1);

            return true;
        }
        $had = array_key_exists($versionField, $record->toArray());
        $before = $record->get($versionField);
        $record->set($versionField, $next ?? $expected + 1);
        // The date moves with the version: a write that keeps the version (a publish of unchanged
        // content) keeps the date the record was loaded with, which the version check holds as stored.
        $dateKey = $this->changeDateOf($typeDef);
        $unstamp = self::keyRestorer($record, $dateKey);
        if ($dateKey !== null) {
            $kept = ($next ?? $expected + 1) === $expected ? [$dateKey => $record->get($dateKey)] : null;
            $record->set($dateKey, $this->changeDateFor($typeDef, $dateKey, $record->get($dateKey), $kept, $kept === null));
        }

        try {
            $written = $this->guarded($record, function () use ($driver, $typeDef, $id, $record, $versionField, $expected): bool {
                if ($driver instanceof VersionedStorage) {
                    return $driver->saveIfVersion($typeDef->table, $id, $this->storageData($record), $versionField, $expected, $typeDef->idField);
                }
                self::noticeNotVersioned($driver);
                $stored = $driver->findOne($typeDef->table, $id, $typeDef->idField);
                $written = $stored === null ? $expected === 0 : (int) ($stored[$versionField] ?? 0) === $expected;
                if ($written) {
                    $driver->save($typeDef->table, $id, $this->storageData($record, $stored, true), $typeDef->idField);
                }

                return $written;
            });
        } catch (\Throwable $e) {
            $had ? $record->set($versionField, $before) : $record->remove($versionField);
            $unstamp();
            throw $e;
        }

        if (!$written) {
            $had ? $record->set($versionField, $before) : $record->remove($versionField);
            $unstamp();
        } else {
            $this->holdStored($record);
            $this->reportWrite($typeDef->storage, $typeDef->table, (string) $id);
        }

        return $written;
    }

    /** Reports a model write with the id it has now (null when the storage gave none). */
    private function wroteModel(ModelMetadata $meta, Model $model): void
    {
        if ($this->observer === null) {
            return;
        }
        $id = $model->toArray()[$meta->idField] ?? null;
        $this->reportWrite($meta->storage, $meta->table, (is_int($id) || is_string($id)) && $id !== 0 && $id !== '0' ? $id : null);
    }

    /**
     * After a typed write (0.93.1): the values the write cleaned (cleaning()) put back on the
     * record, so it holds what was stored and a caller that compares or publishes it next
     * (Publisher) sees the stored text. Only the values the cleaner changed; nothing else on the
     * record changes.
     */
    private function holdStored(DynamicRecord $record): void
    {
        foreach ($this->cleanedChanges($record->getType(), $record->toArray()) as $key => $value) {
            $record->set($key, $value);
        }
    }

    /**
     * The keys of $given whose value cleaning() changes, with the cleaned value in the shape given:
     * a value given as JSON text (a translatable field a SQL driver read back) stays JSON text.
     *
     * @param array<string, mixed> $given
     * @return array<string, mixed>
     */
    private function cleanedChanges(TypeDefinition $def, array $given): array
    {
        $changes = [];
        foreach ($this->cleaning()->apply($def, $given) as $key => $value) {
            $was = $given[$key] ?? null;
            if ($value === $was) {
                continue;
            }
            if (is_string($was) && is_array($value)) {
                if (json_decode($was, true) === $value) {
                    continue;
                }
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            $changes[$key] = $value;
        }

        return $changes;
    }

    /**
     * @param array<string, mixed>|null $stored the stored row, when the caller read it already
     * @return array<string, mixed>
     */
    private function storageData(DynamicRecord $record, ?array $stored = null, bool $held = false): array
    {
        $def = $record->getType();
        $data = $record->toArray();

        return $this->storageValuesOf($def, $data, $data[$def->idField] ?? null, $stored, $held);
    }

    /**
     * A row of this type as it is written, the same whoever saves it (Folio, the CLI, a script),
     * so an unchanged record is written to the same bytes:
     * - first cleaned (cleaning(), since 0.93.0): rich text (every locale of a translatable field)
     *   through htmlCleaner(), and the system keys packages register; idempotent, so clean values
     *   keep their bytes;
     * - the keys in the type's field order, then the system keys (the id field when it is no
     *   field, then the keys starting with "_", in their given order but the change date last,
     *   ChangeDates::FIELD, since 0.84), then any other key in its
     *   given order; no key is dropped;
     * - a list field (FieldKinds::list(), or listWhen() for its config: a multiple relation or
     *   asset, since 0.89) holds a list, also when given as JSON text or a comma string; a number
     *   field's numeric text is a number (int when whole); a yes/no field's
     *   '1'/'0'/1/0/'true'/'false' is a bool. A value that does not convert stays as it is, and so
     *   does a translatable field (a map per locale) and one the type transforms itself;
     * - an empty string in a number, yes/no or date field is NULL (those columns hold no empty
     *   text), and so is an empty unique value (NULL is never a duplicate in a unique index, ''
     *   would be); other empty text stays ''.
     * - for a type that keeps a search text (searchTexts()->applies(), since 0.95.0) the search
     *   text (SearchTexts::FIELD), made from the values: when $data carries none of the keys it is
     *   made of (SearchTexts::sources()) it is left as given (or out); when it carries some but not
     *   all and holds the id, the stored record is read and $data laid over it first (a record not
     *   stored yet, or $data without an id, is made from $data alone: a partial write gives the id,
     *   as updateWhen(), updateFieldsIfVersion() and the like do). Left out on a storage whose
     *   table has no column for it yet (hasColumn(): before `preflow migrate`).
     * SQL storage stores a list as JSON text, as before. For callers writing rows to a driver
     * themselves (an import), as saveType() does.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function storageValues(TypeDefinition $def, array $data): array
    {
        return $this->storageValuesOf($def, $data, $data[$def->idField] ?? null);
    }

    /**
     * storageValues() of a write to the record $id, which a partial write's search text is merged
     * from (null: none; the text is made from $data alone).
     *
     * $stored is the row the caller has read already, so the merge does not read it again;
     * $held says the caller did read it, and null then means no row is stored (nothing is read
     * either). Without it the one read happens here, and only when the write carries some but
     * not all of the search text's sources: no write reads the row twice for its text. A concurrent write
     * between the caller's read and its own is not seen (updateWhen(), updateIf()): the words
     * follow the row as it was read, and the next save of the record corrects them.
     *
     * @param array<string, mixed> $data
     * @param ?array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function storageValuesOf(TypeDefinition $def, array $data, mixed $id, ?array $stored = null, bool $held = false): array
    {
        $data = $this->withSearchText($def, $this->converted($def, $data), $id, $stored, $held);

        return self::canonicalOrder($data, array_keys($def->fields), $def->idField);
    }

    /**
     * $data that storageValuesOf() has made already (a record's storageData(), with its search
     * text): cleaned and ordered again for the driver, the search text as it is, no read.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function settled(TypeDefinition $def, array $data): array
    {
        return self::canonicalOrder($this->converted($def, $data), array_keys($def->fields), $def->idField);
    }

    /**
     * $data with the search text of $def made (storageValues()), when the type keeps one.
     *
     * @param array<string, mixed> $data cleaned and converted (converted())
     * @param ?array<string, mixed> $stored the row the caller read (storageValuesOf())
     * @return array<string, mixed>
     */
    private function withSearchText(TypeDefinition $def, array $data, mixed $id, ?array $stored, bool $held): array
    {
        $search = $this->searchTexts();
        if (!$search->applies($def)) {
            return $data;
        }
        if (!$this->hasColumn($def, SearchTexts::FIELD)) {
            unset($data[SearchTexts::FIELD]); // a table migrate has not given the column yet

            return $data;
        }
        $sources = $search->sources($def);
        $carried = array_intersect_key(array_flip($sources), $data);
        if ($carried === []) {
            return $data;
        }
        $values = $data;
        if (count($carried) < count($sources) && ($held || ((is_string($id) || is_int($id)) && !self::emptyId($id)))) {
            if (!$held) {
                $stored = $this->resolveDriver($def->storage)->findOne($def->table, $id, $def->idField);
            }
            if ($stored !== null) {
                $values = array_replace($this->converted($def, $stored), $data);
            }
        }
        $data[SearchTexts::FIELD] = $search->of($def, $values);

        return $data;
    }

    /**
     * $data cleaned (cleaning()) and each field's value converted as storageValues() stores it.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function converted(TypeDefinition $def, array $data): array
    {
        $data = $this->cleaning()->apply($def, $data);
        $kinds = $this->fieldKinds();
        foreach ($def->fields as $name => $field) {
            if (!array_key_exists($name, $data)) {
                continue;
            }
            $kind = $kinds->columnKindOf($field);
            if ($data[$name] === '') {
                if (in_array($kind, [ColumnKind::Number, ColumnKind::Boolean, ColumnKind::Date], true) || ($field->unique !== false && $kind !== ColumnKind::Text)) {
                    $data[$name] = null;
                }
                continue;
            }
            if ($field->translatable || isset($def->transformers[$name])) {
                continue;
            }
            $data[$name] = match (true) {
                $kinds->holdsList($field) => self::asList($data[$name]),
                $kind === ColumnKind::Number => self::asNumber($data[$name]),
                $kind === ColumnKind::Boolean => self::asBool($data[$name]),
                default => $data[$name],
            };
        }

        return $data;
    }

    /**
     * $data with the keys in $fields first (in that order), then $idField when it is none of them
     * and the keys starting with "_", then the rest; every group but the first in its given order.
     *
     * @param array<string, mixed> $data
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private static function canonicalOrder(array $data, array $fields, string $idField): array
    {
        $first = [];
        foreach ($fields as $name) {
            if (array_key_exists($name, $data)) {
                $first[$name] = $data[$name];
            }
        }
        $system = [];
        if (array_key_exists($idField, $data) && !array_key_exists($idField, $first)) {
            $system[$idField] = $data[$idField];
        }
        $rest = [];
        foreach ($data as $key => $value) {
            if (array_key_exists($key, $first) || array_key_exists($key, $system)) {
                continue;
            }
            if (is_string($key) && str_starts_with($key, '_')) {
                $system[$key] = $value;
            } else {
                $rest[$key] = $value;
            }
        }

        // The change date (0.84) always closes the system keys: one record, one layout, whoever wrote it.
        if (array_key_exists(ChangeDates::FIELD, $system)) {
            $date = $system[ChangeDates::FIELD];
            unset($system[ChangeDates::FIELD]);
            $system[ChangeDates::FIELD] = $date;
        }

        return $first + $system + $rest;
    }

    /**
     * A plain model's row in a stable key order: the fields of its metadata, then the rest.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function canonicalModel(ModelMetadata $meta, array $data): array
    {
        return self::canonicalOrder($data, array_map(strval(...), array_keys($meta->fields)), $meta->idField);
    }

    /** A list value as a list: JSON text of a list, or a legacy comma string ("a, b"); anything else as it is. */
    private static function asList(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        $text = trim($value);
        if ($text === '' || $text === 'null' || $text[0] === '{') {
            return $value;
        }
        if ($text[0] === '[') {
            $decoded = json_decode($text, true);

            return is_array($decoded) && array_is_list($decoded) ? $decoded : $value;
        }
        $parts = array_values(array_filter(array_map(trim(...), explode(',', $text)), static fn (string $part): bool => $part !== ''));

        return $parts === [] ? $value : $parts;
    }

    /** Numeric text as a number (an int when whole and in range, else a float); anything else as it is. */
    private static function asNumber(mixed $value): mixed
    {
        return Values\Core\NumberValue::number($value);
    }

    /** '1', '0', 1, 0, 'true' and 'false' as a bool; anything else as it is. */
    private static function asBool(mixed $value): mixed
    {
        return match ($value) {
            '1', 1, 'true' => true,
            '0', 0, 'false' => false,
            default => $value,
        };
    }

    /** @var array<class-string, true> driver classes already told about */
    private static array $noticedNotVersioned = [];

    /** Once per driver class: its version-checked saves are a read, compare and write, not atomic. */
    private static function noticeNotVersioned(StorageDriver $driver): void
    {
        $class = $driver::class;
        if (isset(self::$noticedNotVersioned[$class])) {
            return;
        }
        self::$noticedNotVersioned[$class] = true;
        trigger_error(
            "Storage driver {$class} does not implement Preflow\\Data\\VersionedStorage: saveTypeIfVersion() reads, compares and writes, which two concurrent saves can both pass.",
            E_USER_NOTICE,
        );
    }

    /**
     * Delete a dynamic record by type and ID.
     */
    public function deleteType(string $type, string|int $id): void
    {
        $this->deleteIn($this->requireTypeRegistry()->get($type), $id);
    }

    public function deleteIn(TypeDefinition $typeDef, string|int $id): void
    {
        if (!Writes::allowed($typeDef->storage, $typeDef->table, (string) $id, 'delete')) {
            return;
        }
        $this->resolveDriver($typeDef->storage)->delete($typeDef->table, $id, $typeDef->idField);
        $this->reportWrite($typeDef->storage, $typeDef->table, (string) $id);
    }

    /**
     * Counts on the row $id of a type in one step: inserts it as [$idField => $id] + $insert +
     * [$field => $by] when missing, restarts it when $reset matches (writes $reset->set and
     * $field = $by), else adds $by (see AtomicCounters::increment()). Returns the counter as read
     * right after the write. Writes the named columns only: no validation, no version bump.
     *
     * Atomic on a storage with AtomicCounters (the built-in drivers). On another, a read, an
     * addition and a write: under the type's lock when the storage has ExclusiveWrites, else
     * plainly, which is not atomic (two concurrent increments may count once).
     *
     * @param array<string, scalar|null> $insert the other columns of a new row
     * @param bool $accounting count under every write policy (Writes 'accounting', since 0.81.0):
     *                         for counts of work that really happens in a preview or an audit too
     *                         (the per-person AI limits); otherwise an 'increment' write
     * @throws \InvalidArgumentException when $insert names $field or the id, or $reset->set names $field
     * @throws \OverflowException when the count passes the 64-bit whole numbers (since 0.90; nothing is written)
     * @since 0.78
     */
    public function incrementIn(TypeDefinition $def, string|int $id, string $field, int $by, array $insert, ?CounterReset $reset = null, bool $accounting = false): int
    {
        $driver = $this->resolveDriver($def->storage);
        if (!Writes::allowed($def->storage, $def->table, (string) $id, $accounting ? 'accounting' : 'increment')) {
            $stored = $driver->findOne($def->table, $id, $def->idField)[$field] ?? null;

            return is_numeric($stored) ? (int) $stored : 0; // the counter as stored now: nothing counted
        }
        if ($driver instanceof AtomicCounters) {
            $value = $driver->increment($def->table, $id, $field, $by, $insert, $reset, $def->idField);
        } else {
            $step = static fn (): int => Counters::step($driver, $def->table, $id, $field, $by, $insert, $reset, $def->idField);
            $value = $driver instanceof ExclusiveWrites ? $driver->exclusive($def->table, $step) : $step();
        }
        $this->reportWrite($def->storage, $def->table, (string) $id);

        return $value;
    }

    /**
     * Writes $set to the record $id of $def only while $when holds on it: the conditional write
     * behind a token, a sign-in rotation or a code's use count, the same on every storage and under
     * every write policy.
     *
     * $set names the fields to write (only those; the other columns stay as stored): a value is
     * stored as saveType() stores it, an Add adds to the stored whole number (none counts from 0).
     * $when is a Condition on the stored record (see Condition for what each comparison reads), or
     * a function that builds it when the check runs: a condition on the time then reads it after
     * a lock was taken, not before waiting for it.
     *
     * Where writes run (WritePolicy::Allow): on a storage with ConditionalWrites (the SQL drivers)
     * one `UPDATE … WHERE id = ? AND (condition)` decides by its affected rows; on another storage
     * that runs SQL (RunsSql) DataManager compiles the same statement for its dialect
     * (Driver\ConditionCompiler) and runs it through execute(); on another the
     * record is read, Condition::holds() checks it and the record is written, under $lock (a
     * caller's own lock: it runs the step it is given and returns its result) or else under the
     * type's lock (ExclusiveWrites), else plainly, which is not atomic. Under Skip (a preview, an
     * audit) the condition is checked on the record as stored and nothing is written: true when it
     * holds, as if written (ruling R9), and the write is reported; under Refuse a write whose
     * condition holds throws WritesRefused (core). So a preview takes the path a visit takes.
     *
     * On the RunsSql path the read that confirms the write runs outside a transaction, at any
     * isolation level (the effect is bounded to that one record). MySQL's LENGTH() counts bytes,
     * so the connection must be utf8mb4 (the built-in driver sets it).
     *
     * It moves neither a version field (_version) nor the change date (ChangeDates): a caller
     * that wants them moved names them in $set.
     *
     * @param Condition|\Closure $when a Condition, or a function without parameters that returns one
     * @param array<string, mixed> $set field => value or Add, at least one; never the id field
     * @param (\Closure(\Closure(): ?DynamicRecord): ?DynamicRecord)|null $lock
     * @return bool whether it was written (false: no such record, or $when did not hold)
     * @throws \InvalidArgumentException for an empty $set or one naming the id field
     * @since 0.89.0
     */
    public function updateWhen(TypeDefinition $def, string|int $id, Condition|\Closure $when, array $set, ?\Closure $lock = null): bool
    {
        if ($set === [] || array_key_exists($def->idField, $set)) {
            throw new \InvalidArgumentException("updateWhen() on {$def->table} needs the fields to write, without the id field [{$def->idField}]; give at least one other field.");
        }

        return $this->writeWhen($def, $id, $when, $set, $lock) !== null;
    }

    /**
     * Deletes the record $id of $def only while $when holds on it, as updateWhen() writes: one
     * `DELETE … WHERE id = ? AND (condition)` on a storage with ConditionalWrites, the check and
     * delete under $lock or the type's lock on another; under Skip the condition decides on the
     * stored record and nothing is deleted (reported); under Refuse a delete whose condition holds
     * throws WritesRefused.
     *
     * @param Condition|\Closure $when a Condition, or a function without parameters that returns one
     * @param (\Closure(\Closure(): ?DynamicRecord): ?DynamicRecord)|null $lock
     * @return DynamicRecord|null the record as read before the delete; null when nothing was deleted
     * @since 0.89.0
     */
    public function deleteWhen(TypeDefinition $def, string|int $id, Condition|\Closure $when, ?\Closure $lock = null): ?DynamicRecord
    {
        return $this->writeWhen($def, $id, $when, null, $lock);
    }

    /**
     * updateWhen() ($set given) and deleteWhen() ($set null): the record as read before, when
     * the write was made (or would be); null when it was not.
     *
     * @param Condition|\Closure $when a Condition, or a function without parameters that returns one
     * @param array<string, mixed>|null $set
     */
    private function writeWhen(TypeDefinition $def, string|int $id, Condition|\Closure $when, ?array $set, ?\Closure $lock): ?DynamicRecord
    {
        $driver = $this->resolveDriver($def->storage);
        $condition = static function () use ($when, $def): Condition {
            $built = $when instanceof \Closure ? $when() : $when;
            if (!$built instanceof Condition) {
                throw new \InvalidArgumentException("The condition of a write to {$def->table} must build a Preflow\\Data\\Condition, got " . get_debug_type($built) . '; return one from the function.');
            }

            return $built;
        };
        $read = function () use ($driver, $def, $id): ?array {
            $row = $driver->findOne($def->table, $id, $def->idField);
            $this->reportRead($def->storage, $def->table, (string) $id);

            return $row;
        };

        if (Writes::policy() !== WritePolicy::Allow) {
            $row = $read();
            if ($row === null || !$condition()->holds($row)) {
                return null;
            }
            Writes::allowed($def->storage, $def->table, (string) $id, $set === null ? 'delete' : 'save'); // throws under Refuse

            return $this->recordOf($def, $row);
        }

        if ($driver instanceof ConditionalWrites) {
            if ($set !== null) {
                // One statement; the record itself is not needed, so it is not read.
                $row = [$def->idField => $id];
                $written = $driver->updateWhen($def->table, $id, $condition(), $this->writeValues($def, $set, $id), $def->idField);
                if (!$written) {
                    $this->refuseOverflow($def, $set, $condition, $read);
                }
            } else {
                $row = $read();
                $written = $row !== null && $driver->deleteWhen($def->table, $id, $condition(), $def->idField);
            }
            if (!$written) {
                return null;
            }
            $this->reportWrite($def->storage, $def->table, (string) $id);

            return $this->recordOf($def, $row);
        }

        if ($driver instanceof RunsSql) {
            // A SQL storage of another kind: the same one statement, compiled for its dialect.
            $compiler = new Driver\ConditionCompiler($driver->dialect());
            $when = $condition();
            if ($set !== null) {
                $row = [$def->idField => $id];
                $values = $this->writeValues($def, $set, $id);
                [$sql, $bindings] = $compiler->update($def->table, $def->idField, $id, $when, $values);
                $written = $driver->execute($sql, $bindings) > 0;
                $unchanged = Driver\ConditionCompiler::unchangedBy($values);
                if (!$written && $unchanged !== null) {
                    // A connection that counts changed rows only (MySQL without FOUND_ROWS): did it match a row it left as it was?
                    [$select, $selectBindings] = $compiler->matches($def->table, $def->idField, $id, Condition::all($when, $unchanged));
                    $written = $driver->rawQuery($select, $selectBindings) !== [];
                }
                if (!$written) {
                    $this->refuseOverflow($def, $set, $condition, $read);
                }
            } else {
                $row = $read();
                $written = false;
                if ($row !== null) {
                    [$sql, $bindings] = $compiler->delete($def->table, $def->idField, $id, $when);
                    $written = $driver->execute($sql, $bindings) > 0;
                }
            }
            if (!$written) {
                return null;
            }
            $this->reportWrite($def->storage, $def->table, (string) $id);

            return $this->recordOf($def, $row);
        }

        // Read first: an unknown id (anything a client makes up) takes no lock and writes nothing.
        if ($read() === null) {
            return null;
        }
        $step = function () use ($driver, $def, $id, $set, $condition, $read): ?DynamicRecord {
            $row = $read();
            if ($row === null || !$condition()->holds($row)) {
                return null;
            }
            if ($set === null) {
                $driver->delete($def->table, $id, $def->idField);
            } else {
                // No id: the search text is made from the whole row below, not merged here.
                $values = $this->writeValues($def, $set, null);
                foreach ($values as $field => $value) {
                    if ($value instanceof Add) {
                        $values[$field] = $value->applyTo($row[$field] ?? null, (string) $field);
                    }
                }
                $driver->save($def->table, $id, $this->storageValuesOf($def, array_replace($row, $values), $id, $row, true), $def->idField);
            }
            $this->reportWrite($def->storage, $def->table, (string) $id);

            return $this->recordOf($def, $row);
        };

        return match (true) {
            $lock !== null => $lock($step),
            $driver instanceof ExclusiveWrites => $driver->exclusive($def->table, $step),
            default => $step(),
        };
    }

    /**
     * After a compiled conditional update wrote nothing: when the record is there, its condition
     * holds and an Add would pass the 64-bit whole numbers, the statement refused that sum
     * (ConditionCompiler), so this throws the OverflowException the PHP path throws. Otherwise
     * the condition did not hold, and nothing is thrown.
     *
     * @param array<string, mixed> $set
     * @param \Closure(): Condition $condition
     * @param \Closure(): ?array<string, mixed> $read
     */
    private function refuseOverflow(TypeDefinition $def, array $set, \Closure $condition, \Closure $read): void
    {
        $adds = array_filter($set, static fn (mixed $value): bool => $value instanceof Add && $value->amount !== 0);
        if ($adds === []) {
            return;
        }
        $row = $read();
        if ($row === null || !$condition()->holds($row)) {
            return;
        }
        foreach ($adds as $field => $add) {
            $add->applyTo($row[$field] ?? null, (string) $field); // throws past the range
        }
    }

    /**
     * The values of a conditional write as saveType() stores them; an Add stays as it is. The
     * search text of a write carrying some of its sources is merged from the stored record $id
     * (storageValuesOf()); null: made from $set alone, for a caller that writes the whole row.
     *
     * @param array<string, mixed> $set
     * @return array<string, mixed>
     */
    private function writeValues(TypeDefinition $def, array $set, string|int|null $id): array
    {
        $adds = array_filter($set, static fn (mixed $value): bool => $value instanceof Add);

        return $this->storageValuesOf($def, array_diff_key($set, $adds), $id) + $adds;
    }

    /**
     * Writes some fields of the record $id of $def only while a check on it still holds: the
     * conditional write behind a token, a sign-in rotation or a code's use count, the same on
     * every storage and under every write policy.
     *
     * $change gets the stored record and returns the fields to write (only those; the other
     * columns stay as stored, values as saveType() stores them), or null when the change no
     * longer applies. Where writes run (WritePolicy::Allow) it is one step: on a storage that runs
     * SQL, $sql (the same change as one UPDATE, given the driver and $def) decides by its
     * affected rows; otherwise $change runs on the record read under $lock (a caller's own lock:
     * it runs the step it is given and returns its result), else under the type's lock
     * (ExclusiveWrites), else plainly, which is not atomic. Under Skip (a preview, an audit)
     * $change runs on the record as stored and nothing is written: true when it applies, as if
     * written (ruling R9), and the write is reported; under Refuse a change that applies throws
     * WritesRefused (core). So a preview takes the path a visit takes, whatever the storage.
     *
     * On a storage that runs SQL, give $sql: without it the type's lock is released before a
     * caller's transaction commits (MySQL), so the write is not atomic there. Neither form bumps
     * a version field (_version): a type with one must include it in $change and in $sql.
     *
     * @param \Closure(DynamicRecord): (array<string, mixed>|null) $change
     * @param (\Closure(RunsSql, TypeDefinition): array{0: string, 1: list<mixed>})|null $sql
     * @param (\Closure(\Closure(): ?DynamicRecord): ?DynamicRecord)|null $lock
     * @return bool whether it was written (false: no such record, or $change did not apply)
     * @since 0.81.0
     * @deprecated since 0.89.0, removed in a later minor: use updateWhen() with a Condition, which
     *     every storage checks the same way (no SQL of your own).
     */
    public function updateIf(TypeDefinition $def, string|int $id, \Closure $change, ?\Closure $sql = null, ?\Closure $lock = null): bool
    {
        return $this->changeIf($def, $id, $change, $sql, $lock, 'save') !== null;
    }

    /**
     * Deletes the record $id of $def only while $applies holds on it, as updateIf() writes: one
     * statement ($sql, a DELETE) on a storage that runs SQL, $applies under the type's lock on
     * another; under Skip $applies decides on the stored record and nothing is deleted (reported);
     * under Refuse a delete that applies throws WritesRefused. On a storage that runs SQL, give
     * $sql (see updateIf()).
     *
     * @param \Closure(DynamicRecord): bool $applies
     * @param (\Closure(RunsSql, TypeDefinition): array{0: string, 1: list<mixed>})|null $sql
     * @param (\Closure(\Closure(): ?DynamicRecord): ?DynamicRecord)|null $lock
     * @return DynamicRecord|null the record as read before the delete; null when nothing was deleted
     * @since 0.81.0
     * @deprecated since 0.89.0, removed in a later minor: use deleteWhen() with a Condition, which
     *     every storage checks the same way (no SQL of your own).
     */
    public function deleteIf(TypeDefinition $def, string|int $id, \Closure $applies, ?\Closure $sql = null, ?\Closure $lock = null): ?DynamicRecord
    {
        return $this->changeIf($def, $id, static fn (DynamicRecord $r): ?array => $applies($r) ? [] : null, $sql, $lock, 'delete');
    }

    /**
     * updateIf() and deleteIf(): the record read before, when the change was made (or would be).
     *
     * @param \Closure(DynamicRecord): (array<string, mixed>|null) $change
     * @param 'save'|'delete' $operation
     */
    private function changeIf(TypeDefinition $def, string|int $id, \Closure $change, ?\Closure $sql, ?\Closure $lock, string $operation): ?DynamicRecord
    {
        // Read first: an unknown id (anything a client makes up) takes no lock and writes nothing.
        $record = $this->findIn($def, $id);
        if ($record === null) {
            return null;
        }
        if (Writes::policy() !== WritePolicy::Allow) {
            if ($change($record) === null) {
                return null;
            }
            Writes::allowed($def->storage, $def->table, (string) $id, $operation); // throws under Refuse

            return $record;
        }

        $driver = $this->resolveDriver($def->storage);
        if ($sql !== null && $driver instanceof RunsSql) {
            [$statement, $bindings] = $sql($driver, $def);

            return $this->execute($statement, $bindings, $def->storage) === 1 ? $record : null;
        }

        $step = function () use ($driver, $def, $id, $change, $operation): ?DynamicRecord {
            $fresh = $this->findIn($def, $id);
            $fields = $fresh === null ? null : $change($fresh);
            if ($fields === null) {
                return null;
            }
            if ($operation === 'delete') {
                $driver->delete($def->table, $id, $def->idField);
            } else {
                $stored = $driver->findOne($def->table, $id, $def->idField);
                $values = $this->storageValuesOf($def, $fields, null); // its text is made again from the merged row below
                $driver->save($def->table, $id, $this->storageValuesOf($def, array_replace($stored ?? [], $values), $id, $stored, true), $def->idField);
            }
            $this->reportWrite($def->storage, $def->table, (string) $id);

            return $fresh;
        };

        return match (true) {
            $lock !== null => $lock($step),
            $driver instanceof ExclusiveWrites => $driver->exclusive($def->table, $step),
            default => $step(),
        };
    }

    /**
     * Deletes many records of a type: in a few statements on a storage that implements
     * BulkDeletes (the built-in drivers), one by one on any other. Repeated ids count once.
     *
     * @param list<string|int> $ids
     * @since 0.77
     */
    public function deleteManyIn(TypeDefinition $typeDef, array $ids): void
    {
        $ids = array_values(array_unique(array_map(strval(...), $ids)));
        if ($ids === []) {
            return;
        }
        $allowed = true;
        foreach ($ids as $id) {
            $allowed = Writes::allowed($typeDef->storage, $typeDef->table, $id, 'delete') && $allowed; // each one reported
        }
        if (!$allowed) {
            return;
        }
        $driver = $this->resolveDriver($typeDef->storage);
        if ($driver instanceof BulkDeletes) {
            $driver->deleteMany($typeDef->table, $ids, $typeDef->idField);
        } else {
            foreach ($ids as $id) {
                $driver->delete($typeDef->table, $id, $typeDef->idField);
            }
        }
        foreach ($ids as $id) {
            $this->reportWrite($typeDef->storage, $typeDef->table, $id);
        }
    }

    /**
     * Validate a dynamic record as saveType() would, without saving it: its fields' rules
     * (fieldRules(), a field's list replaced by one given in $rules) and the record checks
     * (RecordRules::check(), 0.92: the values inside block lists), in one refusal.
     *
     * @param array<string, list<mixed>> $rules per field, instead of the field's own ([]: not checked)
     * @throws ValidationException
     */
    public function validate(DynamicRecord $record, array $rules = []): void
    {
        $this->validateDynamicRecord($record, $rules);
    }

    /**
     * Check only the record's unique fields against the other records (as validation does): for
     * a save that skips the other rules, such as a draft.
     *
     * @throws ValidationException with validation.unique on each taken field
     */
    public function validateUnique(DynamicRecord $record): void
    {
        $def = $record->getType();
        $taken = $this->takenFields($this->uniqueChecks($def, $record->toArray(), $record->getId(), $def->uniqueFields()));
        if ($taken !== []) {
            throw $this->uniqueFailure($taken);
        }
    }

    /**
     * Check what the storage itself would refuse, for a save that skips the other rules (a
     * draft, a restored revision): a bounded string column (a unique or indexed string, a unique
     * field's scope) longer than its length, and a unique value another record has. A length is
     * measured as text, also for a number-like value. Since 0.92 also the rules added for drafts
     * (RecordRules::add(…, drafts: true): a pinned page's slug), each given the record's values
     * and the record. Runs without a validator factory too.
     *
     * @throws ValidationException with validation.max.string, validation.unique or a draft rule's message on each field
     */
    public function validateStorable(DynamicRecord $record): void
    {
        $def = $record->getType();
        $data = $record->toArray();
        $failures = [];
        foreach ($this->fieldKinds()->lengths($def) as $name => $length) {
            $value = $data[$name] ?? null;
            if (is_scalar($value) && mb_strlen((string) $value) > $length) {
                $failures[$name] = new Message('validation.max.string', ['max' => (string) $length]);
            }
        }
        $checks = array_diff_key($this->uniqueChecks($def, $data, $record->getId(), $def->uniqueFields()), $failures);
        foreach ($this->takenFields($checks) as $key) {
            $failures[$key] = new Message('validation.unique');
        }
        // The rules added for drafts, run directly: a draft is saved without a validator.
        $ruleFactory = null;
        foreach ($this->recordRules()->of($def, drafts: true) as $name => $fieldRules) {
            if (isset($failures[$name])) {
                continue;
            }
            $context = new ValidationContext($name, $data, $record);
            foreach ($fieldRules as $rule) {
                $rule = $rule instanceof ValidationRule ? $rule : ($ruleFactory ??= new \Preflow\Validation\RuleFactory())->resolve($rule);
                $result = $rule->validate($data[$name] ?? null, $context);
                if ($result !== true) {
                    $failures[$name] = $result;
                    break;
                }
            }
        }
        if ($failures !== []) {
            throw $this->failure($failures);
        }
    }

    private function validateModel(Model $model, array $extraRules = [], ?string $scenario = null): void
    {
        if ($this->validatorFactory === null) {
            return;
        }

        $meta = ModelMetadata::for($model::class);
        $rules = $scenario !== null
            ? $meta->validationRulesForScenario($scenario)
            : $meta->validationRules;

        if (method_exists($model, 'rules')) {
            $rules = array_merge($rules, $model->rules());
        }

        if ($extraRules !== []) {
            $rules = array_merge($rules, $extraRules);
        }

        $data = $model->toArray();
        $id = $data[$meta->idField] ?? null;
        $id = $id === '' || $id === 0 || $id === '0' ? null : $id;
        foreach ($meta->uniqueFields() as $field => $scope) {
            $rules[$field] = [...($rules[$field] ?? []), new Unique($this, $model::class, $field, $scope, $id)];
        }

        if ($rules === []) {
            return;
        }

        $validator = $this->validatorFactory->make($rules, $data, subject: $model);
        $result = $validator->validate();

        if ($result->fails()) {
            throw new ValidationException($result);
        }
    }

    /**
     * @param object|null $subject what the rules validate (the record, or the model of a class-backed type)
     * @param array<string, list<mixed>> $ownRules a class-backed type's own rules, added to its type's per field
     */
    private function validateDynamicRecord(DynamicRecord $record, array $extraRules = [], ?object $subject = null, array $ownRules = []): void
    {
        if ($this->validatorFactory === null) {
            return;
        }

        $typeDef = $record->getType();
        $rules = $this->typeRules($typeDef, $ownRules);

        if ($extraRules !== []) {
            $rules = array_merge($rules, $extraRules);
        }

        // A field its show_when hides is not validated: its type's, own and given rules drop out
        // (its stored value is kept). What the storage refuses stays checked: the bounded-column
        // length here, the unique check below.
        foreach (FieldVisibility::hiddenFieldsOf($typeDef, $record->toArray()) as $hidden) {
            $kept = array_values(array_filter($rules[$hidden] ?? [], static fn (mixed $rule): bool => $rule instanceof Validation\MaxChars));
            if ($kept === []) {
                unset($rules[$hidden]);
            } else {
                $rules[$hidden] = $kept;
            }
        }

        [$rules, $data] = $this->localizedValidation($typeDef, $rules, $record->toArray());

        // Unique fields, per locale for translatable ones; not a field the extra rules leave
        // unvalidated (an empty list: Folio's read-only fields).
        $unique = array_filter(
            $typeDef->uniqueFields(),
            static fn (string $field): bool => ($extraRules[$field] ?? null) !== [],
            ARRAY_FILTER_USE_KEY,
        );
        foreach ($this->uniqueChecks($typeDef, $record->toArray(), $record->getId(), $unique) as $key => [$rule, $value]) {
            $rules[$key] = [...($rules[$key] ?? []), $rule];
            $data[$key] = $value;
        }

        // The record checks (RecordRules::check(), 0.92: the values inside block lists) and the
        // field rules refuse together, in one exception.
        $errors = [];
        foreach ($this->recordRules()->checks() as $check) {
            foreach ($check($record, $extraRules) as $key => $messages) {
                $errors[$key] ??= $messages;
            }
        }
        if ($rules !== []) {
            $result = $this->validatorFactory->make($rules, $data, subject: $subject ?? $record)->validate();
            if ($result->fails() && $errors === []) {
                throw new ValidationException($result);
            }
            $errors += $result->errors();
        }
        if ($errors !== []) {
            throw new ValidationException(new ValidationResult($errors));
        }
    }

    /**
     * The rules of each field of the type, as every validated write of its records runs them before
     * a caller's own rules replace a field's (validate()'s $rules): the field's "validate", its
     * type's checks (FieldKinds::rules()), a select's options (SelectRules), the rules packages add
     * (RecordRules::add()) and a bounded column's length. A caller that builds whole rule lists
     * (Folio's RecordValidator) starts from these, so it repeats none of them.
     *
     * @return array<string, list<string|ValidationRule>>
     * @since 0.92.0
     */
    public function fieldRules(TypeDefinition $def): array
    {
        return $this->typeRules($def);
    }

    /**
     * @param array<string, list<mixed>> $ownRules a class-backed type's own rules, added to its type's per field
     * @return array<string, list<mixed>>
     */
    private function typeRules(TypeDefinition $typeDef, array $ownRules = []): array
    {
        $rules = $typeDef->validationRules();
        foreach ($ownRules as $name => $fieldRules) {
            foreach ($fieldRules as $rule) {
                if (!in_array($rule, $rules[$name] ?? [], true)) {
                    $rules[$name][] = $rule;
                }
            }
        }

        // A field type's own checks (FieldKinds::rules(), 0.91: the link field's), after the field's
        // own; a select's options (0.92: refused on every write path, not only in Folio's form).
        foreach ($typeDef->fields as $name => $field) {
            foreach ($this->fieldKinds()->rulesOf($field) as $rule) {
                $rules[$name][] = $rule;
            }
            foreach (Validation\SelectRules::of($field, $typeDef->fields, $this->fieldKinds(), $this->fieldLabels(), $typeDef) as $rule) {
                $rules[$name][] = $rule;
            }
        }
        // The rules packages add for this type's records (RecordRules, 0.92: the page layout rules), after those.
        foreach ($this->recordRules()->of($typeDef) as $name => $fieldRules) {
            foreach ($fieldRules as $rule) {
                $rules[$name][] = $rule;
            }
        }

        // A unique or indexed string, and a unique field's scope, is a bounded column: it may not outgrow it.
        foreach ($this->fieldKinds()->lengthRules($typeDef) as $name => $lengthRule) {
            $rules[$name] = [...($rules[$name] ?? []), $lengthRule];
        }

        return $rules;
    }

    /**
     * The Unique rule of each of $fields with the value it checks, by error key: the field, or
     * "field.locale" for a translatable field's value in another locale than the default. The
     * scope is given as the record's values.
     *
     * @param array<string, mixed> $data the record's values
     * @param array<string, list<string>> $fields unique fields => scope fields
     * @return array<string, array{Unique, mixed}>
     */
    private function uniqueChecks(TypeDefinition $def, array $data, string|int|null $id, array $fields): array
    {
        $checks = [];
        $translatable = $def->translatableFields();
        foreach ($fields as $field => $scope) {
            $values = [];
            foreach ($scope as $name) {
                $values[$name] = $data[$name] ?? null;
            }
            if (!in_array($field, $translatable, true)) {
                $checks[$field] = [new Unique($this, $def, $field, $values, $id), $data[$field] ?? null];
                continue;
            }
            foreach (LocaleValue::map($data[$field] ?? null, $def->locales) as $locale => $value) {
                $locale = (string) $locale;
                if ($def->locales->has($locale)) {
                    $key = $locale === $def->locales->default ? $field : $field . '.' . $locale;
                    $checks[$key] = [new Unique($this, $def, $field, $values, $id, $locale), $value];
                }
            }
        }

        return $checks;
    }

    /**
     * The keys of the checks whose value another record has.
     *
     * @param array<string, array{Unique, mixed}> $checks
     * @return list<string>
     */
    private function takenFields(array $checks): array
    {
        $taken = [];
        foreach ($checks as $key => [$rule, $value]) {
            if ($rule->validate($value, new ValidationContext($key, [])) !== true) {
                $taken[] = $key;
            }
        }

        return $taken;
    }

    /**
     * validation.unique on each of the fields, in the validator's language when there is one.
     *
     * @param non-empty-list<string> $fields
     */
    private function uniqueFailure(array $fields): ValidationException
    {
        return $this->failure(array_fill_keys($fields, new Message('validation.unique')));
    }

    /**
     * A ValidationException with one message per field, in the validator's language when there
     * is one.
     *
     * @param non-empty-array<string, Message|string> $messages
     */
    private function failure(array $messages): ValidationException
    {
        if ($this->validatorFactory === null) {
            return new ValidationException(new ValidationResult(array_map(static fn (Message|string $m): array => [$m instanceof Message ? $m->english() : $m], $messages)));
        }
        $rules = [];
        foreach ($messages as $field => $message) {
            $rules[$field] = [new class ($message) implements ValidationRule {
                public function __construct(private readonly Message|string $message) {}

                public function validate(mixed $value, ValidationContext $context): Message|string
                {
                    return $this->message;
                }
            }];
        }

        return new ValidationException($this->validatorFactory->make($rules, [])->validate());
    }

    /**
     * Runs the write of $record with its unique fields guarded: unique values no index guards
     * (translatable fields on a storage with UniqueIndexes, every unique field on other storages)
     * are checked with the write, under the type's lock where the storage has one (ExclusiveWrites;
     * without it the check and the write are not atomic); a duplicate the unique index refuses
     * becomes the field error.
     * Under the lock, a field the save leaves as stored (with its scope) is not checked again:
     * a duplicate from before the field was unique does not block other changes to the record.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    private function guarded(DynamicRecord $record, \Closure $write): mixed
    {
        $def = $record->getType();
        $unique = $def->uniqueFields();
        if ($unique === []) {
            return $write();
        }
        $driver = $this->resolveDriver($def->storage);
        $checked = $driver instanceof UniqueIndexes ? array_intersect_key($unique, array_flip($def->translatableFields())) : $unique;

        return $this->guardedWrite($driver, $def->table, $unique, $checked === [] ? null : function () use ($def, $driver, $record, $checked): array {
            $data = $record->toArray();
            $id = $record->getId();
            $stored = $id === null ? null : $driver->findOne($def->table, $id, $def->idField);
            if ($stored !== null) {
                $checked = array_filter($checked, static function (array $scope, string $field) use ($def, $data, $stored): bool {
                    foreach ([$field, ...$scope] as $name) {
                        $translatable = in_array($name, $def->translatableFields(), true);
                        $before = $translatable ? LocaleValue::map($stored[$name] ?? null, $def->locales) : $stored[$name] ?? null;
                        $after = $translatable ? LocaleValue::map($data[$name] ?? null, $def->locales) : $data[$name] ?? null;
                        if (is_scalar($before) && is_scalar($after) ? (string) $before !== (string) $after : $before != $after) {
                            return true;
                        }
                    }

                    return false;
                }, ARRAY_FILTER_USE_BOTH);
            }

            return $this->takenFields($this->uniqueChecks($def, $data, $id, $checked));
        }, $write);
    }

    /**
     * The model's write, guarded as guarded() does for records (by the index alone on a storage
     * with UniqueIndexes).
     *
     * @param array<string, mixed> $data
     * @param \Closure(): void $write
     */
    private function guardedModel(ModelMetadata $meta, array $data, \Closure $write): void
    {
        $unique = $meta->uniqueFields();
        if ($unique === []) {
            $write();

            return;
        }
        $driver = $this->resolveDriver($meta->storage);
        $id = $data[$meta->idField] ?? null;
        $id = $id === '' || $id === 0 || $id === '0' ? null : $id;
        $check = $driver instanceof UniqueIndexes ? null : function () use ($meta, $unique, $data, $id): array {
            $checks = [];
            foreach ($unique as $field => $scope) {
                $checks[$field] = [new Unique($this, $meta->modelClass, $field, array_intersect_key($data, array_flip($scope)) + array_fill_keys($scope, null), $id), $data[$field] ?? null];
            }

            return $this->takenFields($checks);
        };
        $this->guardedWrite($driver, $meta->table, $unique, $check, $write);
    }

    /**
     * @param array<string, list<string>> $unique
     * @param (\Closure(): list<string>)|null $check the taken fields, run with the write (under the
     *        type's lock on a storage with ExclusiveWrites; without one, just before it)
     */
    private function guardedWrite(StorageDriver $driver, string $table, array $unique, ?\Closure $check, \Closure $write): mixed
    {
        try {
            if ($check === null) {
                return $write();
            }
            $checked = function () use ($check, $write): mixed {
                $taken = $check();
                if ($taken !== []) {
                    throw $this->uniqueFailure($taken);
                }

                return $write();
            };

            return $driver instanceof ExclusiveWrites ? $driver->exclusive($table, $checked) : $checked();
        } catch (UniqueViolation $e) {
            $field = $e->field($table, $unique);
            if ($field === null) {
                throw $e;
            }
            throw $this->uniqueFailure([$field]);
        }
    }

    /**
     * The model's values as written: an empty unique value is NULL (never a duplicate) where its
     * property takes null back.
     *
     * @return array<string, mixed>
     */
    private function modelData(ModelMetadata $meta, Model $model): array
    {
        $data = $model->toArray();
        foreach (array_keys($meta->uniqueFields()) as $field) {
            if (($data[$field] ?? null) === '' && (new \ReflectionProperty($model, $field))->getType()?->allowsNull() !== false) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    /**
     * Translatable fields are validated per locale: field "f" gets the default
     * locale's value with all rules; every other locale with a value is
     * validated as "f.<locale>" with the same rules minus "required".
     *
     * @param array<string, list<mixed>> $rules
     * @param array<string, mixed>       $data
     * @return array{0: array<string, list<mixed>>, 1: array<string, mixed>}
     */
    private function localizedValidation(TypeDefinition $typeDef, array $rules, array $data): array
    {
        $locales = $typeDef->locales;

        foreach ($typeDef->translatableFields() as $field) {
            $map = LocaleValue::map($data[$field] ?? null, $locales);
            $data[$field] = $map[$locales->default] ?? null;

            $fieldRules = $rules[$field] ?? [];
            $optional = array_values(array_filter($fieldRules, static fn ($rule) => $rule !== 'required'));
            if ($optional === []) {
                continue;
            }

            foreach ($map as $locale => $value) {
                if ($locale === $locales->default || $value === null || $value === '' || !$locales->has((string) $locale)) {
                    continue;
                }
                $data[$field . '.' . $locale] = $value;
                $rules[$field . '.' . $locale] = $optional;
            }
        }

        return [$rules, $data];
    }

    private function requireTypeRegistry(): TypeRegistry
    {
        if ($this->typeRegistry === null) {
            throw new \RuntimeException('TypeRegistry is not configured. Set data.models_path in config.');
        }
        return $this->typeRegistry;
    }

    /** @return list<string> the configured driver names ('default' included when it resolves) */
    public function driverNames(): array
    {
        return array_keys($this->drivers);
    }

    /**
     * Whether the definition's table is there, as its storage says (DescribesColumns: the SQL
     * table, the JSON driver's directory of the type, made by its first write). A storage that
     * cannot say has nothing to make first: true.
     */
    public function hasTable(TypeDefinition $def): bool
    {
        $driver = $this->resolveDriver($def->storage);

        return !$driver instanceof DescribesColumns || $driver->hasTable($def->table);
    }

    /** The storage driver for a configured name; an unknown name is an error, never a fallback. */
    public function driver(string $name): StorageDriver
    {
        return $this->resolveDriver($name);
    }

    /** @var array<int, StorageDriver> drivers built from closures, by the closure's object id */
    private array $built = [];

    private function resolveDriver(string $name): StorageDriver
    {
        if (isset($this->drivers[$name])) {
            $driver = $this->drivers[$name];
            if ($driver instanceof \Closure) {
                $driver = $this->built[spl_object_id($driver)] ??= $driver();
                if (!$driver instanceof StorageDriver) {
                    throw new \RuntimeException("Storage driver [{$name}] is no StorageDriver.");
                }
            }

            return $driver;
        }

        throw new \RuntimeException("Storage driver [{$name}] is not configured (config/data.php drivers).");
    }
}
