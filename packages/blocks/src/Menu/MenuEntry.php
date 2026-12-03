<?php

declare(strict_types=1);

namespace Preflow\Blocks\Menu;

/**
 * One entry of a one-page site's menu: the section's anchor (link to "#<anchor>"), its label in
 * the menu's locale and the block's uid.
 *
 * @since 0.100.0
 */
final readonly class MenuEntry
{
    public function __construct(
        public string $anchor,
        public string $label,
        public string $uid,
    ) {}
}
