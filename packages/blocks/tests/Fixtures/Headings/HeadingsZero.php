<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Headings;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block whose rich text field lists its heading levels as [0]. */
#[Block(key: 'headings_zero', label: 'Headings')]
final class HeadingsZero
{
    #[BlockField(type: 'richtext', config: ['headings' => [0]])]
    public string $body = '';
}
