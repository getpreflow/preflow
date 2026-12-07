<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Headings;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block whose rich text field lists its heading levels as ['h2']. */
#[Block(key: 'headings_name', label: 'Headings')]
final class HeadingsName
{
    #[BlockField(type: 'richtext', config: ['headings' => ['h2']])]
    public string $body = '';
}
