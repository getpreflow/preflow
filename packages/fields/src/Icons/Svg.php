<?php

declare(strict_types=1);

namespace Preflow\Fields\Icons;

/**
 * Inline SVG for a page (internal): sanitize() keeps a file's drawing and drops what could run or load
 * something; withClass() puts a class on the root element.
 *
 * @internal
 * @since 0.100.0
 */
final class Svg
{
    private const string NAMESPACE = 'http://www.w3.org/2000/svg';

    /**
     * The elements an icon keeps (compared in lower case): shapes, groups, definitions, references,
     * gradients, clips, masks and patterns. Everything else goes with its content: script, style,
     * text, title and desc (the icon is aria-hidden), animations (one can set an href), links,
     * images, and every HTML name (a browser's HTML parser leaves the SVG at some of them).
     */
    private const array ALLOWED = [
        'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'defs', 'use',
        'symbol', 'clippath', 'mask', 'lineargradient', 'radialgradient', 'stop', 'pattern',
    ];

    /**
     * The SVG with only the elements of ALLOWED (in the root's namespace), without event handler
     * attributes (on…), style attributes (a strict CSP blocks them in inline SVG) and links that
     * leave the document (an href or xlink:href that does not start with "#", any attribute with a
     * url() that does not start with "#", such as fill or cursor), and with
     * aria-hidden="true" focusable="false" on the root. Comments stay only as direct children of the
     * root (a licence's attribution) and only when an HTML parser cannot read them otherwise (no
     * "<" or ">", not starting or ending with "-"); text, CDATA and processing instructions go.
     * '' when it is no SVG: XML that does not parse, a root that is no <svg>, or a document that
     * declares entities.
     */
    public static function sanitize(string $xml): string
    {
        if (trim($xml) === '') {
            return '';
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $loaded ? $doc->documentElement : null;
        if ($root === null || strtolower($root->localName ?? '') !== 'svg') {
            return '';
        }
        if ($doc->doctype !== null) {
            if ($doc->doctype->entities->length > 0) {
                return '';
            }
            $doc->removeChild($doc->doctype);
        }
        $namespace = $root->namespaceURI;
        if ($namespace !== null && $namespace !== self::NAMESPACE) {
            return '';
        }
        self::clean($root, $namespace, true);
        $root->setAttribute('aria-hidden', 'true');
        $root->setAttribute('focusable', 'false');

        $svg = $doc->saveXML($root);

        return is_string($svg) ? $svg : '';
    }

    /**
     * The SVG with $class on its root (after a class it already has); the SVG as it is for an empty
     * class, '' when it does not parse.
     */
    public static function withClass(string $svg, string $class): string
    {
        $class = trim($class);
        if ($svg === '' || $class === '') {
            return $svg;
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($svg, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $loaded ? $doc->documentElement : null;
        if ($root === null) {
            return '';
        }
        $own = trim($root->getAttribute('class'));
        $root->setAttribute('class', $own === '' ? $class : $own . ' ' . $class);
        $html = $doc->saveXML($root);

        return is_string($html) ? $html : '';
    }

    private static function clean(\DOMElement $element, ?string $namespace, bool $root = false): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->localName ?? $attribute->nodeName);
            $external = ($name === 'href' && !str_starts_with(trim($attribute->value), '#')) || self::loadsElsewhere($attribute->value);
            if (str_starts_with($name, 'on') || $name === 'style' || $external) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            $keep = match (true) {
                $child instanceof \DOMElement => $child->namespaceURI === $namespace && in_array(strtolower($child->localName ?? ''), self::ALLOWED, true),
                $child instanceof \DOMComment => $root && self::plainComment($child->data),
                default => false,
            };
            if (!$keep) {
                $element->removeChild($child);
            } elseif ($child instanceof \DOMElement) {
                self::clean($child, $namespace);
            }
        }
    }

    /**
     * Whether an attribute's value names another document through CSS url() (fill, mask, clip-path,
     * filter, cursor and every other presentation attribute): each url() must point into this
     * document ("url(#g)"). A value with a CSS escape and a "(" counts as one too, since an escaped
     * "url" is still one.
     */
    private static function loadsElsewhere(string $value): bool
    {
        if (str_contains($value, '\\') && str_contains($value, '(')) {
            return true;
        }
        preg_match_all('/url\(\s*[\'"]?\s*(.?)/i', $value, $m);
        foreach ($m[1] as $first) {
            if ($first !== '#') {
                return true;
            }
        }

        return false;
    }

    /** A comment an HTML parser reads as one comment: no "<" or ">", not starting or ending with "-". */
    private static function plainComment(string $data): bool
    {
        return !str_contains($data, '<') && !str_contains($data, '>') && !str_starts_with($data, '-') && !str_ends_with($data, '-');
    }
}
