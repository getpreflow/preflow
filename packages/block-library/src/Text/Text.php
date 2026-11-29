<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Text;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\BlockLibrary\Html;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\View\AssetCollector;

/**
 * The text block: formatted text (paragraphs, headings, lists, links) in the page's language. The
 * rich text reaches the template cleaned by the block text cleaner, as every rich text field of a
 * block does, so the template prints it as it is. Rich text with nothing visible (an empty paragraph, only
 * line breaks or no-break spaces) renders nothing.
 *
 * @since 0.95.0
 */
#[Block(key: 'text', label: 'block-library.text.label', group: 'block-library.groups.content', icon: 'text', description: 'block-library.text.description')]
final class Text extends BlockComponent
{
    #[BlockField(type: 'richtext', label: 'block-library.text.fields.text.label', translatable: true, validate: ['required'])]
    public string $text = '';

    public function __construct(private readonly AssetCollector $assets) {}

    public function resolveState(): void
    {
        if (Html::isBlank($this->text)) {
            $this->text = '';

            return;
        }
        BlockStyles::add($this->assets, __DIR__ . '/Text.css', 'pf-text');
    }
}
