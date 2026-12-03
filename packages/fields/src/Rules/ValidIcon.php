<?php

declare(strict_types=1);

namespace Preflow\Fields\Rules;

use Preflow\Fields\Icons\IconSets;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

/**
 * An icon field's value is the name of an icon of its set (the field's "set", else the first of
 * config/icons.php). An empty value (no icon) passes ("required" decides). Refused: a name the set
 * lacks (validation.icon, ":icon"), a set that is not configured (validation.icon_set, ":set"), and
 * any icon when no set is configured at all (validation.icon_none).
 *
 * Registered for every "icon" field (FieldKinds::rules()), so a type's field and a block's are
 * checked the same, with or without Folio.
 *
 * @since 0.100.0
 */
final class ValidIcon implements ValidationRule
{
    public function __construct(
        private readonly IconSets $sets,
        private readonly ?string $set = null,
    ) {}

    public function validate(mixed $value, ValidationContext $context): true|Message
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return true;
        }
        $set = $this->sets->get($this->set);
        if ($set === null) {
            return $this->set !== null && $this->sets->names() !== []
                ? new Message('validation.icon_set', ['set' => $this->set])
                : new Message('validation.icon_none');
        }
        $name = is_string($value) ? trim($value) : '';

        return $name !== '' && in_array($name, $set->names(), true)
            ? true
            : new Message('validation.icon', ['icon' => is_scalar($value) ? (string) $value : gettype($value)]);
    }
}
