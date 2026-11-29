<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block offering its nested-only items (extra.preflow.blocks-on-request). */
#[Block(key: 'faq', label: 'FAQ', group: 'Library')]
final class LibraryFaq
{
    #[BlockField(type: 'blocks', allowed: ['faq_item'])]
    public array $items = [];
}
