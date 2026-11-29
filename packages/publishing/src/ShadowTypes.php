<?php

declare(strict_types=1);

namespace Preflow\Publishing;

use Preflow\Data\Schema\RecordTables;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;

/**
 * Code-built companions of a publishing type: the published snapshots
 * ({table}__published, same fields and ids) and the revisions
 * ({table}__revisions, one full copy per publish). They are not JSON models,
 * so they never appear in the admin's type list.
 *
 * A snapshot keeps its type's key (only the table differs): it is the same
 * content type, so routes, URLs and type templates resolve as for the record.
 *
 * @phpstan-import-type Entry from RecordTables
 */
final class ShadowTypes
{
    /**
     * Their tables: the snapshots typed like the record's table but without unique indexes (they
     * hold copies), the revisions free text (history must never block a conversion).
     *
     * @param list<string> $extra columns besides the fields
     * @return list<Entry>
     */
    public static function tables(TypeDefinition $def, array $extra = []): array
    {
        return [
            // Only the snapshots keep the version they were published from (@since 0.77).
            RecordTables::entry(self::published($def), array_values(array_unique([...$extra, Publisher::PUBLISHED_VERSION])), unique: false),
            RecordTables::entry(self::revisions($def), $extra, typed: false, unique: false),
        ];
    }

    /**
     * The snapshots: the record's fields and composite indexes (and the ones only they get, PublishedIndex), its unique fields and their scopes
     * plain indexed ones but for translatable ones (stored alike, never checked: a snapshot may hold
     * a value another record has taken since).
     */
    public static function published(TypeDefinition $def): TypeDefinition
    {
        $indexed = [];
        foreach ($def->uniqueFields() as $field => $scope) {
            array_push($indexed, $field, ...$scope);
        }
        $composites = [...$def->indexes, ...$def->publishedIndexes];
        $fields = [];
        foreach ($def->fields as $name => $f) {
            // A translatable unique field has no index on the working table either (checked on save);
            // a scope field a one-field composite covers has that index (TypeDefinition refuses one over a unique field).
            $fields[$name] = $f->unique === false && !in_array($name, $indexed, true) ? $f : new TypeFieldDefinition(
                $f->name, $f->type, $f->searchable, $f->transform, $f->validate, $f->label, $f->help, $f->config,
                $f->translatable, $f->labels, $f->helps, unique: false,
                index: $f->index || (!$f->translatable && !in_array([$name], $composites, true)), length: $f->length,
                exact: $f->exact,
            );
        }

        return new TypeDefinition(
            key: $def->key,
            table: $def->table . '__published',
            storage: $def->storage,
            fields: $fields,
            idField: $def->idField,
            searchableFields: $def->searchableFields,
            transformers: $def->transformers,
            locales: $def->locales,
            indexes: $composites,
            titleField: $def->titleField,
            // No id kind: the snapshots' table is the sync's (a text key) and every snapshot takes
            // its working record's id, so the class's kind would contradict that key (DataManager::idKind()).
            idKind: null,
            changeDates: $def->changeDates,
            // Searched like the working copies (0.95): the snapshots keep their own search text.
            searchValues: $def->searchValues,
        );
    }

    /**
     * $def narrowed to its id and one version column (compared exactly), as Publisher reads the
     * versions of a type's records; its id kind kept.
     *
     * @since 0.82.0
     */
    public static function versionColumn(TypeDefinition $def, string $column): TypeDefinition
    {
        return new TypeDefinition(
            key: $def->key,
            table: $def->table,
            storage: $def->storage,
            fields: [$column => new TypeFieldDefinition($column, 'string', exact: true)],
            idField: $def->idField,
            idKind: $def->idKind,
            changeDates: $def->changeDates,
        );
    }

    public static function revisions(TypeDefinition $def): TypeDefinition
    {
        $fields = [];
        foreach (['record_id' => 'string', 'seq' => 'number', 'data' => 'text', 'changed' => 'text', 'created_at' => 'string', 'created_by' => 'string'] as $name => $type) {
            // Ids and times compare exactly; the snapshot (data, changed) is JSON text, never compared.
            $fields[$name] = new TypeFieldDefinition($name, $type, exact: in_array($name, ['record_id', 'created_at', 'created_by'], true));
        }

        return new TypeDefinition(
            key: $def->key . '__revisions',
            table: $def->table . '__revisions',
            storage: $def->storage,
            fields: $fields,
            idField: 'uuid',
            changeDates: $def->changeDates,
        );
    }
}
