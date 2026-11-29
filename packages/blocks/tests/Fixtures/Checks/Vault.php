<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Checks;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A data-only block with a key-shaped label (translated from the site's lang/) and a field declared hidden. */
#[Block(key: 'vault', label: 'site.blocks.vault')]
final class Vault
{
    #[BlockField(type: 'string')]
    public string $title = '';

    #[BlockField(type: 'string', config: ['hidden' => true])]
    public string $code = '';
}
