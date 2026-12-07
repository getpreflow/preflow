<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Headings;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block whose rich text field lists its heading levels as [7]. */
#[Block(key: 'headings_high', label: 'Headings')]
final class HeadingsHigh
{
    #[BlockField(type: 'richtext', config: ['headings' => [7]])]
    public string $body = '';
}
