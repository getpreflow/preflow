<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A second block of the fixture package's first group (Text), listed after its picture. */
#[Block(key: 'g_quote', label: 'g_quote', group: 'Text')]
final class GroupedQuote
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
