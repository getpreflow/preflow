<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Headings;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block whose rich text field lists its heading levels as []. */
#[Block(key: 'headings_empty', label: 'Headings')]
final class HeadingsEmpty
{
    #[BlockField(type: 'richtext', config: ['headings' => []])]
    public string $body = '';
}
