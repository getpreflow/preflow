<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Headings;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block whose rich text field lists its heading levels as [2, 2]. */
#[Block(key: 'headings_twice', label: 'Headings')]
final class HeadingsTwice
{
    #[BlockField(type: 'richtext', config: ['headings' => [2, 2]])]
    public string $body = '';
}
