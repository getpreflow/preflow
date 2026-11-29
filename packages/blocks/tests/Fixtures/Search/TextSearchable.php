<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Search;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block field whose "searchable" is text, not a boolean: refused when the blocks load. */
#[Block(key: 'text_searchable', label: 'Text searchable')]
final class TextSearchable
{
    #[BlockField(type: 'string', config: ['searchable' => 'false'])]
    public string $note = '';
}
