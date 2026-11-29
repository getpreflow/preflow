<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\FaqItem;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/**
 * One question of the FAQ block (data-only, offered only inside it: nested). Faq's resolveState()
 * prepares its values and Faq's template prints it: the question as a <summary>, the answer (rich
 * text, cleaned as every block's rich text) below it in the <details>. An item without its
 * question or its answer in the page's language is not shown.
 *
 * @since 0.95.0
 */
#[Block(key: 'faq_item', label: 'block-library.faq_item.label', group: 'block-library.groups.content', icon: 'faq-item', description: 'block-library.faq_item.description', nested: true)]
final class FaqItem
{
    #[BlockField(type: 'string', label: 'block-library.faq_item.fields.question.label', translatable: true, validate: ['required'])]
    public string $question = '';

    #[BlockField(type: 'richtext', label: 'block-library.faq_item.fields.answer.label', translatable: true, validate: ['required'])]
    public string $answer = '';
}
