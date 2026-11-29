<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Fixtures\Blocks;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** Data-only block with a field declared hidden (Folio's form edits it, no API writes it) and nested keepers. */
#[Block(key: 'keeper', label: 'Keeper')]
final class KeeperBlock
{
    #[BlockField(type: 'string')]
    public string $title = '';

    #[BlockField(type: 'string', config: ['hidden' => true])]
    public string $code = '';

    #[BlockField(type: 'blocks', allowed: ['keeper'])]
    public array $children = [];
}
