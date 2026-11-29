<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Locales;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;

/**
 * A component block with a translatable title, an object that is no locale map (an asset's
 * {de, url}: "de" a configured locale, "url" shaped like a code), a caption that is not translatable,
 * data-only notes and child figures.
 */
#[Block(key: 'figure', label: 'Figure')]
final class Figure extends BlockComponent
{
    #[BlockField(type: 'string', translatable: true)]
    public string $title = '';

    #[BlockField(type: 'string')]
    public mixed $caption = '';

    #[BlockField(type: 'asset')]
    public array $image = [];

    #[BlockField(type: 'blocks', allowed: ['figure_note'])]
    public array $notes = [];

    #[BlockField(type: 'blocks', allowed: ['figure'])]
    public array $children = [];
}
