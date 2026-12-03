<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\IconList;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\BlockRenderer;
use Preflow\Fields\Icons\IconSets;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The icon list block: short entries (the nested, data-only "icon_list_item" blocks), each an icon
 * and a text, in one to four columns, with an optional title above them as an <h3>.
 *
 * The template gets title (trimmed), columns ("1" to "4", else "4") and items, the entries to show
 * in the editor's order, each {icon (the inline SVG of the site's first icon set, drawn by
 * IconSets::html(), printed as it is; '' without an icon, or when the set has none of that name),
 * text (trimmed), mark (its preview marks, BlockRenderer::markOf(), printed as they are on the
 * entry's element: '' outside the live preview; since 0.102)}. An entry without text is left out. With neither a title nor an entry the block
 * renders nothing; a title alone renders the title.
 *
 * @since 0.100.0
 */
#[Block(key: 'icon_list', label: 'block-library.icon_list.label', group: 'block-library.groups.content', icon: 'icon-list', description: 'block-library.icon_list.description')]
final class IconList extends BlockComponent
{
    private const array COLUMNS = ['1', '2', '3', '4'];

    #[BlockField(type: 'string', label: 'block-library.icon_list.fields.title.label', translatable: true)]
    public string $title = '';

    /** @var array<mixed> the stored entries (each an array with "_block" => "icon_list_item"; anything else is skipped) */
    #[BlockField(type: 'blocks', label: 'block-library.icon_list.fields.items.label', allowed: ['icon_list_item'])]
    public array $items = [];

    #[BlockField(type: 'select', label: 'block-library.icon_list.fields.columns.label', config: [
        'options' => ['1' => 'block-library.icon_list.options.columns.1', '2' => 'block-library.icon_list.options.columns.2', '3' => 'block-library.icon_list.options.columns.3', '4' => 'block-library.icon_list.options.columns.4'],
        'default' => '4',
    ])]
    public string $columns = '4';

    /** @var list<array{icon: string, text: string, mark: string}> */
    public array $entries = [];

    public bool $visible = false;

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly IconSets $icons,
        private readonly BlockRenderer $renderer,
    ) {}

    public function resolveState(): void
    {
        $this->title = Blank::text($this->title) ? '' : trim($this->title);
        $this->columns = in_array($this->columns, self::COLUMNS, true) ? $this->columns : '4';
        $this->entries = [];
        $index = -1;
        foreach ($this->items as $item) {
            if (is_array($item)) {
                $index++;
            }
            if (!is_array($item) || ($item['_block'] ?? null) !== 'icon_list_item') {
                continue;
            }
            $text = is_string($item['text'] ?? null) ? $item['text'] : '';
            if (Blank::text($text)) {
                continue;
            }
            $icon = is_string($item['icon'] ?? null) ? $item['icon'] : '';
            $this->entries[] = ['icon' => $this->icons->html($icon), 'text' => trim($text), 'mark' => $this->renderer->markOf($item, $index)];
        }
        $this->visible = $this->title !== '' || $this->entries !== [];

        BlockStyles::add($this->assets, __DIR__ . '/IconList.css', 'pf-icon-list');
    }
}
