<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** Another package's always-on block with the library's hero key. */
#[Block(key: 'hero', label: 'Other hero')]
final class OtherHero
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
