<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Fixtures\Blocks;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** Data-only block whose select options are labelled by plain text and by a key of the site's lang files. */
#[Block(key: 'print_size', label: 'Print size')]
final class PrintSizeBlock
{
    #[BlockField(type: 'select', label: 'Size', config: [
        'options' => ['s' => 'Small print', 'l' => 'site.blocks.print.large'],
        'display' => 'select',
    ])]
    public string $size = '';
}
