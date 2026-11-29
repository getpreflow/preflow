<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block offered only inside a block that lists it (#[Block(nested: true)]). */
#[Block(key: 'faq_item', label: 'Question', group: 'Library', nested: true)]
final class LibraryFaqItem
{
    #[BlockField(type: 'string', validate: ['required'])]
    public string $question = '';
}
