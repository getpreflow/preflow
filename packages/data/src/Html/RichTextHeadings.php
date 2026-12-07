<?php

declare(strict_types=1);

namespace Preflow\Data\Html;

/**
 * The heading levels a rich text field offers its editors: the field config key "headings", a list
 * of levels from 1 to 6, each once. Without the key a field offers [2, 3] (a page's one h1 is
 * usually the title, so the editor starts at h2). [] offers no heading button. The list limits the
 * editor's buttons only: headings already in the text (an h1, an h4) stay headings.
 *
 * ```json
 * {"type": "richtext", "headings": [2, 3, 4]}
 * ```
 *
 * @since 0.103.0
 */
final class RichTextHeadings
{
    /** @since 0.103.0 */
    public const array DEFAULT = [2, 3];

    /**
     * The levels a field with this config offers.
     *
     * @param array<string, mixed> $config the field's config
     * @return list<int>
     * @since 0.103.0
     */
    public static function levels(array $config): array
    {
        $levels = $config['headings'] ?? self::DEFAULT;

        return is_array($levels) ? array_values(array_filter($levels, static fn (mixed $level): bool => is_int($level) && $level >= 1 && $level <= 6)) : self::DEFAULT;
    }

    /**
     * The problem with a field's "headings", or null when it is fine (or not set).
     *
     * @param array<string, mixed> $config the field's config
     * @since 0.103.0
     */
    public static function problem(array $config): ?string
    {
        if (!array_key_exists('headings', $config)) {
            return null;
        }
        $levels = $config['headings'];
        if (!is_array($levels) || !array_is_list($levels)) {
            return '"headings" is a list of heading levels, such as [2, 3]; write it as a list of numbers from 1 to 6.';
        }
        foreach ($levels as $level) {
            if (!is_int($level) || $level < 1 || $level > 6) {
                return '"headings" lists levels from 1 to 6 as numbers (2 for an h2), got ' . json_encode($level, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . '; write [2, 3] for h2 and h3.';
            }
        }
        if (count(array_unique($levels)) !== count($levels)) {
            return '"headings" names a level twice; list each level once, such as [2, 3].';
        }

        return null;
    }
}
