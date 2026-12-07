<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Headings;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block whose rich text field lists its heading levels as [2, 3, 4]. */
#[Block(key: 'headings_valid', label: 'Headings')]
final class HeadingsValid
{
    #[BlockField(type: 'richtext', config: ['headings' => [2, 3, 4]])]
    public string $body = '';
}
