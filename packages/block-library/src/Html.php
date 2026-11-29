<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary;

/**
 * Small checks on the rich text the blocks print.
 *
 * @since 0.96.0
 */
final class Html
{
    /** Spaces, tabs, line breaks, no-break and zero-width spaces, a byte order mark: as the "required" rule counts them. */
    private const string BLANK = '/^[\s\x{00A0}\x{2007}\x{202F}\x{200B}\x{FEFF}]*$/u';

    /**
     * Whether $html shows nothing: no visible text and no image, frame, video or rule. An editor
     * that is left empty sends "<p></p>", "<p><br></p>" or "<p>&nbsp;</p>"; all are blank.
     */
    public static function isBlank(string $html): bool
    {
        if (preg_match('/<(?:img|iframe|video|hr)\b/i', $html) === 1) {
            return false;
        }
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_match(self::BLANK, $text) === 1;
    }
}
