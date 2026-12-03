<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Menu;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\Menu\MenuSection;

/** A section of a one-page site: its title, anchor and menu label name its menu entry; it may hold more of its kind. */
#[Block(key: 'menu_part', label: 'Part')]
final class MenuPart implements MenuSection
{
    #[BlockField(type: 'string', translatable: true)]
    public string $heading = '';

    #[BlockField(type: 'string', translatable: true)]
    public string $hash = '';

    #[BlockField(type: 'string', translatable: true)]
    public string $nav = '';

    #[BlockField(type: 'blocks', allowed: ['menu_part', 'menu_plain'])]
    public array $inner = [];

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
