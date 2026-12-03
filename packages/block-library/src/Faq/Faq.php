<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Faq;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Blocks\BlockRenderer;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The FAQ block: questions and answers (the nested, data-only "faq_item" blocks), each a
 * <details> whose <summary> is the question, so a visitor opens and closes each answer without
 * any script; an optional title above them as an <h2>.
 *
 * The template gets title (trimmed) and items, the questions to show in the editor's order, each
 * {question (trimmed text), answer (the rich text, cleaned as every block's rich text is, printed
 * as it is), mark (its preview marks, BlockRenderer::markOf(): '' outside the live preview; since
 * 0.102)}. An item without a question or an answer is left out; none left: the block renders
 * nothing.
 *
 * @since 0.95.0
 */
#[Block(key: 'faq', label: 'block-library.faq.label', group: 'block-library.groups.content', icon: 'faq', description: 'block-library.faq.description')]
final class Faq extends BlockComponent
{
    #[BlockField(type: 'string', label: 'block-library.faq.fields.title.label', translatable: true)]
    public string $title = '';

    /** @var array<mixed> the stored questions (each an array with "_block" => "faq_item"; anything else is skipped) */
    #[BlockField(type: 'blocks', label: 'block-library.faq.fields.items.label', allowed: ['faq_item'], min: 1)]
    public array $items = [];

    /** @var list<array{question: string, answer: string, mark: string}> */
    public array $questions = [];

    public function __construct(
        private readonly AssetCollector $assets,
        private readonly BlockRenderer $renderer,
    ) {}

    public function resolveState(): void
    {
        $this->title = trim($this->title);
        $this->questions = [];
        $index = -1;
        foreach ($this->items as $item) {
            if (is_array($item)) {
                $index++;
            }
            if (!is_array($item) || ($item['_block'] ?? null) !== 'faq_item') {
                continue;
            }
            $question = is_string($item['question'] ?? null) ? trim($item['question']) : '';
            $answer = is_string($item['answer'] ?? null) ? trim($item['answer']) : '';
            if (!Blank::text($question) && !Blank::html($answer)) {
                $this->questions[] = ['question' => $question, 'answer' => $answer, 'mark' => $this->renderer->markOf($item, $index)];
            }
        }

        BlockStyles::add($this->assets, __DIR__ . '/Faq.css', 'pf-faq');
    }
}
