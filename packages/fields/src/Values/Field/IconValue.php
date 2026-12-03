<?php

declare(strict_types=1);

namespace Preflow\Fields\Values\Field;

use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\DescribesShapes;
use Preflow\Data\Values\FieldValue;

/**
 * An "icon" field's value, shape "string": the icon's name. toStored(): the name trimmed; no value
 * is null; what is no text is passed on for the rule (ValidIcon). toOutput(): the name, null when
 * none is stored.
 *
 * @since 0.100.0
 */
final class IconValue implements FieldValue, DescribesShapes
{
    public function toStored(mixed $input, TypeFieldDefinition $field): mixed
    {
        if (StoredShapes::blank($input)) {
            return null;
        }

        return is_string($input) ? trim($input) : $input;
    }

    public function toOutput(mixed $stored, TypeFieldDefinition $field): ?string
    {
        return is_string($stored) && trim($stored) !== '' ? trim($stored) : null;
    }

    public function shape(TypeFieldDefinition $field): string
    {
        return 'string';
    }

    public function shapes(): array
    {
        return StoredShapes::shapes('string');
    }
}
