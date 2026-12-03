<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Checks;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A container whose blocks field takes every block but itself ("except", since 0.100). */
#[Block(key: 'shelf', label: 'Shelf')]
final class Shelf
{
    #[BlockField(type: 'blocks', except: ['shelf'])]
    public array $items = [];
}
