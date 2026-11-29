<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Image;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Media\ImageTag;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The image block: an image from the media library in a <figure>, its alt text from the library
 * (in the page's language, as media_image() gives it), the editor's caption in a <figcaption> when
 * given, and its width: the text's (content), wider (wide) or the whole width it is given (full).
 *
 * The template gets image (the asset id; '' when the library no longer has it, and then the block
 * renders nothing), caption (trimmed, '' when not given) and width (always one of the options).
 *
 * @since 0.95.0
 */
#[Block(key: 'image', label: 'block-library.image.label', group: 'block-library.groups.media', icon: 'image', description: 'block-library.image.description')]
final class Image extends BlockComponent
{
    public const array WIDTHS = ['content', 'wide', 'full'];

    #[BlockField(type: 'asset', label: 'block-library.image.fields.image.label', help: 'block-library.image.fields.image.help', validate: ['required'], config: ['asset' => ['accept' => 'image/*']])]
    public string $image = '';

    #[BlockField(type: 'string', label: 'block-library.image.fields.caption.label', translatable: true)]
    public string $caption = '';

    #[BlockField(type: 'select', label: 'block-library.image.fields.width.label', help: 'block-library.image.fields.width.help', config: [
        'options' => ['content' => 'block-library.image.options.width.content', 'wide' => 'block-library.image.options.width.wide', 'full' => 'block-library.image.options.width.full'],
        'default' => 'content',
    ])]
    public string $width = 'content';

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly ImageTag $imageTag,
    ) {}

    public function resolveState(): void
    {
        $this->image = trim($this->image) !== '' && $this->imageTag->url($this->image) !== '' ? trim($this->image) : '';
        $this->caption = Blank::text($this->caption) ? '' : trim($this->caption);
        $this->width = in_array($this->width, self::WIDTHS, true) ? $this->width : 'content';

        BlockStyles::add($this->assets, __DIR__ . '/Image.css', 'pf-image');
    }
}
