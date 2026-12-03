<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Fixtures\Blocks;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\Menu\MenuSection;

/** A section of a one-page site whose title and anchor are translatable. */
#[Block(key: 'anchored', label: 'Anchored section')]
final class AnchoredSectionBlock implements MenuSection
{
    #[BlockField(type: 'string', translatable: true)]
    public string $heading = '';

    #[BlockField(type: 'string', translatable: true)]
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
