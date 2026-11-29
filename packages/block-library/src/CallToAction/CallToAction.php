<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\CallToAction;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Validation\Blank;
use Preflow\Fields\Values\Link;
use Preflow\View\AssetCollector;

/**
 * The call to action block: a title (an <h2>), a short text and a button, with a second button
 * the editor switches on ("has_second"; its link field shows only then, and keeps its stored
 * value while it is off).
 *
 * The template gets title (trimmed), paragraphs (the text split at blank lines, as the hero's),
 * button (the stored link; [] without one or without a label in any language) and second_button
 * (the same, and [] while has_second is off: the renderer reads a field its show_when hides as
 * null). Without a title or a button that links somewhere with a name in the page's language
 * (link_href() and link_label()), the block renders nothing: it is a call to action without its
 * action. A second button that links nowhere is left out.
 *
 * @since 0.95.0
 */
#[Block(key: 'call_to_action', label: 'block-library.call_to_action.label', group: 'block-library.groups.content', icon: 'call-to-action', description: 'block-library.call_to_action.description')]
final class CallToAction extends BlockComponent
{
    #[BlockField(type: 'string', label: 'block-library.call_to_action.fields.title.label', translatable: true, validate: ['required'])]
    public string $title = '';

    #[BlockField(type: 'text', label: 'block-library.call_to_action.fields.text.label', translatable: true)]
    public string $text = '';

    /** @var array<mixed> the stored link: kind, target, label, new_tab */
    #[BlockField(type: 'link', label: 'block-library.call_to_action.fields.button.label', help: 'block-library.call_to_action.fields.button.help', validate: ['required'])]
    public array $button = [];

    #[BlockField(type: 'boolean', label: 'block-library.call_to_action.fields.has_second.label')]
    public bool $has_second = false;

    /** @var array<mixed> the stored link, shown while has_second is on */
    #[BlockField(type: 'link', label: 'block-library.call_to_action.fields.second_button.label', help: 'block-library.call_to_action.fields.second_button.help', config: ['show_when' => ['field' => 'has_second', 'in' => [true]]])]
    public array $second_button = [];

    /** @var list<string> */
    public array $paragraphs = [];

    public function __construct(private readonly AssetCollector $assets) {}

    public function resolveState(): void
    {
        $this->title = Blank::text($this->title) ? '' : trim($this->title);
        $text = str_replace(["\r\n", "\r"], "\n", $this->text);
        $this->paragraphs = array_values(array_filter(
            array_map('trim', preg_split('/\n[ \t]*\n/', $text) ?: []),
            static fn (string $paragraph): bool => !Blank::text($paragraph),
        ));
        $this->button = self::labelled($this->button) ? $this->button : [];
        $this->second_button = $this->has_second && self::labelled($this->second_button) ? $this->second_button : [];

        BlockStyles::add($this->assets, __DIR__ . '/CallToAction.css', 'pf-call-to-action');
    }

    /**
     * Whether $stored is a link with a label in some language (a button without words is left out).
     *
     * @param array<mixed> $stored
     */
    private static function labelled(array $stored): bool
    {
        return Link::fromStored($stored)?->label !== null;
    }
}
