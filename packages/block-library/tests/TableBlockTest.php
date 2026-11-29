<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\Describe\ContentDescription;

/**
 * The table block, switched on in a site without Folio (Twig): a table field drawn by preflow/fields'
 * table_html() (the header row as <th scope="col">, each cell in the page's language) in a
 * <figure>, the caption in its <figcaption>.
 */
final class TableBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields_labels_and_group(): void
    {
        $table = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['table']), true);

        $this->assertSame(['block-library.table.label', 'block-library.groups.media', 'block-library.table.description', 'table'], [$table['label'], $table['group'], $table['description'], $table['icon']]);
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['help'], $field['translatable'], $field['required']];
        $this->assertSame([
            'table' => ['table', 'block-library.table.fields.table.label', 'block-library.table.fields.table.help', false, true],
            'caption' => ['string', 'block-library.table.fields.caption.label', 'block-library.table.fields.caption.help', true, false],
        ], array_map($shape, $table['fields']));
    }

    public function test_renders_a_figure_with_column_headers_and_its_caption(): void
    {
        $page = [['_uid' => 't1', '_block' => 'table', 'caption' => ['en' => 'Prices <2026>', 'de' => 'Preise 2026'], 'table' => [
            'head' => [['en' => 'Size', 'de' => 'Grösse'], 'CHF'],
            'rows' => [[['en' => 'Small', 'de' => 'Klein'], '10'], ['Large & more', '12']],
        ]]];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '<main>{{ blocks(page) }}</main><!--head-->{{ head() }}', ['page' => $page]));

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Table-[0-9a-f]+-t1"><figure class="pf-table"><figcaption class="pf-table__caption">Prices &lt;2026&gt;</figcaption>'
            . '<div class="pf-table__scroll"><table class="preflow-table"><thead><tr><th scope="col">Size</th><th scope="col">CHF</th></tr></thead>'
            . '<tbody><tr><td>Small</td><td>10</td></tr><tr><td>Large &amp; more</td><td>12</td></tr></tbody></table></div>'
            . '</figure>\s*</div></main>$#',
            $html,
            'the caption names the figure, then the table: header cells are <th scope="col">, every text escaped',
        );
        $this->assertSame(1, substr_count($head, 'The table block (preflow/block-library)'));

        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('<figcaption class="pf-table__caption">Preise 2026</figcaption>', $de);
        $this->assertStringContainsString('<th scope="col">Grösse</th>', $de);
        $this->assertStringContainsString('<td>Klein</td>', $de);
    }

    public function test_without_header_or_caption_and_empty_tables(): void
    {
        $page = [
            // Stored as JSON text (SQL storage), no header row, no caption.
            ['_uid' => 't1', '_block' => 'table', 'table' => (string) json_encode(['head' => null, 'rows' => [['a', 'b']]]), 'caption' => ' '],
            // No table, or only empty cells: nothing renders.
            ['_uid' => 't2', '_block' => 'table', 'caption' => 'Orphan one'],
            ['_uid' => 't3', '_block' => 'table', 'table' => ['head' => ['', ''], 'rows' => [['', '']]], 'caption' => 'Orphan two'],
            ['_uid' => 't4', '_block' => 'table', 'table' => ['head' => ['x']], 'caption' => 'Orphan three'],
        ];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}', ['page' => $page]));

        $this->assertStringContainsString('<figure class="pf-table"><div class="pf-table__scroll"><table class="preflow-table"><tbody><tr><td>a</td><td>b</td></tr></tbody></table></div></figure>', $html, 'no thead, no empty figcaption');
        $this->assertStringNotContainsString('<th', $html);
        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertSame(1, substr_count($html, '<figure'));
        $this->assertSame(1, substr_count($head, 'The table block (preflow/block-library)'));
    }

    public function test_the_css_is_added_once_for_two_tables(): void
    {
        $table = ['head' => ['A'], 'rows' => [['1']]];
        $page = [['_uid' => 't1', '_block' => 'table', 'table' => $table], ['_uid' => 't2', '_block' => 'table', 'table' => $table]];

        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}', ['page' => $page]);

        $this->assertSame(2, substr_count($html, '<figure class="pf-table">'));
        $this->assertSame(1, substr_count($html, 'The table block (preflow/block-library)'));
    }

    public function test_a_caption_of_invisible_spaces_shows_no_figcaption(): void
    {
        $page = [['_uid' => 't1', '_block' => 'table', 'table' => ['head' => null, 'rows' => [['a']]], 'caption' => "\u{00A0}\u{FEFF}"]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('<figure class="pf-table"><div class="pf-table__scroll">', $html);
        $this->assertStringNotContainsString('<figcaption', $html, 'no-break and zero-width spaces are blank too');
    }
}
