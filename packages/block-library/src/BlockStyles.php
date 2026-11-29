<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary;

use Preflow\View\AssetCollector;

/**
 * The CSS of the package's blocks: each block adds its own file (X/X.css) once per page, keyed
 * "pf-<key>", into the page's style element with its CSP nonce, never as a style attribute.
 *
 * Every block's CSS reads the shared custom properties below with these defaults, so a site sets
 * one of them once (on :root, or on a section) and every block of the library follows; a block's
 * own properties are --pf-<key>-*, named in its file's opening comment.
 *
 * @since 0.95.0
 */
final class BlockStyles
{
    /** The shared custom properties and the default each block's CSS reads them with. */
    public const array SHARED = [
        // The space around a block (and inside one between its parts).
        '--pf-block-gap' => '1.5rem',
        // The corner radius of a block's boxes and images.
        '--pf-block-radius' => '0.5rem',
        // The accent colour: a quote's bar, a link, a button.
        '--pf-block-accent' => 'currentColor',
        // Secondary text: a caption, a quote's author.
        '--pf-block-muted' => 'color-mix(in srgb, currentColor 60%, transparent)',
        // The background of a block's boxes (a card, a FAQ item).
        '--pf-block-surface' => 'transparent',
        // Lines and borders: a divider, a table's rules.
        '--pf-block-border' => 'color-mix(in srgb, currentColor 20%, transparent)',
    ];

    /**
     * $file's CSS, once per page under $key ("pf-<key>"). Outside the CSS scope of the component
     * the block renders in (a block's resolveState() runs in its parent's scope, which would
     * prefix every selector); the scope is restored afterwards.
     */
    public static function add(AssetCollector $assets, string $file, string $key): void
    {
        $scope = $assets->getCssScope();
        $assets->setCssScope(null);
        try {
            $assets->addCss((string) file_get_contents($file), $key);
        } finally {
            $assets->setCssScope($scope);
        }
    }
}
