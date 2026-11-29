<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Table;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Fields\Values\Table as TableValue;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The table block: a table of plain-text cells (preflow/fields' table field: an optional header
 * row, each cell translatable on its own) in a <figure>, drawn by table_html() (the header cells
 * as <th scope="col">, every text escaped, each cell in the page's language), with the editor's
 * caption in a <figcaption> before it when given: it names the table. A wide table scrolls
 * sideways inside the block (pf-table__scroll) instead of widening the page.
 *
 * The template gets table (the stored table as Table::fromStored() reads it, short rows padded;
 * null when it is empty or no table, and then the block renders nothing) and caption (trimmed, ''
 * when not given), printed as table_html(table).
 *
 * @since 0.95.0
 */
#[Block(key: 'table', label: 'block-library.table.label', group: 'block-library.groups.media', icon: 'table', description: 'block-library.table.description')]
final class Table extends BlockComponent
{
    /** @var mixed the stored table: {head, rows}, or JSON text of it; null when there is none */
    #[BlockField(type: 'table', label: 'block-library.table.fields.table.label', help: 'block-library.table.fields.table.help', validate: ['required'])]
    public mixed $table = null;

    #[BlockField(type: 'string', label: 'block-library.table.fields.caption.label', help: 'block-library.table.fields.caption.help', translatable: true)]
    public string $caption = '';

    public function __construct(private readonly AssetCollector $assets) {}

    public function resolveState(): void
    {
        $this->table = TableValue::fromStored($this->table)?->toStored();
        $this->caption = Blank::text($this->caption) ? '' : trim($this->caption);

        BlockStyles::add($this->assets, __DIR__ . '/Table.css', 'pf-table');
    }
}
