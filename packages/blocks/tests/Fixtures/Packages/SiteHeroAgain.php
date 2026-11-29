<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Packages;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A second site block with the key hero: two site classes with one key still fail. */
#[Block(key: 'hero', label: 'Second site hero')]
final class SiteHeroAgain
{
    #[BlockField(type: 'string')]
    public string $title = '';
}
