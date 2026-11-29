<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A site's block (config/blocks.php 'classes') replacing the fixture package's first block, in a group of its own. */
#[Block(key: 'g_text', label: 'g_text', group: 'Site')]
final class SiteGroupedText
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
