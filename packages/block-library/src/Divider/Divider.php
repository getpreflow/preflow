<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Divider;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\View\AssetCollector;

/**
 * The divider block: a line between two sections (<hr>, a thematic break) or only space (an empty
 * <div aria-hidden="true">, nothing a screen reader announces), small, medium or large.
 *
 * The template gets kind and size, always one of the options: an empty value or one no option has
 * (stored by an import, or by a later release) renders the default.
 *
 * @since 0.95.0
 */
#[Block(key: 'divider', label: 'block-library.divider.label', group: 'block-library.groups.layout', icon: 'divider', description: 'block-library.divider.description')]
final class Divider extends BlockComponent
{
    public const array KINDS = ['line', 'space'];

    public const array SIZES = ['s', 'm', 'l'];

    #[BlockField(type: 'select', label: 'block-library.divider.fields.kind.label', help: 'block-library.divider.fields.kind.help', config: [
        'options' => ['line' => 'block-library.divider.options.kind.line', 'space' => 'block-library.divider.options.kind.space'],
        'default' => 'line',
    ])]
    public string $kind = 'line';

    #[BlockField(type: 'select', label: 'block-library.divider.fields.size.label', help: 'block-library.divider.fields.size.help', config: [
        'options' => ['s' => 'block-library.divider.options.size.s', 'm' => 'block-library.divider.options.size.m', 'l' => 'block-library.divider.options.size.l'],
        'default' => 'm',
    ])]
    public string $size = 'm';

    public function __construct(private readonly AssetCollector $assets) {}

    public function resolveState(): void
    {
        $this->kind = in_array($this->kind, self::KINDS, true) ? $this->kind : 'line';
        $this->size = in_array($this->size, self::SIZES, true) ? $this->size : 'm';

        BlockStyles::add($this->assets, __DIR__ . '/Divider.css', 'pf-divider');
    }
}
