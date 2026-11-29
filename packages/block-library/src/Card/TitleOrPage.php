<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Card;

use Preflow\Fields\RecordAddresses;
use Preflow\Fields\Values\Link;
use Preflow\Validation\Blank;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationRule;

/**
 * The card's rule, on its title (the block's values are the validation data, in the default
 * language of the type's locales): a card needs a title of its own, or a link to a page whose
 * title it shows. It passes when the title is not blank (Blank::text()), or when the card's link
 * points to a record (a type and an id) that has an address and a title in $locale, the test the
 * cards block renders by (LinkedTitle). Without RecordTitles a linked record's title is not known
 * here, so any link to a record passes (the card then shows only with a title of its own, Cards).
 * Refused: block-library.card.needs_title, in the language of the write (its English without a
 * translator).
 *
 * BlockLibraryServiceProvider gives it to the card's title field (BlockRuleSources), with the
 * site's RecordAddresses as written (RecordsAsWritten::asWritten(): the working copies, whatever
 * the request reads, so every write path gives one verdict) and the default language of the
 * locales the block values are checked in. The page tests the same way on what it reads.
 *
 * @since 0.96.0
 */
final readonly class TitleOrPage implements ValidationRule
{
    public const string MESSAGE = 'block-library.card.needs_title';

    /** The message's English, for a validator without a translator (lang/en/block-library.php has the same). */
    public const string ENGLISH = 'A card needs a title, or a link to a page whose title it shows.';

    public function __construct(
        private ?RecordAddresses $addresses = null,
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
        if ($type !== null && $id !== null
            && (!LinkedTitle::known($this->addresses) || LinkedTitle::of($this->addresses, $type, $id, $this->locale) !== null)) {
            return true;
        }

        return new Message(self::MESSAGE, englishText: self::ENGLISH);
    }
}
