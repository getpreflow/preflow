<?php

declare(strict_types=1);

namespace Preflow\Data\Html;

/**
 * What a rich text editor left in rich text, removed (0.102.2). Through 0.102.0 Folio's editor
 * (Trix) wrote its paragraphs as <div>…<br><br></div>, and stored text gained empty lines at its
 * start and end. tidy() removes exactly that and nothing else:
 *
 * - Empty paragraphs at the start and at the end of the value: a <p> or <div> without attributes
 *   that holds nothing but line breaks, whitespace, no-break spaces and formatting (<strong>,
 *   <em>, … without attributes) around those. "<p><br></p>" alone becomes "".
 * - Line breaks at the start of the first paragraph and at the end of the last (a <p>, also
 *   inside formatting: "<p><em><br>Text" becomes "<p><em>Text").
 * - A <div> paragraph at the top level (no attributes, only text and inline content in it)
 *   becomes a <p>, without the line breaks at its end; line breaks inside stay. An empty one
 *   in the middle becomes a <p> with the same content ("<div><br></div>" becomes "<p><br></p>",
 *   "<div></div>" becomes "<p></p>"): an empty line between paragraphs may be meant.
 *
 * Everything else stays as it is: text, links, lists, headings, attributes, empty paragraphs
 * between others, a <div> with attributes or with blocks in it, and a bold line stays a bold
 * paragraph (no heading is guessed). HTML that needs none of this comes back byte for byte; HTML
 * that does is parsed as HTML5 (Dom\HTMLDocument, UTF-8) and written again, so entities stay
 * entities ("&amp;", "&lt;", "&nbsp;"), and a <pre> keeps the line break it starts with. A
 * second tidy() changes nothing. HTML in which nothing could change (mayChange(): no <div>, no
 * line break, no no-break space, no empty paragraph) is not parsed at all.
 *
 * Every rich text write runs it through stored() (RichTextValue: tidied, then cleaned);
 * `preflow richtext:check` lists stored values it would change (RichTextCheck).
 *
 * @since 0.102.2
 */
final class RichTextTidy
{
    /** reasons(): an empty paragraph or line break at the start. */
    public const string LEADING = 'leading empty line';

    /** reasons(): an empty paragraph or line break at the end. */
    public const string TRAILING = 'trailing empty line';

    /** reasons(): paragraphs written as <div>. */
    public const string DIV_PARAGRAPHS = 'div paragraphs';

    /** Formatting a blank line may sit in, and line breaks are looked for in. */
    private const array FORMATTING = ['strong', 'em', 'b', 'i', 'u', 's', 'del', 'ins', 'span', 'small', 'sub', 'sup', 'mark'];

    /** What a <div> paragraph may hold (besides text) to be written as a <p>. */
    private const array PHRASING = [
        'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'img', 'ins',
        'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr',
    ];

    /** ASCII whitespace, which HTML collapses (a no-break space is not). */
    private const string SPACE = " \t\n\r\f";

    /** $html with the editor's leftovers removed; unchanged (the same bytes) when it has none. */
    public static function tidy(string $html): string
    {
        return self::run($html)[0];
    }

    /**
     * What tidy() would change in $html, in this order: LEADING, TRAILING, DIV_PARAGRAPHS; [] when
     * nothing.
     *
     * @return list<string>
     */
    public static function reasons(string $html): array
    {
        return self::run($html)[1];
    }

    /**
     * What every rich text write stores (RichTextValue's write step): $html tidied, then cleaned
     * with $cleaner; tidied and cleaned once more when the cleaned text still has something to
     * tidy (the cleaner removed what made a paragraph look full). Clean HTML comes back as the
     * cleaner writes it, and a second call keeps its bytes. Compare a text with what a write
     * stored through this, not through the cleaner alone.
     */
    public static function stored(HtmlCleaner $cleaner, string $html): string
    {
        if ($html === '') {
            return '';
        }
        $clean = $cleaner->clean(self::tidy($html));
        $again = self::tidy($clean);

        return $again === $clean ? $clean : $cleaner->clean($again);
    }

