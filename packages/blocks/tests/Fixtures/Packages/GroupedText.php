<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block of the fixture package that states its groups by the order of its lists (first group: Text). */
#[Block(key: 'g_text', label: 'g_text', group: 'Text')]
final class GroupedText
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
