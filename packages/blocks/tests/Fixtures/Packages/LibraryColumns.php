<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** An always-on block of the fixture library package (extra.preflow.blocks). */
#[Block(key: 'lib_columns', label: 'Columns', group: 'Library')]
final class LibraryColumns
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
