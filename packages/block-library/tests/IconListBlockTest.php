<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Describe\ContentDescription;

/**
 * The icon list block, switched on in a site without Folio (Twig): a title and items (the nested,
 * data-only "icon_list_item" blocks), each an icon from the site's icon sets and a short text, in
 * one to four columns. The icons are drawn by the icon sets of preflow/fields (0.100).
 */
final class IconListBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
        $this->write('config/icons.php', "<?php\nreturn ['sets' => ['site' => 'resources/icons']];\n");
        $this->write('resources/icons/leaf.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/></svg>');
        $this->write('resources/icons/building.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect x="3" y="1" width="10" height="14"/></svg>');
    }

    public function test_described_with_its_fields_and_its_nested_item(): void
    {
        $blocks = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']), true);
        $list = $blocks['icon_list'];
        $item = $blocks['icon_list_item'];

        $this->assertSame(['block-library.icon_list.label', 'block-library.groups.content', 'block-library.icon_list.description', 'icon-list', false], [$list['label'], $list['group'], $list['description'], $list['icon'], $list['nested']]);
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['translatable'], $field['required']];
        $this->assertSame([
            'title' => ['string', 'block-library.icon_list.fields.title.label', true, false],
            'items' => ['blocks', 'block-library.icon_list.fields.items.label', false, false],
            'columns' => ['select', 'block-library.icon_list.fields.columns.label', false, false],
        ], array_map($shape, $list['fields']));
        $this->assertSame(['icon_list_item'], $list['fields']['items']['config']['allowed']);
        $this->assertSame(0, $list['fields']['items']['config']['min'] ?? 0);
        $this->assertSame('4', $list['fields']['columns']['config']['default']);
        $this->assertSame(['1', '2', '3', '4'], array_map('strval', array_keys($list['fields']['columns']['config']['options'])));

        $this->assertTrue($item['nested']);
        $this->assertSame([
            'icon' => ['icon', 'block-library.icon_list_item.fields.icon.label', false, false],
            'text' => ['text', 'block-library.icon_list_item.fields.text.label', true, true],
        ], array_map($shape, $item['fields']));
    }

    public function test_the_item_is_not_offered_at_the_top_level(): void
    {
        $registry = $this->app()->container()->get(BlockRegistry::class);
        $keys = static fn (array $groups): array => array_map(static fn ($definition): string => $definition->key, array_merge(...array_values($groups)));

        $this->assertNotContains('icon_list_item', $keys($registry->grouped(null)));
        $this->assertContains('icon_list', $keys($registry->grouped(null)));
        $this->assertSame(['icon_list_item'], $keys($registry->grouped(['icon_list_item'])));
    }

    public function test_renders_the_items_in_order_with_their_icons(): void
    {
        $page = [self::list([
            self::item('i1', 'leaf', ['en' => 'Fresh <air>', 'de' => 'Frische Luft']),
            self::item('i2', 'building', 'Rooms'),
        ], ['en' => 'Why us', 'de' => 'Warum wir'], '2')];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main><!--head-->{{ head() }}{{ assets() }}', ['page' => $page]);
        [$html, $head] = explode('<!--head-->', $html);

        $this->assertMatchesRegularExpression(
            '#^<main><div id="IconList-[0-9a-f]+-l1"><div class="pf-icon-list pf-icon-list--cols-2"><h3>Why us</h3><ul>'
            . '<li><span class="pf-icon-list__icon"><svg [^>]*class="pf-icon"[^>]*>.*?</svg></span><p>Fresh &lt;air&gt;</p></li>'
            . '<li><span class="pf-icon-list__icon"><svg [^>]*class="pf-icon"[^>]*>.*?</svg></span><p>Rooms</p></li>'
            . '</ul></div>\s*</div></main>$#s',
            $html,
        );
        $this->assertSame(2, substr_count($html, '<svg'));
        $this->assertLessThan(strpos($html, 'Rooms'), strpos($html, 'Fresh'));
        $this->assertSame(1, substr_count($head, 'The icon list block (preflow/block-library)'), 'the CSS once');
        $this->assertStringNotContainsString('style="', $html);
        $this->assertStringContainsString('<h3>Warum wir</h3>', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'));
    }

    public function test_an_item_without_a_usable_icon_renders_without_the_icon_span(): void
    {
        $page = [self::list([
            self::item('i1', '', 'No icon'),
            self::item('i2', 'gone', 'Unknown icon'),
            self::item('i3', 'leaf', 'With icon'),
        ])];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('<li><p>No icon</p></li><li><p>Unknown icon</p></li><li><span class="pf-icon-list__icon">', $html);
        $this->assertSame(1, substr_count($html, 'pf-icon-list__icon'));
    }

    public function test_an_item_without_text_and_foreign_blocks_are_left_out(): void
    {
        $page = [self::list([
            self::item('i1', 'leaf', ' '),
            ['_uid' => 'x1', '_block' => 'text', 'text' => '<p>Orphan text.</p>'],
            'Orphan string',
            self::item('i2', 'leaf', 'Only this'),
        ], '')];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('<div class="pf-icon-list pf-icon-list--cols-4"><ul><li><span class="pf-icon-list__icon">', $html, 'no empty <h3>');
        $this->assertSame(1, substr_count($html, '<li>'));
        $this->assertStringNotContainsString('Orphan', $html);
    }

    public function test_empty_icon_list_renders_nothing(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [
            ['_uid' => 'l1', '_block' => 'icon_list'],
            self::list([self::item('i1', 'leaf', '')], ' ', '3', 'l2'),
        ]]);

        $this->assertStringNotContainsString('pf-icon-list', $html);
        $this->assertStringNotContainsString('<ul', $html);
        $this->assertStringNotContainsString('<h3', $html);
    }

    public function test_a_title_without_items_renders_only_the_title(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [self::list([], 'Soon')]]);

        $this->assertStringContainsString('<div class="pf-icon-list pf-icon-list--cols-4"><h3>Soon</h3></div>', $html);
    }

    public function test_columns_class_and_an_unknown_value_falls_back_to_four(): void
    {
        foreach (['1' => '1', '2' => '2', '3' => '3', '4' => '4', '9' => '4', '' => '4'] as $stored => $class) {
            $html = $this->render('c' . $stored . '.twig', '{{ blocks(page) }}', ['page' => [self::list([self::item('i1', 'leaf', 'A')], '', (string) $stored)]]);
            $this->assertStringContainsString('class="pf-icon-list pf-icon-list--cols-' . $class . '"', $html, 'stored "' . $stored . '"');
        }
    }

    public function test_without_icon_sets_the_text_still_shows(): void
    {
        unlink($this->dir . '/config/icons.php');

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [self::list([self::item('i1', 'leaf', 'Plain')])]]);

        $this->assertStringContainsString('<li><p>Plain</p></li>', $html);
    }

    /**
     * @param list<mixed> $items
     * @param array<string, string>|string $title
     * @return array<string, mixed>
     */
    private static function list(array $items, array|string $title = '', string $columns = '4', string $uid = 'l1'): array
    {
        return ['_uid' => $uid, '_block' => 'icon_list', 'title' => $title, 'columns' => $columns, 'items' => $items];
    }

    /**
     * @param array<string, string>|string $text
     * @return array<string, mixed>
     */
    private static function item(string $uid, string $icon, array|string $text): array
    {
        return ['_uid' => $uid, '_block' => 'icon_list_item', 'icon' => $icon, 'text' => $text];
    }
}