    /**
     * Whether tidy() could change $html, decided without parsing it: false when it holds no <div,
     * no <br, no no-break space or whitespace character reference (as a character or an entity,
     * such as "&#32;", "&Tab;" or "&NewLine;"), no paragraph without text ("<p></p>",
     * "<p> <strong></strong> </p>") and as many </p> as <p> (a stray </p> is parsed as an empty
     * paragraph). True says only "parse it to know".
     */
    public static function mayChange(string $html): bool
    {
        if (trim($html, self::SPACE) === '' || !str_contains($html, '<')) {
            return false;
        }

        return stripos($html, '<div') !== false
            || stripos($html, '<br') !== false
            || str_contains($html, "\u{a0}")
            || preg_match('~&(?:nbsp|tab|newline|#0*(?:9|10|13|32|160)|#x0*(?:9|a|d|20|a0));~i', $html) === 1
            || preg_match('~<p(?:[\s/][^>]*)?>(?:\s|<[^>]*>)*</p\s*>~i', $html) === 1
            || preg_match_all('~<p[\s>/]~i', $html) !== preg_match_all('~</p\s*>~i', $html);
    }

    /** @return array{0: string, 1: list<string>} */
    private static function run(string $html): array
    {
        if (!self::mayChange($html)) {
            return [$html, []];
        }
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        $body = $doc->body;
        if ($body === null) {
            return [$html, []];
        }

        $leading = self::dropEdge($body, true);
        $trailing = self::dropEdge($body, false);
        $divs = false;
        foreach (iterator_to_array($body->childNodes) as $node) {
            if ($node instanceof \Dom\Element && self::isDivParagraph($node)) {
                self::toParagraph($doc, $node);
                $divs = true;
            }
        }
        $first = self::edgeBlock($body, true);
        if ($first !== null && $first->localName === 'p' && !self::blankChildren($first) && self::stripBreaks($first, true)) {
            $leading = true;
        }
        $last = self::edgeBlock($body, false);
        if ($last !== null && $last->localName === 'p' && !self::blankChildren($last) && self::stripBreaks($last, false)) {
            $trailing = true;
        }

        $reasons = array_keys(array_filter([self::LEADING => $leading, self::TRAILING => $trailing, self::DIV_PARAGRAPHS => $divs]));
        if ($reasons === []) {
            return [$html, []];
        }
        // The parse drops the line break right after <pre> (and <textarea>, <listing>), and the
        // serialiser does not write one: given back, a block that starts with a line break keeps it.
        foreach ($body->querySelectorAll('pre, textarea, listing') as $block) {
            if ($block->firstChild instanceof \Dom\Text && str_starts_with($block->firstChild->data, "\n")) {
                $block->firstChild->data = "\n" . $block->firstChild->data;
            }
        }
        $out = $body->innerHTML;

        return [trim($out, self::SPACE) === '' ? '' : $out, $reasons];
    }

    /**
     * Removes the empty paragraphs at the start ($start) or end of $body, with the whitespace
     * around them on that side. Whether any was removed.
     */
    private static function dropEdge(\Dom\HTMLElement $body, bool $start): bool
    {
        $dropped = false;
        $spaces = [];
        $node = $start ? $body->firstChild : $body->lastChild;
        while ($node !== null) {
            $next = $start ? $node->nextSibling : $node->previousSibling;
            if ($node instanceof \Dom\Text && trim($node->data, self::SPACE) === '') {
                $spaces[] = $node;
            } elseif ($node instanceof \Dom\Element && in_array($node->localName, ['p', 'div'], true) && !$node->hasAttributes() && self::blankChildren($node)) {
                $node->remove();
                $dropped = true;
            } else {
                break;
            }
            $node = $next;
        }
        if ($dropped) {
            foreach ($spaces as $space) {
                $space->remove();
            }
        }

        return $dropped;
    }

