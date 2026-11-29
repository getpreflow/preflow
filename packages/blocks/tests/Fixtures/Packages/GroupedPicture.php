<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** The fixture package's block of its second group (Pictures). */
#[Block(key: 'g_picture', label: 'g_picture', group: 'Pictures')]
final class GroupedPicture
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
