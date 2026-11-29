<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Search\Fixtures;

use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\HoldsSearchText;

/**
 * A structured value for the search text tests, as a link is: {"href": "…", "label": "…"}, its
 * label the words (JSON text on SQL included); a value of words ({"words": "…"}) gives those.
 */
final class LabelValue implements FieldValue, HoldsSearchText
{
    public function toStored(mixed $input, TypeFieldDefinition $field): mixed
    {
        return $input;
    }

    public function toOutput(mixed $stored, TypeFieldDefinition $field): mixed
    {
        return is_string($stored) ? json_decode($stored, true) : $stored;
    }

    public function shape(TypeFieldDefinition $field): string
    {
        return 'label';
    }

    public function searchText(mixed $stored, TypeFieldDefinition $field): array
    {
        $value = is_string($stored) ? json_decode($stored, true) : $stored;
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter([$value['label'] ?? null, $value['words'] ?? null], 'is_string'));
    }
}
