<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Hero;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Validation\Blank;
use Preflow\Fields\Values\Link;
use Preflow\Media\ImageTag;
use Preflow\View\AssetCollector;

/**
 * The hero block: a section's opening, with its title (an <h2>), a short text, a button and an
 * image from the media library. The text comes first in the markup; Hero.css puts the image beside
 * it from --pf-hero-breakpoint up and above it below (the block's own width, no media query, no
 * background image: the image keeps its alt text from the library).
 *
 * The template gets title (trimmed; '' and the block renders nothing, as a required field an
 * import left empty), paragraphs (the text split at blank lines; a single line break stays one,
 * shown by white-space: pre-line in Hero.css), image (the asset id; '' without one or when the
 * library no longer has it) and button (the stored link; [] without one or without a label in any
 * language, and the template leaves it out as well when link_href() finds no address for it or
 * link_label() no text in the page's language, so no link is printed without a name).
 *
 * @since 0.95.0
 */
#[Block(key: 'hero', label: 'block-library.hero.label', group: 'block-library.groups.content', icon: 'hero', description: 'block-library.hero.description')]
final class Hero extends BlockComponent
{
    #[BlockField(type: 'string', label: 'block-library.hero.fields.title.label', translatable: true, validate: ['required'])]
    public string $title = '';

    #[BlockField(type: 'text', label: 'block-library.hero.fields.text.label', translatable: true)]
    public string $text = '';

    #[BlockField(type: 'asset', label: 'block-library.hero.fields.image.label', help: 'block-library.hero.fields.image.help', config: ['asset' => ['accept' => 'image/*']])]
    public string $image = '';

    /** @var array<mixed> the stored link: kind, target, label, new_tab */
    #[BlockField(type: 'link', label: 'block-library.hero.fields.button.label', help: 'block-library.hero.fields.button.help')]
    public array $button = [];

    /** @var list<string> */
    public array $paragraphs = [];

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly ImageTag $imageTag,
    ) {}

    public function resolveState(): void
    {
        $this->title = Blank::text($this->title) ? '' : trim($this->title);
        $text = str_replace(["\r\n", "\r"], "\n", $this->text);
        $this->paragraphs = array_values(array_filter(
            array_map('trim', preg_split('/\n[ \t]*\n/', $text) ?: []),
            static fn (string $paragraph): bool => !Blank::text($paragraph),
        ));
        $this->image = trim($this->image) !== '' && $this->imageTag->url($this->image) !== '' ? trim($this->image) : '';
        $this->button = self::labelled($this->button) ? $this->button : [];

        BlockStyles::add($this->assets, __DIR__ . '/Hero.css', 'pf-hero');
    }

    /**
     * Whether $stored is a link with a label in some language (a button without words is left
     * out). Link drops blank labels: '', [] and a map of blank texts are no label.
     *
     * @param array<mixed> $stored
     */
    private static function labelled(array $stored): bool
    {
        return Link::fromStored($stored)?->label !== null;
    }
}
