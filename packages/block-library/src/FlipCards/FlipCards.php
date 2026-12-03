<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\FlipCards;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\BlockRenderer;
use Preflow\Fields\Icons\IconSets;
use Preflow\I18n\Translator;
use Preflow\Media\ImageTag;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;
use Preflow\View\JsPosition;

/**
 * The flip cards block: cards (the nested, data-only "flip_card" blocks) in one to three columns.
 * A card shows its front (the icon, or the image when it has no icon, and the title); pointing at it
 * or focusing it turns it to its back (the picture small, the title, the intro and a hint); a click
 * (or Enter) opens its details over the grid, a region with a close button (Escape closes it too, and
 * focus goes back to the card). A card with details is a <button> (FlipCards.js adds aria-expanded and aria-controls once the
 * block is ready); one without is a plain box (pf-flip-cards__card--static) that opens nothing, shows no hint and never
 * turns (nothing focuses it, and a tap is no reliable hover): its front, then its intro.
 *
 * The details are always in the page. FlipCards.js (added once per page, inline with the page's CSP
 * nonce) marks each block data-pf-flip-cards-ready and hides the details; FlipCards.css turns the
 * cards only on a ready block. So without the script (or before it runs) a card shows its front, its
 * intro and its details one below the other.
 *
 * In an editor's preview (BlockRenderer::inPreview(), the render in which BlockPreviewMarks marks the
 * blocks) the block gets pf-flip-cards--editing instead and the script is not added: every face is
 * shown, one below the other and still, so click-to-edit reaches every field.
 *
 * The template gets columns ("1" to "3", else "3"), editing, close (the close button's label in the
 * page's language) and items, the cards to show in the editor's order, each {id (the details' id,
 * "<component id>-<n>"; the title's is "<id>-title"), title, media (the icon's inline SVG from the
 * site's first icon set, else the image's <picture>, alt=""; '' for neither; the back shows it
 * small), intro (trimmed text; '' for none), details (the rich text, cleaned as every block's
 * rich text is, printed as it is; '' for none), hint ('' without details), mark (its preview marks,
 * BlockRenderer::markOf(), printed on the card's element: '' outside the live preview; since
 * 0.102)}. A card without a title
 * is left out; none left: the block renders nothing (no CSS, no script).
 *
 * @since 0.100.0
 */
#[Block(key: 'flip_cards', label: 'block-library.flip_cards.label', group: 'block-library.groups.content', icon: 'flip-cards', description: 'block-library.flip_cards.description')]
final class FlipCards extends BlockComponent
{
    private const array COLUMNS = ['1', '2', '3'];

    /** @var array<mixed> the stored cards (each an array with "_block" => "flip_card"; anything else is skipped) */
    #[BlockField(type: 'blocks', label: 'block-library.flip_cards.fields.cards.label', allowed: ['flip_card'], min: 1)]
    public array $cards = [];

    #[BlockField(type: 'select', label: 'block-library.flip_cards.fields.columns.label', config: [
        'options' => ['1' => 'block-library.flip_cards.options.columns.1', '2' => 'block-library.flip_cards.options.columns.2', '3' => 'block-library.flip_cards.options.columns.3'],
        'default' => '3',
    ])]
    public string $columns = '3';

    /** @var list<array{id: string, title: string, media: string, intro: string, details: string, hint: string, mark: string}> */
    public array $items = [];

    public bool $editing = false;

    public string $close = '';

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly IconSets $icons,
        private readonly ImageTag $imageTag,
        private readonly Translator $translator,
        private readonly BlockRenderer $renderer,
    ) {}

    public function resolveState(): void
    {
        $this->columns = in_array($this->columns, self::COLUMNS, true) ? $this->columns : '3';
        $this->editing = $this->renderer->inPreview();
        $this->items = [];
        $index = -1;
        foreach ($this->cards as $card) {
            if (is_array($card)) {
                $index++;
            }
            if (!is_array($card) || ($card['_block'] ?? null) !== 'flip_card') {
                continue;
            }
            $title = self::text($card, 'title');
            if ($title === '') {
                continue;
            }
            $details = is_string($card['details'] ?? null) && !Blank::html($card['details']) ? trim($card['details']) : '';
            $hint = $details === '' ? '' : self::text($card, 'hint');
            $this->items[] = [
                'id' => $this->getComponentId() . '-' . (count($this->items) + 1),
                'title' => $title,
                'media' => $this->media($card),
                'intro' => self::text($card, 'intro'),
                'details' => $details,
                'hint' => $details !== '' && $hint === '' ? $this->translator->get('block-library.flip_cards.hint') : $hint,
                // Its preview marks (since 0.102): a click in the live preview opens this card.
                'mark' => $this->renderer->markOf($card, $index),
            ];
        }
        $this->close = $this->items !== [] ? $this->translator->get('block-library.flip_cards.close') : '';

        if ($this->items === []) {
            return;
        }
        BlockStyles::add($this->assets, __DIR__ . '/FlipCards.css', 'pf-flip-cards');
        if (!$this->editing) {
            // Scripts are not scoped (unlike CSS): added as it is, once per page under its key.
            $this->assets->addJs((string) file_get_contents(__DIR__ . '/FlipCards.js'), JsPosition::Body, 'pf-flip-cards');
        }
    }

    /**
     * The card's icon (inline SVG from the site's first icon set), else its image (a <picture>, alt=""
     * since the title follows), else ''.
     *
     * @param array<mixed> $card
     */
    private function media(array $card): string
    {
        $icon = $this->icons->html(is_string($card['icon'] ?? null) ? trim($card['icon']) : '');
        if ($icon !== '') {
            return $icon;
        }
        $image = is_string($card['image'] ?? null) ? trim($card['image']) : '';
        if ($image === '' || $this->imageTag->url($image) === '') {
            return '';
        }

        return $this->imageTag->render($image, null, ['class' => 'pf-flip-cards__image', 'alt' => '', 'sizes' => '8rem']);
    }

    /** @param array<mixed> $card */
    private static function text(array $card, string $field): string
    {
        $value = $card[$field] ?? null;

        return is_string($value) && !Blank::text($value) ? trim(str_replace(["\r\n", "\r"], "\n", $value)) : '';
    }
}