    /** Whether every child of $el is blank: whitespace, no-break spaces, line breaks, formatting of those. */
    private static function blankChildren(\Dom\Element $el): bool
    {
        foreach ($el->childNodes as $child) {
            if ($child instanceof \Dom\Text) {
                if (trim(str_replace("\u{a0}", ' ', $child->data), self::SPACE) !== '') {
                    return false;
                }
            } elseif ($child instanceof \Dom\Element) {
                if ($child->localName === 'br') {
                    continue;
                }
                if (!in_array($child->localName, self::FORMATTING, true) || $child->hasAttributes() || !self::blankChildren($child)) {
                    return false;
                }
            } else {
                return false;
            }
        }

        return true;
    }

    /** A top-level <div> without attributes that holds only text and inline content: an editor's paragraph. */
    private static function isDivParagraph(\Dom\Element $el): bool
    {
        return $el->localName === 'div' && !$el->hasAttributes() && self::phrasingOnly($el);
    }

    private static function phrasingOnly(\Dom\Element $el): bool
    {
        foreach ($el->childNodes as $child) {
            if ($child instanceof \Dom\Element && (!in_array($child->localName, self::PHRASING, true) || !self::phrasingOnly($child))) {
                return false;
            }
            if (!$child instanceof \Dom\Element && !$child instanceof \Dom\Text) {
                return false;
            }
        }

        return true;
    }

    /** Replaces the <div> paragraph $div with a <p> of its content, without the line breaks at its end (unless it is empty). */
    private static function toParagraph(\Dom\HTMLDocument $doc, \Dom\Element $div): void
    {
        $p = $doc->createElement('p');
        while ($div->firstChild !== null) {
            $p->appendChild($div->firstChild);
        }
        if (!self::blankChildren($p)) {
            self::stripBreaks($p, false);
        }
        $div->replaceWith($p);
    }

    /** The first ($start) or last element at the top level, past whitespace; null when text or nothing is there. */
    private static function edgeBlock(\Dom\HTMLElement $body, bool $start): ?\Dom\Element
    {
        $node = $start ? $body->firstChild : $body->lastChild;
        while ($node instanceof \Dom\Text && trim($node->data, self::SPACE) === '') {
            $node = $start ? $node->nextSibling : $node->previousSibling;
        }

        return $node instanceof \Dom\Element ? $node : null;
    }

    /**
     * Removes the line breaks at the start ($start) or end of $el, with the whitespace beside
     * them, also inside formatting without attributes there; formatting left empty goes too. Stops
     * at the first content. Whether anything was removed. Never applied to a blank paragraph.
     */
    private static function stripBreaks(\Dom\Element $el, bool $start): bool
    {
        $removed = false;
        $spaces = [];
        while (($node = $start ? $el->firstChild : $el->lastChild) !== null) {
            if ($node instanceof \Dom\Text && trim($node->data, self::SPACE) === '') {
                // Whitespace goes only together with a break it stands beside.
                $node->remove();
                $spaces[] = $node;
                continue;
            }
            if ($node instanceof \Dom\Element && $node->localName === 'br') {
                $node->remove();
                $removed = true;
                $spaces = [];
                continue;
            }
            if ($node instanceof \Dom\Element && in_array($node->localName, self::FORMATTING, true) && !$node->hasAttributes()) {
                if (self::stripBreaks($node, $start)) {
                    $removed = true;
                    $spaces = [];
                    if ($node->firstChild === null) {
                        $node->remove();
                        continue;
                    }
                }
            }
            break;
        }
        // Whitespace taken off with no break beside it is put back as it was.
        foreach (array_reverse($spaces) as $space) {
            $start ? $el->insertBefore($space, $el->firstChild) : $el->appendChild($space);
        }

        return $removed;
    }
}
