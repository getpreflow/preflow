<?php

declare(strict_types=1);

namespace Preflow\Data\Values;

use Preflow\Data\TypeFieldDefinition;

/**
 * Optional for a FieldValue whose stored value is or holds rich text (HTML an editor writes): each
 * piece of rich text with where it sits in the value, so a reader can check the HTML itself
 * (Html\BlankStarts: `preflow richtext:blank-starts`). A rich text field gives its value at path
 * ""; a value that holds rich text of its own (preflow/blocks: the rich text fields of every block,
 * nested lists and areas included) gives each with its path inside the value
 * ("<uid>.<field>", "<uid>.<field>.<uid>.<field>", "areas.<area>.<uid>.<field>") and, for a
 * translatable one, its locale. A value without rich text gives [].
 *
 * $stored is one locale's value, as a driver returns it (JSON text on SQL included): the caller
 * walks a translatable field's map per locale, as for HoldsSearchText.
 *
 * @since 0.102.1
 */
interface ListsRichText
{
    /** @return list<array{path: string, locale: ?string, html: string}> */
    public function richTexts(mixed $stored, TypeFieldDefinition $field): array;
}
