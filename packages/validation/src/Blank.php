<?php

declare(strict_types=1);

namespace Preflow\Validation;

/**
 * What counts as "nothing" in a text: the one definition the "required" rule and the rich-text
 * checks share.
 *
 * @since 0.96.0
 */
final class Blank
{
    /**
     * The characters that show nothing, as the inside of a regex character class: whitespace
     * (PCRE's, with the Unicode spaces), the no-break spaces, the zero-width characters (space,
     * non-joiner, joiner, word joiner) and the byte order mark.
     */
    public const string CHARS = '\s\x{00A0}\x{2007}\x{202F}\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}';

    /** Elements that show something without any text. */
    private const string CONTENT_TAGS = 'img|picture|source|svg|canvas|math|iframe|video|audio|object|embed|hr';

    /** Whether $text holds nothing but blank characters (an empty string too). Text that is not valid UTF-8 is not blank. */
    public static function text(string $text): bool
    {
        return preg_match('/^[' . self::CHARS . ']*$/u', $text) === 1;
    }

    /**
     * Whether $html shows nothing: no visible text and no image, frame, video, drawing or rule.
     * What an empty editor leaves behind ("<p></p>", "<div><br></div>", "<p>&nbsp;</p>") is blank.
     */
    public static function html(string $html): bool
    {
        // One pass: strip_tags drops comments and every tag but the content ones, which it keeps.
        $rest = strip_tags($html, explode('|', self::CONTENT_TAGS));
        if (preg_match('/<(?:' . self::CONTENT_TAGS . ')\b/i', $rest) === 1) {
            return false;
        }

        return self::text(html_entity_decode($rest, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
