<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Quote;

use Preflow\BlockLibrary\BlockStyles;
use Preflow\Blocks\Block;
use Preflow\Blocks\BlockComponent;
use Preflow\Blocks\BlockField;
use Preflow\Validation\Blank;
use Preflow\View\AssetCollector;

/**
 * The quote block: a quotation in a <figure>, with who said it (author) and where (source) in its
 * <figcaption> when the editor gave them; neither given, there is no figcaption.
 *
 * The template gets paragraphs (the quote split at blank lines, each a <p>; a single line break
 * stays one, shown by white-space: pre-line in Quote.css), author and source (trimmed, '' when not
 * given).
 *
 * @since 0.95.0
 */
#[Block(key: 'quote', label: 'block-library.quote.label', group: 'block-library.groups.content', icon: 'quote', description: 'block-library.quote.description')]
final class Quote extends BlockComponent
{
    #[BlockField(type: 'text', label: 'block-library.quote.fields.quote.label', translatable: true, validate: ['required'])]
    public string $quote = '';

    #[BlockField(type: 'string', label: 'block-library.quote.fields.author.label')]
    public string $author = '';

    #[BlockField(type: 'string', label: 'block-library.quote.fields.source.label', help: 'block-library.quote.fields.source.help', translatable: true)]
    public string $source = '';

    /** @var list<string> */
    public array $paragraphs = [];

    public function __construct(private readonly AssetCollector $assets) {}

    public function resolveState(): void
    {
        $text = str_replace(["\r\n", "\r"], "\n", $this->quote);
        $this->paragraphs = array_values(array_filter(
            array_map('trim', preg_split('/\n[ \t]*\n/', $text) ?: []),
            static fn (string $paragraph): bool => !Blank::text($paragraph),
        ));
        $this->author = trim($this->author);
        $this->source = trim($this->source);
        if ($this->paragraphs === []) {
            return;
        }

        BlockStyles::add($this->assets, __DIR__ . '/Quote.css', 'pf-quote');
    }
}
