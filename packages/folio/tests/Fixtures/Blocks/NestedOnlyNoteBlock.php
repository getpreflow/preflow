<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Fixtures\Blocks;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block offered only inside a list that lists it (#[Block(nested: true)]). */
#[Block(key: 'nested_note', label: 'Nested note', nested: true)]
final class NestedOnlyNoteBlock
{
    #[BlockField(type: 'string')]
    public string $text = '';
}
