<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A block the fixture library package offers on request. */
#[Block(key: 'gallery', label: 'Gallery', group: 'Library')]
final class LibraryGallery
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
