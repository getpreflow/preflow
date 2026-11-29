<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Card;

use Preflow\Fields\RecordTitles;
use Preflow\Fields\Values\Link;
use Preflow\Validation\Blank;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

/**
 * The card's rule, on its title (the block's values are the validation data, in the default
 * language): a card needs a title of its own, or a link to a page whose title it shows. It passes
 * when the title is not blank (Blank::text()), or when the card's link points to a record (a type
 * and an id) whose title $titles gives in $locale; without RecordTitles a linked record's title is
 * not known here, so any link to a record passes (the card then shows only with a title of its own,
 * Cards). Refused: block-library.card.needs_title, in the language of the write.
 *
 * BlockLibraryServiceProvider gives it to the card's title field (BlockValueChecks::extraRules()),
 * with the site's RecordAddresses when it also implements RecordTitles, as the cards block reads
 * a linked record's title, so the rule and the page agree.
 *
 * @since 0.96.0
 */
final readonly class TitleOrPage implements ValidationRule
{
    public const string MESSAGE = 'block-library.card.needs_title';

    public function __construct(
        private ?RecordTitles $titles = null,
        private string $locale = '',
    ) {}

    public function validate(mixed $value, ValidationContext $context): true|Message
    {
        if (is_string($value) && !Blank::text($value)) {
            return true;
        }
        $link = Link::fromStored($context->getValue('link'));
        $type = $link?->recordType();
        $id = $link?->recordId();
        if ($type !== null && $id !== null) {
            if ($this->titles === null) {
                return true;
            }
            $title = $this->titles->titleOf($type, $id, $this->locale);
            if ($title !== null && !Blank::text($title)) {
                return true;
            }
        }

        return new Message(self::MESSAGE);
    }
}
