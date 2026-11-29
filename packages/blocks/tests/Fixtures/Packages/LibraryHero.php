<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block the fixture library package offers on request (extra.preflow.blocks-on-request). */
#[Block(key: 'hero', label: 'Hero', group: 'Library')]
final class LibraryHero
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
