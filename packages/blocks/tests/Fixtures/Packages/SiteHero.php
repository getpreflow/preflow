<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A site's block (config/blocks.php 'classes') with a package block's key: it replaces that block. */
#[Block(key: 'hero', label: 'Site hero')]
final class SiteHero
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
