<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Fixtures\Blocks;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\Menu\MenuSection;

/** A section whose anchor is one plain value for every language. */
#[Block(key: 'plain_anchored', label: 'Plain anchored section')]
final class PlainAnchorSectionBlock implements MenuSection
{
    #[BlockField(type: 'string', translatable: true)]
    public string $heading = '';

    #[BlockField(type: 'string')]
    public string $hash = '';

    #[BlockField(type: 'string')]
    public string $nav = '';

    public static function titleField(): string
    {
        return 'heading';
    }

    public static function anchorField(): string
    {
        return 'hash';
    }

    public static function menuLabelField(): string
    {
        return 'nav';
    }
}
