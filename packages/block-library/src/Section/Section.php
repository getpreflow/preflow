<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Section;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\BlockLibrary\SectionBackgrounds;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\BlockLocale;
use Preflow\Blocks\Menu\Anchors;
use Preflow\Blocks\Menu\MenuSection;
use Preflow\Core\Context\Contexts;
use Preflow\Media\ImageTag;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;
use Preflow\View\JsPosition;

/**
 * The section block: one section of a page, with the blocks it holds. A one-page site builds its
 * page from sections, and its menu from them (MenuSection: blocks_menu() lists each section with a
 * menu label, linking to its anchor).
 *
 * The section's id is its anchor: the anchor field as a slug, else the title's slug ("Über mich" →
 * "ueber-mich"), each read through the locale chain with blank values skipped; no id when both are
 * blank. The renderer reads the block through BlockRegistry::localizedBlock(), which fills the
 * anchor field from the stored block (Anchors::fromStored()), so the id is the anchor the menu
 * (blocks_menu()) links to. Its
 * background is "none" or a variant the site names in config/blocks.php 'section_backgrounds'
 * (SectionBackgrounds): the class pf-section--<variant> the site styles; a variant the config no
 * longer has renders as "none". An image (from the media library) lies behind the content as a
 * decoration (alt="", no style attribute); with parallax on, Section.js (added once per page, inline
 * with the page's CSP nonce) moves it as the page scrolls. Parallax without an image does nothing.
 * The inner blocks take every block but another section (except: ['section']).
 *
 * The template gets title (trimmed; '' for none: no heading), anchor ('' for none: no id),
 * variant, image (the asset id, '' without one or when the library no longer has it), parallax
 * (only with an image) and blocks (the inner blocks; none: no body).
 *
 * @since 0.100.0
 */
#[Block(key: 'section', label: 'block-library.section.label', group: 'block-library.groups.layout', icon: 'section', description: 'block-library.section.description')]
final class Section extends BlockComponent implements MenuSection
{
    public const string KEY = 'section';

    #[BlockField(type: 'string', label: 'block-library.section.fields.title.label', translatable: true)]
    public string $title = '';

    #[BlockField(type: 'string', label: 'block-library.section.fields.anchor.label', help: 'block-library.section.fields.anchor.help')]
    public string $anchor = '';

    #[BlockField(type: 'string', label: 'block-library.section.fields.menu_label.label', help: 'block-library.section.fields.menu_label.help', translatable: true)]
    public string $menu_label = '';

    /** The options are "none" and config/blocks.php 'section_backgrounds' (filled on every request by BlockLibraryServiceProvider). */
    #[BlockField(type: 'select', label: 'block-library.section.fields.background.label', help: 'block-library.section.fields.background.help', config: [
        'options' => [SectionBackgrounds::NONE => SectionBackgrounds::NONE_LABEL],
        'default' => SectionBackgrounds::NONE,
    ])]
    public string $background = SectionBackgrounds::NONE;

    #[BlockField(type: 'asset', label: 'block-library.section.fields.image.label', help: 'block-library.section.fields.image.help', config: ['asset' => ['accept' => 'image/*']])]
    public string $image = '';

    #[BlockField(type: 'boolean', label: 'block-library.section.fields.parallax.label', help: 'block-library.section.fields.parallax.help', config: ['show_when' => ['field' => 'image', 'filled' => true]])]
    public bool $parallax = false;

    /** @var array<mixed> the inner blocks */
    #[BlockField(type: 'blocks', label: 'block-library.section.fields.blocks.label', except: [self::KEY])]
    public array $blocks = [];

    public string $variant = SectionBackgrounds::NONE;

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly ImageTag $imageTag,
        private readonly SectionBackgrounds $backgrounds,
        private readonly BlockLocale $locale,
    ) {}

    public static function titleField(): string
    {
        return 'title';
    }

    public static function anchorField(): string
    {
        return 'anchor';
    }

    public static function menuLabelField(): string
    {
        return 'menu_label';
    }

    public function resolveState(): void
    {
        $this->title = Blank::text($this->title) ? '' : trim($this->title);
        // The anchor prop is the section's anchor already (localizedBlock()); a block rendered without it
        // (renderBlock() on stored values) falls back to the props it has. Values are in the page's language.
        $this->anchor = Anchors::effective(['title' => $this->title, 'anchor' => $this->anchor], self::class, $this->locale->localeOf(Contexts::current()));
        $this->variant = $this->backgrounds->resolve($this->background);
        $image = trim($this->image);
        $this->image = $image !== '' && $this->imageTag->url($image) !== '' ? $image : '';
        $this->parallax = $this->parallax && $this->image !== '';
        $this->blocks = array_values(array_filter($this->blocks, 'is_array'));

        BlockStyles::add($this->assets, __DIR__ . '/Section.css', 'pf-section');
        if ($this->parallax) {
            // Scripts are not scoped (unlike CSS): added as it is, once per page under its key.
            $this->assets->addJs((string) file_get_contents(__DIR__ . '/Section.js'), JsPosition::Body, 'pf-section');
        }
    }
}
