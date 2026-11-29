<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** The fixture package's always-on block (extra.preflow.blocks), of its last group (Arrange). */
#[Block(key: 'g_arrange', label: 'g_arrange', group: 'Arrange')]
final class GroupedArrange
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
