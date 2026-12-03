<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Card;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/**
 * One card of the cards block (data-only, offered only inside it: nested). Cards' resolveState()
 * prepares its values and Cards' template prints it: a title, a text, an optional rich body (since 0.100), an image and a link. A card
 * whose title is empty and whose link points to a record shows the record's title, as the page
 * reads the record (RecordTitles); a card left without a title is not shown.
 *
 * Since 0.96 a write refuses a card with neither: its title is checked by TitleOrPage (a title, or
 * a link to a record whose title RecordTitles gives; without RecordTitles, any link to a record),
 * which BlockLibraryServiceProvider gives the title field, keyed "<…>.<uid>.title".
 *
 * @since 0.95.0
 */
#[Block(key: 'card', label: 'block-library.card.label', group: 'block-library.groups.content', icon: 'card', description: 'block-library.card.description', nested: true)]
final class Card
{
    #[BlockField(type: 'string', label: 'block-library.card.fields.title.label', help: 'block-library.card.fields.title.help', translatable: true)]
    public string $title = '';

    #[BlockField(type: 'text', label: 'block-library.card.fields.text.label', translatable: true)]
    public string $text = '';

    /** @since 0.100.0 */
    #[BlockField(type: 'richtext', label: 'block-library.card.fields.body.label', help: 'block-library.card.fields.body.help', translatable: true)]
    public string $body = '';

    #[BlockField(type: 'asset', label: 'block-library.card.fields.image.label', help: 'block-library.card.fields.image.help', config: ['asset' => ['accept' => 'image/*']])]
    public string $image = '';

    /** @var array<mixed> the stored link: kind, target, label, new_tab */
    #[BlockField(type: 'link', label: 'block-library.card.fields.link.label', help: 'block-library.card.fields.link.help')]
    public array $link = [];
}
