<?php

declare(strict_types=1);

namespace Preflow\Blocks\Menu;

/**
 * A section's anchor, the "kontakt" of "#kontakt": the stored anchor, else the slug of its title.
 * A slug is lower case a-z and 0-9 with single hyphens between: German umlauts and ß spelled out
 * (ä → ae, ß → ss), other letters folded to ASCII (é → e), everything else a hyphen. The same on
 * every platform (Normalizer, not iconv).
 *
 * @since 0.100.0
 */
final class Anchors
{
    private const array SPELLED = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss', 'ẞ' => 'ss'];

    /** The slug of $text ("Über mich" → "ueber-mich"); '' for a text without a letter or digit. */
    public static function of(string $text): string
    {
        $text = strtr($text, self::SPELLED);
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        if (is_string($decomposed)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
        }

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
    }

    /**
     * The anchor of a stored block of $class (a MenuSection) in $locale: its anchor field's value
     * as a slug, else its title's slug; '' when both are blank. A translatable value (a locale map)
     * is read in $locale, else its first value that is not blank: a caller that knows the site's
     * locales gives the block in its locale already (BlockRegistry::localizedBlock()), as BlockMenu
     * and UniqueAnchors do.
     *
     * @param array<string, mixed> $block a stored block ("_block", "_uid", its fields)
     * @param class-string $class the block's class
     * @throws \InvalidArgumentException when $class is no MenuSection
     */
    public static function effective(array $block, string $class, string $locale): string
    {
        if (!is_subclass_of($class, MenuSection::class)) {
            throw new \InvalidArgumentException(sprintf('%s is no %s: it names no title and anchor fields.', $class, MenuSection::class));
        }
        $anchor = self::of(self::text($block[$class::anchorField()] ?? null, $locale));

        return $anchor !== '' ? $anchor : self::of(self::text($block[$class::titleField()] ?? null, $locale));
    }

    /**
     * $anchor when no entry of $taken has it, else the next "<base>-<n>" free in $taken, n from 2
     * ("kontakt" with "kontakt" and "kontakt-2" taken: "kontakt-3"). A numbered copy counts on from
     * its base when the base is taken too ("kontakt-2" with "kontakt" taken: "kontakt-3"); any other
     * anchor ending in a number is a base of its own ("covid-19": "covid-19-2").
     *
     * @param list<string> $taken
     */
    public static function nextFree(string $anchor, array $taken): string
    {
        if (!in_array($anchor, $taken, true)) {
            return $anchor;
        }
        $base = preg_match('/^(.+)-\d+$/', $anchor, $m) === 1 && in_array($m[1], $taken, true) ? $m[1] : $anchor;
        for ($n = 2; in_array($base . '-' . $n, $taken, true); $n++);

        return $base . '-' . $n;
    }

    /** A stored value as text: a string, or a locale map's value for $locale (else its first that is not blank). */
    private static function text(mixed $value, string $locale): string
    {
        if (is_array($value)) {
            $picked = $value[$locale] ?? null;
            if (!is_string($picked) || trim($picked) === '') {
                $picked = '';
                foreach ($value as $one) {
                    if (is_string($one) && trim($one) !== '') {
                        $picked = $one;
                        break;
                    }
                }
            }
            $value = $picked;
        }

        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }
}
