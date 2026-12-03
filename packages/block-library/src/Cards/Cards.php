<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Cards;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\BlockLibrary\Card\LinkedTitle;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\BlockRenderer;
use Preflow\Core\Context\Contexts;
use Preflow\Fields\RecordAddresses;
use Preflow\Fields\Values\Link;
use Preflow\Media\ImageTag;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The cards block: a list of cards (the nested, data-only "card" blocks) in two, three or four
 * columns, with an optional title (an <h2>; the cards' titles are then <h3>, else <h2>).
 *
 * A card's title is its own, or, when that is empty and its link points to a record, the record's
 * title as the current render reads the record: the bound RecordAddresses answers it when it also
 * implements RecordTitles (Folio's does: the published title on the site, the working copy's in a
 * preview, none for an unpublished or deleted record), and only while the record has an address on
 * this page (RecordAddresses::addressOf(): none when it is not in the page's language or its type
 * has no pages). A card left without a title is not shown, so the site never shows a card for a
 * record it does not publish, no card links without a name, and no record card links nowhere.
 *
 * The template gets title (trimmed), heading ("h3" under a title, else "h2"), columns ("2", "3"
 * or "4"), image_style ("cover", the default and the reading of any unknown value, or "logo": since
 * 0.100 the whole image, not cropped, on the card's surface; the block then has pf-cards--logo) and
 * items, the cards to show in the editor's order, each {title, paragraphs (the text split at blank
 * lines), body (the card's rich text, cleaned as every block's rich text is, printed as it is after
 * the paragraphs; '' for none, so no empty element), image (the asset id, '' without one or when the library no longer has
 * it), link (the stored link, [] without one), mark (its preview marks, BlockRenderer::markOf(),
 * printed on the card's element: '' outside the live preview; since 0.102)}. The template prints one <a> per card, around its
 * title, when link_href() gives an address; Cards.css stretches it over the whole card (no nested
 * links: the image is not a link of its own). The link's own label is not shown: the card's title
 * names it. No card to show: the block renders nothing.
 *
 * @since 0.95.0
 */
#[Block(key: 'cards', label: 'block-library.cards.label', group: 'block-library.groups.content', icon: 'cards', description: 'block-library.cards.description')]
final class Cards extends BlockComponent
{
    public const array COLUMNS = ['2', '3', '4'];

    /** @since 0.100.0 */
    public const array IMAGE_STYLES = ['cover', 'logo'];

    #[BlockField(type: 'string', label: 'block-library.cards.fields.title.label', translatable: true)]
    public string $title = '';

    /** @var array<mixed> the stored card blocks (each an array with "_block" => "card"; anything else is skipped) */
    #[BlockField(type: 'blocks', label: 'block-library.cards.fields.cards.label', allowed: ['card'], min: 1)]
    public array $cards = [];

    #[BlockField(type: 'select', label: 'block-library.cards.fields.columns.label', config: [
        'options' => ['2' => 'block-library.cards.options.columns.2', '3' => 'block-library.cards.options.columns.3', '4' => 'block-library.cards.options.columns.4'],
        'default' => '3',
    ])]
    public string $columns = '3';

    #[BlockField(type: 'select', label: 'block-library.cards.fields.image_style.label', help: 'block-library.cards.fields.image_style.help', config: [
        'options' => ['cover' => 'block-library.cards.options.image_style.cover', 'logo' => 'block-library.cards.options.image_style.logo'],
        'default' => 'cover',
    ])]
    public string $image_style = 'cover';

    public string $heading = 'h2';

    /** @var list<array{title: string, paragraphs: list<string>, body: string, image: string, link: array<mixed>, mark: string}> */
    public array $items = [];

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly ImageTag $imageTag,
        private readonly BlockRenderer $renderer,
        private readonly ?RecordAddresses $addresses = null,
    ) {}

    public function resolveState(): void
    {
        $this->title = Blank::text($this->title) ? '' : trim($this->title);
        $this->heading = $this->title !== '' ? 'h3' : 'h2';
        $this->columns = in_array($this->columns, self::COLUMNS, true) ? $this->columns : '3';
        $this->image_style = in_array($this->image_style, self::IMAGE_STYLES, true) ? $this->image_style : 'cover';
        $this->items = [];
        $index = -1;
        foreach ($this->cards as $card) {
            if (is_array($card)) {
                $index++;
            }
            if (!is_array($card) || ($card['_block'] ?? null) !== 'card') {
                continue;
            }
            $item = $this->item($card);
            if ($item !== null) {
                // Its preview marks (since 0.102): a click in the live preview opens this card.
                $this->items[] = $item + ['mark' => $this->renderer->markOf($card, $index)];
            }
        }

        BlockStyles::add($this->assets, __DIR__ . '/Cards.css', 'pf-cards');
    }

    /**
     * A card ready to print; null when it has no title (its own, or its record's).
     *
     * @param array<mixed> $card
     * @return array{title: string, paragraphs: list<string>, body: string, image: string, link: array<mixed>}|null
     */
    private function item(array $card): ?array
    {
        $stored = is_array($card['link'] ?? null) ? $card['link'] : [];
        $link = Link::fromStored($stored);
        $title = is_string($card['title'] ?? null) && !Blank::text($card['title']) ? trim($card['title']) : '';
        if ($title === '' && $link?->recordType() !== null && $link->recordId() !== null) {
            $title = LinkedTitle::of($this->addresses, $link->recordType(), $link->recordId(), Contexts::current()->locale) ?? '';
        }
        if ($title === '') {
            return null;
        }
        $text = str_replace(["\r\n", "\r"], "\n", is_string($card['text'] ?? null) ? $card['text'] : '');
        $image = is_string($card['image'] ?? null) ? trim($card['image']) : '';

        return [
            'title' => $title,
            'paragraphs' => array_values(array_filter(
                array_map('trim', preg_split('/\n[ \t]*\n/', $text) ?: []),
                static fn (string $paragraph): bool => $paragraph !== '',
            )),
            'body' => is_string($card['body'] ?? null) && !Blank::html($card['body']) ? trim($card['body']) : '',
            'image' => $image !== '' && $this->imageTag->url($image) !== '' ? $image : '',
            'link' => $link !== null ? $stored : [],
        ];
    }
}
