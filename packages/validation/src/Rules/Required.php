<?php

declare(strict_types=1);

namespace Preflow\Validation\Rules;

use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

final class Required implements ValidationRule
{
    /** Nothing but whitespace: spaces, tabs, line breaks, no-break and zero-width spaces, a byte order mark. */
    private const string BLANK = '/^[\s\x{00A0}\x{2007}\x{202F}\x{200B}\x{FEFF}]*$/u';

    public function validate(mixed $value, ValidationContext $context): true|Message
    {
        if ($value === null || $value === [] || (is_string($value) && preg_match(self::BLANK, $value) === 1)) {
            return new Message('validation.required');
        }
        return true;
    }
}
