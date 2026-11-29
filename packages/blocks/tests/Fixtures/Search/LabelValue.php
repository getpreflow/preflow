<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Search;

use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\HoldsSearchText;

/**
 * A structured value inside a block, as a link is: {"href": "…", "label": "…"}, its label the
 * words (JSON text included). preflow/fields' link gives its words the same way.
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

        return is_array($value) && is_string($value['label'] ?? null) ? [$value['label']] : [];
    }
}
