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

    /** Elements that run code or embed other documents, and <style> (a strict CSP blocks it in inline SVG). */
    private const array DROPPED = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'style'];

    private const array ANIMATIONS = ['animate', 'set', 'animatemotion', 'animatetransform'];

    /**
     * The SVG without scripts, event handler attributes (on…), styles (`<style>` and style
     * attributes: a strict CSP blocks them in inline SVG), foreignObject, embedded documents,
     * animations of an href or a handler, processing instructions and links that leave the document
     * (an href or xlink:href that does not start with "#"), and with aria-hidden="true"
     * focusable="false" on the root. Elements of another namespace than the root's (an editor's
     * metadata, HTML) are dropped too. '' when it is no SVG: XML that does not parse, a root that is
     * no <svg>, or a document that declares entities.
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
        self::clean($root, $namespace);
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

    private static function clean(\DOMElement $element, ?string $namespace): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->localName ?? $attribute->nodeName);
            $external = $name === 'href' && !str_starts_with(trim($attribute->value), '#');
            if (str_starts_with($name, 'on') || $name === 'style' || $external) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof \DOMProcessingInstruction) {
                $element->removeChild($child);
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $name = strtolower($child->localName ?? '');
            $animatesLink = in_array($name, self::ANIMATIONS, true) && self::animatesLink($child);
            if ($child->namespaceURI !== $namespace || in_array($name, self::DROPPED, true) || $animatesLink) {
                $element->removeChild($child);
                continue;
            }
            self::clean($child, $namespace);
        }
    }

    private static function animatesLink(\DOMElement $animation): bool
    {
        $target = strtolower(trim($animation->getAttribute('attributeName')));

        return str_ends_with($target, 'href') || str_starts_with($target, 'on');
    }
}
