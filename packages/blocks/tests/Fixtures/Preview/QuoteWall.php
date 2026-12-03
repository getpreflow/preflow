<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Preview;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;

/** A component block whose template prints its data-only quotes itself, each marked with block_mark(). */
#[Block(key: 'quote_wall', label: 'Quote wall')]
final class QuoteWall extends BlockComponent
{
    /** @var array<mixed> */
    #[BlockField(type: 'blocks', allowed: ['quote'])]
    public array $quotes = [];
}
