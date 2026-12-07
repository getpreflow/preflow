<?php

declare(strict_types=1);

namespace Preflow\Data\Html;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * The core's HtmlCleaner over symfony/html-sanitizer. standard() is the config Folio's rich text
 * field used through 0.92 (safe elements, relative links and relative media), so HTML Folio saved
 * comes back byte for byte. The sanitizer is built on the first clean(), so a request that never
 * writes rich text does not pay for it.
 *
 * It takes texts of any length. Through 0.100 it kept Symfony's default input cap, so a rich text
 * over 20 000 bytes lost its end on every save and render; since 0.101 nothing is cut.
 *
 * @since 0.93.0
 */
final class SymfonyHtmlCleaner implements HtmlCleaner
{
    /** The start tag of a block that keeps the line break it begins with (see clean()); group 1 is the tag. */
    private const string PRE_START = '~(<(?:pre|textarea|listing)(?:\s[^>]*)?>)(?=\n)~i';

    /** Test hook: how many real sanitizers were built. */
    public static int $built = 0;

    private ?HtmlSanitizerInterface $inner = null;

    /** @param \Closure(): HtmlSanitizerInterface $factory */
    public function __construct(private readonly \Closure $factory)
    {
    }

    public static function standard(): self
    {
        return new self(static function (): HtmlSanitizerInterface {
            self::$built++;

            return new HtmlSanitizer(
                (new HtmlSanitizerConfig())
                    ->allowSafeElements()
                    ->allowRelativeLinks()
                    ->allowRelativeMedias()
                    // No input cap (since 0.101): Symfony's default cut every text over 20 000 bytes.
                    ->withMaxInputLength(-1),
            );
        });
    }

    public function clean(string $html): string
    {
        // HTML drops one line break right after <pre> (and <textarea>, <listing>) when it parses, so a
        // block that starts with a line break needs one more in the written HTML to keep it.
        return preg_replace(self::PRE_START, "\$1\n", $this->sanitizer()->sanitize($html)) ?? '';
    }

    /**
     * The Symfony sanitizer clean() uses, built on the first call: for code that needs Symfony's
     * interface (its sanitizeFor()), such as Folio's deprecated LazyHtmlSanitizer.
     */
    public function sanitizer(): HtmlSanitizerInterface
    {
        return $this->inner ??= ($this->factory)();
    }
}
