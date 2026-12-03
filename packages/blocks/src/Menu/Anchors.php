<?php

declare(strict_types=1);

namespace Preflow\Blocks\Menu;

use Preflow\Data\LocaleValue;
use Preflow\Data\Locales;
use Preflow\Validation\Blank;
use Preflow\Validation\Rules\Slug;

/**
 * A section's anchor, the "kontakt" of "#kontakt": the stored anchor, else the slug of its title.
 * The slug is the framework's (Preflow\Validation\Rules\Slug::clean()): lower case a-z and 0-9 with
 * single hyphens between, German umlauts and ß spelled out (ä → ae, ß → ss), other letters folded to
 * ASCII (é → e, ø → o), everything else a hyphen. The same on every platform (Normalizer, not iconv).
 *
 * One reading for every caller: fromStored() reads the stored block through the locale chain, and
 * BlockRegistry::localizedBlock() puts its result into a section's anchor field, so the menu
 * (BlockMenu), the uniqueness rule (Rules\UniqueAnchors), Folio's Duplicate and the rendered id all
 * see the same anchor.
 *
 * @since 0.100.0
 */
final class Anchors
{
    /** The slug of $text ("Über mich" → "ueber-mich"); '' for a text without a letter or digit. The framework's slug (Slug::clean()). */
    public static function of(string $text): string
    {
        return Slug::clean($text);
    }

    /**
     * The anchor of a block of $class (a MenuSection) in $locale: its anchor field's value as a
     * slug, else its title's slug; '' when both are blank. A locale map is read in $locale, else its
     * first value that is not blank. A block read through BlockRegistry::localizedBlock() carries its
     * anchor from fromStored() already (BlockMenu, UniqueAnchors and Folio's Duplicate read it so);
     * for a stored block with the site's locales, use fromStored().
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
     * The anchor of a stored block of $class (a MenuSection) in $locale, with the site's locales:
     * its anchor field as a slug, else its title's slug; '' when both are blank. Each value is read
     * through the locale chain ($locale, the fallback, the default; Locales::chain()), a blank value
     * (spaces, no-break or zero-width characters: Blank::text()) counting as missing, then any other
     * value that is not blank (a language the site no longer has). A map stored as JSON text is read
     * as a map.
     *
     * @param array<string, mixed> $block a stored block ("_block", "_uid", its fields)
     * @param class-string $class the block's class
     * @throws \InvalidArgumentException when $class is no MenuSection
     * @since 0.100.0
     */
    public static function fromStored(array $block, string $class, Locales $locales, string $locale): string
    {
        if (!is_subclass_of($class, MenuSection::class)) {
            throw new \InvalidArgumentException(sprintf('%s is no %s: it names no title and anchor fields.', $class, MenuSection::class));
        }
        $anchor = self::of(self::chained($block[$class::anchorField()] ?? null, $locales, $locale));

        return $anchor !== '' ? $anchor : self::of(self::chained($block[$class::titleField()] ?? null, $locales, $locale));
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

    /** A stored value as text through the locale chain, blank values skipped; '' when every one is blank. */
    private static function chained(mixed $value, Locales $locales, string $locale): string
    {
        $map = LocaleValue::map($value, $locales);
        $order = array_unique([...$locales->chain($locale), ...array_map('strval', array_keys($map))]);
        foreach ($order as $candidate) {
            $one = $map[$candidate] ?? null;
            if ((is_string($one) || is_int($one) || is_float($one)) && !Blank::text((string) $one)) {
                return trim((string) $one);
            }
        }

        return '';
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
