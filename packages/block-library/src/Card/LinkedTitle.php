<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Card;

use Preflow\Fields\RecordAddresses;
use Preflow\Fields\RecordTitles;
use Preflow\Validation\Blank;

/**
 * The title a card takes from the record its link points to, as the page shows it: the bound
 * RecordAddresses gives it when it also answers RecordTitles, and only while the record has an
 * address in the locale (none when it is not there, not in that language, or its type has no
 * pages). The one test both the cards block (its render) and the card's rule (TitleOrPage) use,
 * so a card the rule keeps is a card the page shows.
 *
 * @internal
 * @since 0.96.0
 */
final class LinkedTitle
{
    /** Whether $addresses can tell a linked record's title at all (it also answers RecordTitles). */
    public static function known(?RecordAddresses $addresses): bool
    {
        return $addresses instanceof RecordTitles;
    }

    /** The record's title in $locale, trimmed of blank characters (Blank::CHARS); null when it is not known, has no address there, or is blank. */
    public static function of(?RecordAddresses $addresses, string $type, string $id, string $locale): ?string
    {
        if (!$addresses instanceof RecordTitles || $addresses->addressOf($type, $id, $locale) === null) {
            return null;
        }
        $title = $addresses->titleOf($type, $id, $locale);

        if ($title === null || Blank::text($title)) {
            return null;
        }

        // Trimmed of the characters Blank counts as showing nothing (no-break and zero-width ones too).
        return (string) preg_replace('/^[' . Blank::CHARS . ']+|[' . Blank::CHARS . ']+$/u', '', $title);
    }
}
