<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\Describe\ContentDescription;

/** The quote block, switched on in a site without Folio (Twig): a figure with the quote and, when given, who said it and where. */
final class QuoteBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields_labels_and_group(): void
    {
        $quote = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['quote']), true);

        $this->assertSame(['block-library.quote.label', 'block-library.groups.content', 'block-library.quote.description', 'quote'], [$quote['label'], $quote['group'], $quote['description'], $quote['icon']]);
        $field = static fn (string $type, string $name, ?string $help, bool $translatable, bool $required): array => [
            'type' => $type,
            'label' => 'block-library.quote.fields.' . $name . '.label',
            'help' => $help,
            'translatable' => $translatable,
            'required' => $required,
            'list' => false,
            'config' => [],
            'value' => 'string',
        ];
        $this->assertSame([
            'quote' => $field('text', 'quote', null, true, true),
            'author' => $field('string', 'author', null, false, false),
            'source' => $field('string', 'source', 'block-library.quote.fields.source.help', true, false),
        ], $quote['fields']);
    }

    public function test_renders_a_figure_with_author_and_source(): void
    {
        $page = [['_uid' => 'q1', '_block' => 'quote',
            'quote' => ['en' => "Simple things should be simple.\nComplex things should be possible.\n\nAnd <b>both</b> should be clear.", 'de' => 'Einfaches soll einfach sein.'],
            'author' => 'Alan Kay',
            'source' => ['en' => 'A talk', 'de' => 'Ein Vortrag'],
        ]];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]);

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Quote-[0-9a-f]+-q1"><figure class="pf-quote"><blockquote class="pf-quote__text">'
            . "<p>Simple things should be simple.\nComplex things should be possible.</p><p>And &lt;b&gt;both&lt;/b&gt; should be clear.</p>"
            . '</blockquote><figcaption class="pf-quote__caption"><span class="pf-quote__author">Alan Kay</span>, <cite class="pf-quote__source">A talk</cite></figcaption></figure>\s*</div></main>$#',
            $html,
            'a paragraph per blank line, line breaks kept (white-space: pre-line in Quote.css), the text escaped',
        );
        $this->assertStringContainsString('<p>Einfaches soll einfach sein.</p></blockquote><figcaption class="pf-quote__caption"><span class="pf-quote__author">Alan Kay</span>, <cite class="pf-quote__source">Ein Vortrag</cite></figcaption>', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'));
    }

    public function test_empty_author_and_source_leave_the_caption_out(): void
    {
        $page = [
            ['_uid' => 'q1', '_block' => 'quote', 'quote' => 'Less is more.', 'author' => '', 'source' => null],
            ['_uid' => 'q2', '_block' => 'quote', 'quote' => 'Less is more.', 'author' => 'Mies'],
            ['_uid' => 'q3', '_block' => 'quote', 'quote' => 'Less is more.', 'source' => 'An interview'],
        ];

        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}', ['page' => $page]);

        $this->assertStringContainsString('<figure class="pf-quote"><blockquote class="pf-quote__text"><p>Less is more.</p></blockquote></figure>', $html, 'no empty figcaption');
        $this->assertStringContainsString('<figcaption class="pf-quote__caption"><span class="pf-quote__author">Mies</span></figcaption>', $html);
        $this->assertStringContainsString('<figcaption class="pf-quote__caption"><cite class="pf-quote__source">An interview</cite></figcaption>', $html);
        $this->assertSame(1, substr_count($html, 'The quote block (preflow/block-library)'), 'the CSS once for three quotes');
    }

    public function test_a_quote_of_only_blanks_renders_nothing(): void
    {
        foreach (["\u{00A0}", " \n\n\u{200B} "] as $blank) {
            $page = [['_uid' => 'q1', '_block' => 'quote', 'quote' => $blank, 'author' => 'Ada']];
            $html = $this->render('blank.twig', '{{ blocks(page) }}', ['page' => $page]);
            $html = $this->render('blank-head.twig', '{{ blocks(page) }}{{ head() }}', ['page' => $page]);
            $this->assertStringNotContainsString('pf-quote', $html, 'no markup and no style');
            $this->assertStringNotContainsString('Ada', $html);
        }
    }
}
