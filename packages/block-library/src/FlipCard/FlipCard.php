<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\FlipCard;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/**
 * One card of the flip cards block (data-only, offered only inside it: nested). FlipCards'
 * resolveState() prepares its values and FlipCards' template prints it: the front (the icon, or
 * the image when there is no icon, and the title), the back (the same picture small, the title,
 * the intro and the hint) and the details, which open over the grid. A card without its title in
 * the page's language is not shown; one without details opens nothing and shows no hint; an empty
 * hint shows block-library.flip_cards.hint ("Click for details").
 *
 * @since 0.100.0
 */
#[Block(key: 'flip_card', label: 'block-library.flip_card.label', group: 'block-library.groups.content', icon: 'flip-card', description: 'block-library.flip_card.description', nested: true)]
final class FlipCard
{
    #[BlockField(type: 'icon', label: 'block-library.flip_card.fields.icon.label', help: 'block-library.flip_card.fields.icon.help')]
    public string $icon = '';

    #[BlockField(type: 'asset', label: 'block-library.flip_card.fields.image.label', help: 'block-library.flip_card.fields.image.help', config: ['asset' => ['accept' => 'image/*']])]
    public string $image = '';

    #[BlockField(type: 'string', label: 'block-library.flip_card.fields.title.label', translatable: true, validate: ['required'])]
    public string $title = '';

    #[BlockField(type: 'text', label: 'block-library.flip_card.fields.intro.label', help: 'block-library.flip_card.fields.intro.help', translatable: true)]
    public string $intro = '';

    #[BlockField(type: 'richtext', label: 'block-library.flip_card.fields.details.label', help: 'block-library.flip_card.fields.details.help', translatable: true)]
    public string $details = '';

    #[BlockField(type: 'string', label: 'block-library.flip_card.fields.hint.label', help: 'block-library.flip_card.fields.hint.help', translatable: true)]
    public string $hint = '';
}
