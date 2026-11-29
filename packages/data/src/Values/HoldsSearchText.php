<?php

declare(strict_types=1);

namespace Preflow\Data\Values;

use Preflow\Data\TypeFieldDefinition;

/**
 * Optional for a FieldValue whose stored value holds words a visitor searches for although the
 * field is no text field (a link's label, a table's cells, an address, the text inside blocks):
 * searchText() gives those words, and the data package writes them into the record's search text
 * (Search\SearchTexts, the system field "_search") on every typed write of a type that asks for
 * it ("searchValues": true on the type, or "searchable": true on the field). Loose search, ranked
 * search and a full-text index then find them as plain text, on every storage.
 *
 * $stored is one locale's value, as a driver returns it (JSON text on SQL included, as
 * FieldValue::toOutput() gets it): the caller walks a translatable field's map per locale. Each
 * string given is one piece of text (a label, a cell); whitespace in it is collapsed by the
 * caller. A value without words gives []. Never markup: tags are no words.
 *
 * @since 0.95.0
 */
interface HoldsSearchText
{
    /** @return list<string> */
    public function searchText(mixed $stored, TypeFieldDefinition $field): array;
}
