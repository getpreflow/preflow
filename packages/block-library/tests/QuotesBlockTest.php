<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Describe\ContentDescription;

/**
 * The quotes block, switched on in a site without Folio (Twig): a grid of the quote block's own
 * figures (each rendered by the quote block, so the markup is the same as a quote on its own).
 */
final class QuotesBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields(): void
    {
        $blocks = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']), true);
        $block = $blocks['quotes'];

        $this->assertSame(['block-library.quotes.label', 'block-library.groups.content', 'block-library.quotes.description', 'quotes', false], [$block['label'], $block['group'], $block['description'], $block['icon'], $block['nested']]);
        $this->assertSame(['quotes' => 'blocks', 'columns' => 'select'], array_map(static fn (array $field): string => $field['type'], $block['fields']));
        $this->assertSame(['quote'], $block['fields']['quotes']['config']['allowed']);
        $this->assertSame(1, $block['fields']['quotes']['config']['min']);
        $this->assertSame('3', $block['fields']['columns']['config']['default']);
        $this->assertSame(['1', '2', '3'], array_map('strval', array_keys($block['fields']['columns']['config']['options'])));
    }

    public function test_quote_is_nested_here_and_still_offered_at_the_top_level(): void
    {
        $registry = $this->app()->container()->get(BlockRegistry::class);
        $keys = static fn (array $groups): array => array_map(static fn ($definition): string => $definition->key, array_merge(...array_values($groups)));

        $this->assertContains('quote', $keys($registry->grouped(null)));
        $this->assertContains('quotes', $keys($registry->grouped(null)));
        $this->assertSame(['quote'], $keys($registry->grouped(['quote'])));
    }

    public function test_renders_each_quote_figure_in_order(): void
    {
        $quote = ['_uid' => 'q1', '_block' => 'quote', 'quote' => ['en' => 'First <one>.', 'de' => 'Erstes.'], 'author' => 'Ada', 'source' => 'Notes'];
        $second = ['_uid' => 'q2', '_block' => 'quote', 'quote' => 'Second.'];
        $page = [
            ['_uid' => 'b1', '_block' => 'quotes', 'columns' => '2', 'quotes' => [$quote, $second]],
            $quote,
        ];

        $html = $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}{{ assets() }}', ['page' => $page]);
        [$html, $head] = explode('<!--head-->', $html);

        $this->assertMatchesRegularExpression(
            '#<div class="pf-quotes pf-quotes--cols-2"><ul class="pf-quotes__list"><li class="pf-quotes__item">'
            . '<div id="Quote-[0-9a-f]+-q1">(<figure class="pf-quote">.*?</figure>)\s*</div></li>'
            . '<li class="pf-quotes__item"><div id="Quote-[0-9a-f]+-q2"><figure class="pf-quote"><blockquote class="pf-quote__text"><p>Second\.</p></blockquote></figure>\s*</div></li></ul></div>#s',
            $html,
        );
        preg_match_all('#<figure class="pf-quote">.*?</figure>#s', $html, $figures);
        $this->assertCount(3, $figures[0]);
        $this->assertSame($figures[0][0], $figures[0][2], 'the figure is the same as a quote on its own');
        $this->assertStringContainsString('<p>First &lt;one&gt;.</p>', $figures[0][0]);
        $this->assertStringContainsString('<span class="pf-quote__author">Ada</span>, <cite class="pf-quote__source">Notes</cite>', $figures[0][0]);
        $this->assertSame(1, substr_count($head, 'The quotes block (preflow/block-library)'), 'the CSS once');
        $this->assertStringNotContainsString('style="', $html);

        $this->assertStringContainsString('<p>Erstes.</p>', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'));
    }

    public function test_an_unknown_columns_value_reads_as_three_and_foreign_blocks_are_skipped(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [
            ['_uid' => 'b1', '_block' => 'quotes', 'columns' => '9', 'quotes' => [
                ['_uid' => 'x', '_block' => 'text', 'text' => '<p>Orphan</p>'],
                'junk',
                ['_uid' => 'q1', '_block' => 'quote', 'quote' => 'Kept.'],
            ]],
        ]]);

        $this->assertStringContainsString('pf-quotes--cols-3', $html);
        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertSame(1, substr_count($html, '<li class="pf-quotes__item">'));
    }

    public function test_empty_quotes_render_nothing(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}{{ assets() }}', ['page' => [
            ['_uid' => 'b1', '_block' => 'quotes'],
            ['_uid' => 'b2', '_block' => 'quotes', 'quotes' => [['_uid' => 'q1', '_block' => 'quote', 'quote' => ' ', 'author' => 'Nobody']]],
        ]]);

        $this->assertStringNotContainsString('pf-quotes', $html);
        $this->assertStringNotContainsString('Nobody', $html);
    }
}
