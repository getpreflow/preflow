<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Quotes;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The quotes block: several quotes side by side, in one to three columns. Each is the "quote"
 * block (still offered on its own, at the top level, as before; here it is the one block the field
 * allows), printed by the quote block's own template, so a quote in this grid is the same <figure>
 * as a quote on its own.
 *
 * The template gets columns ("1" to "3", else "3") and quotes, the stored quote blocks to print in
 * the editor's order, each handed to blocks(). A quote without text is left out (it would print
 * nothing), as is anything that is not a quote block; none left: the block renders nothing (no CSS).
 *
 * @since 0.100.0
 */
#[Block(key: 'quotes', label: 'block-library.quotes.label', group: 'block-library.groups.content', icon: 'quotes', description: 'block-library.quotes.description')]
final class Quotes extends BlockComponent
{
    public const array COLUMNS = ['1', '2', '3'];

    /** @var array<mixed> the stored quote blocks (each an array with "_block" => "quote"; anything else is skipped) */
    #[BlockField(type: 'blocks', label: 'block-library.quotes.fields.quotes.label', allowed: ['quote'], min: 1)]
    public array $quotes = [];

    #[BlockField(type: 'select', label: 'block-library.quotes.fields.columns.label', config: [
        'options' => ['1' => 'block-library.quotes.options.columns.1', '2' => 'block-library.quotes.options.columns.2', '3' => 'block-library.quotes.options.columns.3'],
        'default' => '3',
    ])]
    public string $columns = '3';

    public function __construct(private readonly AssetCollector $assets) {}

    public function resolveState(): void
    {
        $this->columns = in_array($this->columns, self::COLUMNS, true) ? $this->columns : '3';
        $this->quotes = array_values(array_filter(
            $this->quotes,
            static fn (mixed $quote): bool => is_array($quote)
                && ($quote['_block'] ?? null) === 'quote'
                && is_string($quote['quote'] ?? null)
                && !Blank::text($quote['quote']),
        ));
        if ($this->quotes === []) {
            return;
        }

        BlockStyles::add($this->assets, __DIR__ . '/Quotes.css', 'pf-quotes');
    }
}
