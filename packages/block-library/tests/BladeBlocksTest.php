<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every block of the package renders the same HTML with its Blade template as with its Twig one, in
 * the live preview (with the block marks) and on the site. A block added to the package adds a row
 * to blocks(); test_every_block_has_a_row() fails until it does (a nested block counts inside the
 * row of the block that renders it).
 */
final class BladeBlocksTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
        $this->write('config/icons.php', "<?php\nreturn ['sets' => ['site' => 'resources/icons']];\n");
        $this->write('resources/icons/leaf.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/></svg>');
    }

    /** @return array<string, array{list<array<string, mixed>>}> a row per block and variant: the stored blocks of a page */
    public static function blocks(): array
    {
        return [
            'columns' => [[self::columns('col1', '1-2', ['c1' => ['A'], 'c2' => ['B', 'B2'], 'c3' => ['Dropped']])]],
            'text' => [[['_uid' => 't1', '_block' => 'text', 'text' => ['en' => '<p>Open <a href="/hours">daily</a>.</p>', 'de' => '<h2>Zeiten</h2><p>Täglich &amp; gern.</p>']]]],
            'quote with author and source' => [[['_uid' => 'q1', '_block' => 'quote', 'quote' => ['en' => "One\ntwo\n\nThree <b>&</b> \"four\"", 'de' => "Eins\n\nZwei 'drei'"], 'author' => 'A & B', 'source' => ['en' => 'Talk', 'de' => 'Vortrag <i>']]]],
            'quote without caption' => [[['_uid' => 'q2', '_block' => 'quote', 'quote' => 'Just this.']]],
            'divider line' => [[['_uid' => 'd1', '_block' => 'divider', 'kind' => 'line', 'size' => 's']]],
            'divider space' => [[['_uid' => 'd2', '_block' => 'divider', 'kind' => 'space', 'size' => 'l']]],
            'hero with text, button and image' => [[['_uid' => 'h1', '_block' => 'hero', 'title' => ['en' => 'Welcome <home>', 'de' => 'Willkommen'], 'text' => ['en' => "One\ntwo\n\nThree & four", 'de' => 'Eins'], 'image' => 'asset:harbour', 'button' => ['kind' => 'url', 'target' => '/visit', 'label' => ['en' => 'Visit', 'de' => 'Besuch'], 'new_tab' => true]]]],
            'hero title only' => [[['_uid' => 'h2', '_block' => 'hero', 'title' => 'Only this', 'button' => ['kind' => 'url', 'target' => 'javascript:x', 'label' => 'No']]]],
            // A button with an address and a blank label (empty, blank in the language, none at all).
            'hero, button label empty' => [[['_uid' => 'h3', '_block' => 'hero', 'title' => 'Blank button', 'button' => ['kind' => 'url', 'target' => '/visit', 'label' => '']]]],
            'hero, button label blank' => [[['_uid' => 'h4', '_block' => 'hero', 'title' => 'Blank button', 'button' => ['kind' => 'url', 'target' => '/visit', 'label' => ['en' => '  ']]]]],
            'hero, button label none' => [[['_uid' => 'h5', '_block' => 'hero', 'title' => 'Blank button', 'button' => ['kind' => 'url', 'target' => '/visit', 'label' => []]]]],
            'image with caption' => [[['_uid' => 'i1', '_block' => 'image', 'image' => 'asset:door', 'caption' => ['en' => 'A <b>door</b>', 'de' => 'Eine Tür'], 'width' => 'wide']]],
            'image without caption' => [[['_uid' => 'i2', '_block' => 'image', 'image' => 'asset:door']]],
            'gallery with lightbox' => [[['_uid' => 'g1', '_block' => 'gallery', 'images' => ['asset:sea', 'asset:noalt-hill'], 'columns' => '2', 'lightbox' => true]]],
            'gallery without lightbox' => [[['_uid' => 'g2', '_block' => 'gallery', 'images' => ['asset:sea', 'gone'], 'columns' => '4']]],
            'call to action with both buttons' => [[['_uid' => 'a1', '_block' => 'call_to_action', 'title' => ['en' => 'Join <us>', 'de' => 'Mach mit'], 'text' => ['en' => "One\ntwo\n\nThree & four", 'de' => 'Eins'], 'button' => ['kind' => 'url', 'target' => '/join', 'label' => ['en' => 'Sign up', 'de' => 'Anmelden']], 'has_second' => true, 'second_button' => ['kind' => 'url', 'target' => 'https://example.org/faq', 'label' => 'FAQ', 'new_tab' => true]]]],
            'call to action, second button off' => [[['_uid' => 'a2', '_block' => 'call_to_action', 'title' => 'Only one', 'button' => ['kind' => 'url', 'target' => '/go', 'label' => 'Go'], 'has_second' => false, 'second_button' => ['kind' => 'url', 'target' => '/kept', 'label' => 'Kept']]]],
            'cards with a title' => [[['_uid' => 'k1', '_block' => 'cards', 'title' => ['en' => 'Our <work>', 'de' => 'Unsere Arbeit'], 'columns' => '4', 'cards' => [
                ['_uid' => 'k11', '_block' => 'card', 'title' => ['en' => 'Boats', 'de' => 'Boote'], 'text' => ['en' => "Built here.\n\nSince 1920 & on.", 'de' => 'Hier gebaut.'], 'image' => 'asset:boat', 'link' => ['kind' => 'url', 'target' => '/boats', 'new_tab' => true]],
                ['_uid' => 'k12', '_block' => 'card', 'title' => 'Nets', 'text' => 'Mended by hand.'],
                ['_uid' => 'k13', '_block' => 'card', 'text' => 'Left out: no title.'],
            ]]]],
            'cards logo with a rich body' => [[['_uid' => 'k3', '_block' => 'cards', 'image_style' => 'logo', 'cards' => [
                ['_uid' => 'k31', '_block' => 'card', 'title' => 'One', 'text' => 'Plain', 'body' => ['en' => '<p>Rich & <b>bold</b></p>', 'de' => '<p>Reich</p>'], 'image' => 'asset:noalt-rope', 'link' => ['kind' => 'url', 'target' => '/one']],
                ['_uid' => 'k32', '_block' => 'card', 'title' => 'Two', 'body' => '<p> </p>'],
            ]]]],
            'quotes in two columns' => [[['_uid' => 'qs1', '_block' => 'quotes', 'columns' => '2', 'quotes' => [
                ['_uid' => 'qs11', '_block' => 'quote', 'quote' => ['en' => "Fine & <good>.\n\nTruly.", 'de' => 'Gut.'], 'author' => 'Ada', 'source' => 'Notes'],
                ['_uid' => 'qs12', '_block' => 'quote', 'quote' => 'Second'],
                ['_uid' => 'qs13', '_block' => 'quote', 'quote' => ' '],
            ]]]],
            'cards without a title' => [[['_uid' => 'k2', '_block' => 'cards', 'cards' => [['_uid' => 'k21', '_block' => 'card', 'title' => 'One', 'link' => ['kind' => 'url', 'target' => '/one']], ['_uid' => 'k22', '_block' => 'card', 'title' => 'Two', 'image' => 'asset:noalt-rope']]]]],
            'video with caption' => [[['_uid' => 'v1', '_block' => 'video', 'video' => ['provider' => 'youtube', 'id' => 'aqz-KE-bpKQ', 'url' => 'https://youtu.be/aqz-KE-bpKQ', 'poster' => null], 'caption' => ['en' => 'Our <harbour> & more', 'de' => 'Unser Hafen']]]],
            'video without caption' => [[['_uid' => 'v2', '_block' => 'video', 'video' => 'https://vimeo.com/76979871']]],
            'table with header and caption' => [[['_uid' => 'b1', '_block' => 'table', 'caption' => ['en' => 'Prices <now>', 'de' => 'Preise'], 'table' => ['head' => [['en' => 'Size', 'de' => 'Grösse'], 'CHF'], 'rows' => [[['en' => 'Small', 'de' => 'Klein'], '10 & up']]]]]],
            'table without header or caption' => [[['_uid' => 'b2', '_block' => 'table', 'table' => ['head' => null, 'rows' => [['a', 'b'], ['c']]]]]],
            'faq with a title' => [[['_uid' => 'f1', '_block' => 'faq', 'title' => ['en' => 'Questions & <answers>', 'de' => 'Fragen'], 'items' => [
                ['_uid' => 'f11', '_block' => 'faq_item', 'question' => ['en' => 'When are you <open>?', 'de' => 'Wann?'], 'answer' => ['en' => '<p>Daily, <a href="/hours">see the hours</a>.</p>', 'de' => '<p>Täglich &amp; gern.</p>']],
                ['_uid' => 'f12', '_block' => 'faq_item', 'question' => 'Dogs?', 'answer' => '<ul><li>On a lead</li></ul>'],
                ['_uid' => 'f13', '_block' => 'faq_item', 'question' => '', 'answer' => '<p>Left out: no question.</p>'],
            ]]]],
            'section with title, anchor and blocks' => [[['_uid' => 's1', '_block' => 'section', 'title' => ['en' => 'About <me>', 'de' => 'Über mich'], 'anchor' => '', 'menu_label' => 'About', 'background' => 'gone', 'blocks' => [
                ['_uid' => 's11', '_block' => 'text', 'text' => '<p>Hello &amp; welcome.</p>'],
                ['_uid' => 's12', '_block' => 'quote', 'quote' => 'Inside.'],
            ]]]],
            'section with image and parallax' => [[['_uid' => 's2', '_block' => 'section', 'title' => 'Company', 'anchor' => 'company', 'image' => 'asset:forest', 'parallax' => true]]],
            'section empty' => [[['_uid' => 's3', '_block' => 'section']]],
            'flip cards with icon, image, details and none' => [[['_uid' => 'fc1', '_block' => 'flip_cards', 'columns' => '2', 'cards' => [
                ['_uid' => 'fc11', '_block' => 'flip_card', 'icon' => 'leaf', 'title' => ['en' => 'Advice & <more>', 'de' => 'Beratung'], 'intro' => ['en' => 'We listen.', 'de' => 'Zuhören.'], 'details' => '<h3>For whom</h3><ul><li>Teams</li></ul>', 'hint' => ''],
                ['_uid' => 'fc12', '_block' => 'flip_card', 'icon' => '', 'image' => 'asset:forest', 'title' => 'Picture', 'details' => '<p>More.</p>', 'hint' => 'Read on'],
                ['_uid' => 'fc13', '_block' => 'flip_card', 'icon' => '', 'title' => 'Plain'],
                ['_uid' => 'fc14', '_block' => 'flip_card', 'title' => ''],
            ]]]],
            'icon list with a title and items' => [[['_uid' => 'il1', '_block' => 'icon_list', 'title' => ['en' => 'Why <us>', 'de' => 'Warum wir'], 'columns' => '3', 'items' => [
                ['_uid' => 'il11', '_block' => 'icon_list_item', 'icon' => 'leaf', 'text' => ['en' => 'Fresh & <clean>', 'de' => 'Frisch']],
                ['_uid' => 'il12', '_block' => 'icon_list_item', 'icon' => '', 'text' => 'No icon'],
                ['_uid' => 'il13', '_block' => 'icon_list_item', 'icon' => 'leaf', 'text' => ''],
            ]]]],
            'faq without a title' => [[['_uid' => 'f2', '_block' => 'faq', 'items' => [['_uid' => 'f21', '_block' => 'faq_item', 'question' => 'Only this?', 'answer' => '<p>Yes.</p>']]]]],
        ];
    }

    /** @param list<array<string, mixed>> $page */
    #[DataProvider('blocks')]
    public function test_blade_renders_what_twig_renders(array $page): void
    {
        // An "asset:<name>" in a row is an image the media library holds (made with the Twig app; the Blade app shares its storage).
        $page = $this->withImages($page);
        $this->assertIsArray($page);
        $twig = [
            $this->render('preview.twig', '<main>{{ blocks(page, true) }}</main>', ['page' => $page], 'de'),
            $this->render('site.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]),
        ];
        $this->useEngine('blade');
        $blade = [
            $this->render('preview.blade.php', '<main>@blocks($page, true)</main>', ['page' => $page], 'de'),
            $this->render('site.blade.php', '<main>@blocks($page)</main>', ['page' => $page]),
        ];

        $this->assertStringContainsString('data-block="' . $page[0]['_uid'] . '"', $twig[0], 'the preview marks');
        $this->assertStringContainsString('class="pf-', $twig[1]);
        $this->assertSame($twig, $blade);
    }

    public function test_every_block_has_a_row(): void
    {
        $rows = [];
        foreach (self::blocks() as [$page]) {
            array_push($rows, ...self::blockKeys($page));
        }
        foreach (self::libraryBlocks() as $class) {
            $key = (new \ReflectionClass($class))->getAttributes(\Preflow\Blocks\Block::class)[0]->newInstance()->key;
            $this->assertContains($key, $rows, $class . ' has no row in blocks()');
        }
    }

    public function test_columns_renders_placed_columns_with_their_widths(): void
    {
        $this->useEngine('blade');
        $page = [self::columns('col1', '1-2', ['c1' => ['A'], 'c2' => ['B', 'B2'], 'c3' => ['Dropped']])];

        $html = $this->render('page.blade.php', '<main>@blocks($page, true)</main>', ['page' => $page], 'de');

        $note = static fn (string $uid, string $title): string => '<div id="Note-[0-9a-f]+-' . $uid . '" data-block="' . $uid . '" data-block-label="Note"><p class="note">' . $title . '</p>\s*</div>';
        $this->assertMatchesRegularExpression(
            '#^<main><div id="Columns-[0-9a-f]+-col1" data-block="col1" data-block-label="block-library.columns.label">'
            . '<div class="pf-columns pf-columns--1-2">'
            . '<div class="pf-columns__cell pf-columns__cell--w1">' . $note('A', 'A-de') . '</div>'
            . '<div class="pf-columns__cell pf-columns__cell--w2">' . $note('B', 'B-de') . $note('B2', 'B2-de') . '</div>'
            . '</div>\s*</div></main>$#',
            $html,
            'one cell per placed column with its width, nested blocks rendered and marked; the dropped column never renders',
        );
    }

    /**
     * Every "_block" in $value, nested ones too (a FAQ item inside its FAQ, a column's blocks), so a
     * nested, data-only block counts by the row of the block that renders it.
     *
     * @return list<string>
     */
    private static function blockKeys(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $keys = isset($value['_block']) && is_string($value['_block']) ? [$value['_block']] : [];
        foreach ($value as $item) {
            array_push($keys, ...self::blockKeys($item));
        }

        return $keys;
    }
}
