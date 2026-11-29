<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Locales;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A data-only block with a translatable text: Figure's template prints it. */
#[Block(key: 'figure_note', label: 'Note')]
final class FigureNote
{
    #[BlockField(type: 'string', translatable: true)]
    public string $text = '';
}
