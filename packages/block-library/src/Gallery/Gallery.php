<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Gallery;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Core\Context\Contexts;
use Preflow\I18n\Translator;
use Preflow\Media\Asset;
use Preflow\Media\ImageTag;
use Preflow\Media\LocaleProvider;
use Preflow\Media\MediaLibrary;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;
use Preflow\View\JsPosition;

/**
 * The gallery block: images from the media library in a list of two, three or four columns, each
 * a link to its image's file (media_url()), so a visitor sees the large image without any script.
 *
 * With "lightbox" on, the gallery carries the hooks and words of the lightbox (data-pf-gallery…,
 * the texts of block-library.gallery.lightbox in the page's language) and Gallery.js, the
 * library's only script, is added once per page (inline, with the page's CSP nonce): a click on a
 * thumbnail then opens the image in a <dialog> with previous, next and close buttons instead.
 *
 * The template gets items (the images the library still has, in the editor's order, each
 * {id, label, large}; none: the block renders nothing), columns ("2", "3" or "4"), lightbox and
 * sizes (the thumbnails' sizes attribute for that many columns and the gaps between them, as
 * Gallery.css lays them out with its defaults). An
 * item's label is null when its image has an alt text in the page's language (the alt names the
 * link around it); without one (or a blank one) it is "Image 2 of 5" (block-library.gallery.open),
 * printed as the link's aria-label, so no link is left without a name. Its large (since 0.96) is
 * the address of the widest WebP variant the media package makes of the image (ImageTag::sizes()),
 * else the file's (media_url()), worked out only with the lightbox on (else ''): the link carries
 * it as data-pf-gallery-large, which the lightbox loads; the link's href stays the file.
 *
 * @since 0.95.0
 */
#[Block(key: 'gallery', label: 'block-library.gallery.label', group: 'block-library.groups.media', icon: 'gallery', description: 'block-library.gallery.description')]
final class Gallery extends BlockComponent
{
    public const array COLUMNS = ['2', '3', '4'];

    /** @var list<string> */
    #[BlockField(type: 'asset', label: 'block-library.gallery.fields.images.label', help: 'block-library.gallery.fields.images.help', validate: ['required'], config: ['asset' => ['multiple' => true, 'accept' => 'image/*']])]
    public array $images = [];

    #[BlockField(type: 'select', label: 'block-library.gallery.fields.columns.label', config: [
        'options' => ['2' => 'block-library.gallery.options.columns.2', '3' => 'block-library.gallery.options.columns.3', '4' => 'block-library.gallery.options.columns.4'],
        'default' => '3',
    ])]
    public string $columns = '3';

    #[BlockField(type: 'boolean', label: 'block-library.gallery.fields.lightbox.label', help: 'block-library.gallery.fields.lightbox.help')]
    public bool $lightbox = false;

    /** @var list<array{id: string, label: ?string, large: string}> */
    public array $items = [];

    public string $sizes = '';

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly ImageTag $imageTag,
        private readonly MediaLibrary $library,
        private readonly LocaleProvider $locales,
        private readonly Translator $translator,
    ) {}

    public function resolveState(): void
    {
        $ids = array_map('trim', array_filter($this->images, 'is_string'));
        $this->images = array_values(array_filter($ids, fn (string $id): bool => $id !== '' && $this->imageTag->url($id) !== ''));
        // The alt text's language as media_image() picks it (the media library's locale provider).
        $ctx = Contexts::peek();
        $locale = $ctx !== null ? $this->locales->localeOf($ctx) : $this->locales->default();
        $count = count($this->images);
        $this->items = [];
        foreach ($this->images as $i => $id) {
            $asset = $this->library->find($id);
            $alt = $asset?->altFor($locale, $this->locales->default()) ?? '';
            $this->items[] = [
                'id' => $id,
                'label' => !Blank::text($alt) ? null : $this->translator->get('block-library.gallery.open', ['n' => $i + 1, 'count' => $count]),
                'large' => $this->lightbox ? $this->large($id, $asset) : '',
            ];
        }
        $this->columns = in_array($this->columns, self::COLUMNS, true) ? $this->columns : '3';
        // As Gallery.css lays them out with its defaults: a column is the width less the gaps
        // between the columns (0.75rem each), shared by them, once that many columns of at least
        // 8rem fit; the whole width below.
        $columns = (int) $this->columns;
        $this->sizes = '(min-width: ' . ($columns * 8 + ($columns - 1) * 0.75) . 'rem) calc((100vw - ' . ($columns - 1) * 0.75 . 'rem) / ' . $columns . '), 100vw';

        BlockStyles::add($this->assets, __DIR__ . '/Gallery.css', 'pf-gallery');
        if ($this->lightbox && $this->items !== []) {
            // Scripts are not scoped (unlike CSS): added as it is, once per page under its key.
            $this->assets->addJs((string) file_get_contents(__DIR__ . '/Gallery.js'), JsPosition::Body, 'pf-gallery');
        }
    }

    /** The lightbox's image: the widest WebP variant the media package makes, else the file. */
    private function large(string $id, ?Asset $asset): string
    {
        $sizes = $asset !== null ? $this->imageTag->sizes($asset) : [];

        return $sizes !== [] ? $sizes[max(array_keys($sizes))] : $this->imageTag->url($id);
    }
}
