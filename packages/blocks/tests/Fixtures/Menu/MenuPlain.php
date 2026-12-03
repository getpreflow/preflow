<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Menu;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block that is no menu section, though it has fields of the same names. */
#[Block(key: 'menu_plain', label: 'Plain')]
final class MenuPlain
{
    #[BlockField(type: 'string')]
    public string $heading = '';

    #[BlockField(type: 'string')]
    public string $nav = '';
}
