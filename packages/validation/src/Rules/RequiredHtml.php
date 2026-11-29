<?php

declare(strict_types=1);

namespace Preflow\Validation\Rules;

use Preflow\Validation\Blank;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

/**
 * Rich text that shows something: an HTML string that is blank (an editor's "<p></p>",
 * "<div><br></div>", "<p>&nbsp;</p>") fails with the "required" message. Added after "required"
 * for a required richtext field, which already refused '' and null; anything but a string passes.
 *
 * @since 0.96.0
 */
final class RequiredHtml implements ValidationRule
{
    public function validate(mixed $value, ValidationContext $context): true|Message
    {
        return is_string($value) && Blank::html($value) ? new Message('validation.required') : true;
    }
}
