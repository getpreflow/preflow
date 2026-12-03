<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\IconListItem;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/**
 * One entry of the icon list block (data-only, offered only inside it: nested). IconList's
 * resolveState() prepares its values and IconList's template prints it: the icon (from the site's
 * first icon set), then the text. An entry without its text in the page's language is not shown;
 * one without an icon, or with an icon the set no longer has, shows its text alone.
 *
 * @since 0.100.0
 */
#[Block(key: 'icon_list_item', label: 'block-library.icon_list_item.label', group: 'block-library.groups.content', icon: 'icon-list-item', description: 'block-library.icon_list_item.description', nested: true)]
final class IconListItem
{
    #[BlockField(type: 'icon', label: 'block-library.icon_list_item.fields.icon.label')]
    public string $icon = '';

    #[BlockField(type: 'text', label: 'block-library.icon_list_item.fields.text.label', translatable: true, validate: ['required'])]
    public string $text = '';
}
