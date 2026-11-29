<?php

declare(strict_types=1);

namespace Preflow\Validation\Rules;

use Preflow\Validation\Blank;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

/**
 * The value is given: not null, not an empty list, not text of only blanks. Since 0.96 a string of
 * spaces, tabs, line breaks, no-break or zero-width spaces is as empty as '' (Blank::CHARS); '0' is a value.
 */
final class Required implements ValidationRule
{
    public function validate(mixed $value, ValidationContext $context): true|Message
    {
        if ($value === null || $value === [] || (is_string($value) && Blank::text($value))) {
            return new Message('validation.required');
        }
        return true;
    }
}
