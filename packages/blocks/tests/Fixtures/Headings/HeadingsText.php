<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Headings;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block whose rich text field lists its heading levels as '2'. */
#[Block(key: 'headings_text', label: 'Headings')]
final class HeadingsText
{
    #[BlockField(type: 'richtext', config: ['headings' => '2'])]
    public string $body = '';
}
