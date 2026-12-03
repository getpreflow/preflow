<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Describe\ContentDescription;

/**
 * The flip cards block, switched on in a site without Folio (Twig): cards (the nested, data-only
 * "flip_card" blocks), each a front (icon or image, title), a back (small icon, title, intro, hint)
 * and details that open over the grid. The details are in the page, so a visitor without the
 * script reads them; the script (FlipCards.js) turns the cards and opens the details.
 */
final class FlipCardsBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
        $this->write('config/icons.php', "<?php\nreturn ['sets' => ['site' => 'resources/icons']];\n");
        $this->write('resources/icons/leaf.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/></svg>');
    }

    public function test_described_with_its_fields_and_its_nested_card(): void
    {
        $blocks = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']), true);
        $block = $blocks['flip_cards'];
        $card = $blocks['flip_card'];

        $this->assertSame(['block-library.flip_cards.label', 'block-library.groups.content', 'block-library.flip_cards.description', 'flip-cards', false], [$block['label'], $block['group'], $block['description'], $block['icon'], $block['nested']]);
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['translatable'], $field['required']];
        $this->assertSame([
            'cards' => ['blocks', 'block-library.flip_cards.fields.cards.label', false, false],
            'columns' => ['select', 'block-library.flip_cards.fields.columns.label', false, false],
        ], array_map($shape, $block['fields']));
        $this->assertSame(['flip_card'], $block['fields']['cards']['config']['allowed']);
        $this->assertSame(1, $block['fields']['cards']['config']['min']);
        $this->assertSame('3', $block['fields']['columns']['config']['default']);
        $this->assertSame(['1', '2', '3'], array_map('strval', array_keys($block['fields']['columns']['config']['options'])));

        $this->assertTrue($card['nested']);
        $this->assertSame([
            'icon' => ['icon', 'block-library.flip_card.fields.icon.label', false, false],
            'image' => ['asset', 'block-library.flip_card.fields.image.label', false, false],
            'title' => ['string', 'block-library.flip_card.fields.title.label', true, true],
            'intro' => ['text', 'block-library.flip_card.fields.intro.label', true, false],
            'details' => ['richtext', 'block-library.flip_card.fields.details.label', true, false],
            'hint' => ['string', 'block-library.flip_card.fields.hint.label', true, false],
        ], array_map($shape, $card['fields']));
        $this->assertSame('image/*', $card['fields']['image']['config']['asset']['accept']);
    }

    public function test_the_card_is_not_offered_at_the_top_level(): void
    {
        $registry = $this->app()->container()->get(BlockRegistry::class);
        $keys = static fn (array $groups): array => array_map(static fn ($definition): string => $definition->key, array_merge(...array_values($groups)));

        $this->assertNotContains('flip_card', $keys($registry->grouped(null)));
        $this->assertContains('flip_cards', $keys($registry->grouped(null)));
    }

    public function test_renders_front_back_and_details_for_each_card(): void
    {
        $page = [self::block([
            self::card('c1', ['icon' => 'leaf', 'title' => ['en' => 'Advice <now>', 'de' => 'Beratung'], 'intro' => ['en' => 'We listen first.', 'de' => 'Zuerst zuhören.'], 'details' => ['en' => '<h3>For whom</h3><ul><li>Teams</li></ul>', 'de' => '<p>Für Teams.</p>']]),
            self::card('c2', ['icon' => 'leaf', 'title' => 'Training', 'intro' => 'Hands on.', 'details' => '<p>Workshops.</p>', 'hint' => 'Read more']),
        ], '2')];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main><!--head-->{{ head() }}{{ assets() }}', ['page' => $page]);
        [$html, $head] = explode('<!--head-->', $html);

        $this->assertMatchesRegularExpression('#<div class="pf-flip-cards pf-flip-cards--cols-2"><ul class="pf-flip-cards__grid">#', $html);
        $this->assertSame(2, substr_count($html, '<li class="pf-flip-cards__item">'));
        $this->assertMatchesRegularExpression(
            '#<button type="button" class="pf-flip-cards__card">'
            . '<span class="pf-flip-cards__front"><span class="pf-flip-cards__media" aria-hidden="true"><svg [^>]*class="pf-icon"[^>]*>.*?</svg></span><span class="pf-flip-cards__title" id="(FlipCards-[0-9a-f]+-b1-1)-title">Advice &lt;now&gt;</span></span>'
            . '<span class="pf-flip-cards__back"><span class="pf-flip-cards__media pf-flip-cards__media--small" aria-hidden="true"><svg [^>]*>.*?</svg></span><span class="pf-flip-cards__title pf-flip-cards__title--small" aria-hidden="true">Advice &lt;now&gt;</span>'
            . '<span class="pf-flip-cards__intro">We listen first.</span><span class="pf-flip-cards__hint">Click for details</span></span></button>'
            . '<div class="pf-flip-cards__details" id="\1" role="region" aria-labelledby="\1-title" tabindex="-1"><div class="pf-flip-cards__text"><h3>For whom</h3><ul><li>Teams</li></ul></div>'
            . '<button type="button" class="pf-flip-cards__close" aria-label="Close">×</button></div></li>#s',
            $html,
        );
        $this->assertStringNotContainsString('aria-expanded', $html, 'without the script the card opens nothing, so it claims nothing: FlipCards.js adds aria-expanded and aria-controls');
        $this->assertStringNotContainsString('aria-controls', $html);
        $this->assertStringEndsWith('-b1-2', $this->id($html, 2), 'each card its own id');
        $this->assertStringContainsString('<div class="pf-flip-cards__details" id="' . $this->id($html, 2) . '"', $html);
        $this->assertStringContainsString('<span class="pf-flip-cards__hint">Read more</span>', $html, 'the editor\'s hint');
        $this->assertStringContainsString('<div class="pf-flip-cards__text"><p>Workshops.</p></div>', $html);
        $this->assertStringNotContainsString('style="', $html);
        $this->assertStringNotContainsString('pf-flip-cards--editing', $html);
        $this->assertSame(1, substr_count($head, 'The flip cards block (preflow/block-library)'), 'the CSS once');
        $this->assertSame(1, substr_count($head . $html, 'function initFlipCards('), 'the script once');

        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('>Beratung</span>', $de);
        $this->assertStringContainsString('<span class="pf-flip-cards__hint">Klicken für Details</span>', $de);
        $this->assertStringContainsString('aria-label="Schließen"', $de);
        $this->assertStringContainsString('<p>Für Teams.</p>', $de);
    }

    public function test_a_card_without_details_renders_no_details_panel_and_no_hint(): void
    {
        $page = [self::block([self::card('c1', ['icon' => 'leaf', 'title' => 'Plain', 'intro' => 'Just this.', 'details' => '<p> </p>', 'hint' => 'Ignored'])])];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('<div class="pf-flip-cards__card pf-flip-cards__card--static"><span class="pf-flip-cards__front">', $html, 'nothing to open: no button, and it does not turn');
        $this->assertStringContainsString('<span class="pf-flip-cards__intro">Just this.</span></span></div></li>', $html);
        $this->assertStringNotContainsString('pf-flip-cards__details', $html);
        $this->assertStringNotContainsString('pf-flip-cards__hint', $html);
        $this->assertStringNotContainsString('aria-expanded', $html);
        $this->assertStringNotContainsString('<button', $html);
    }

    public function test_a_static_card_keeps_its_intro_in_view_without_turning(): void
    {
        // A card without details is no button: no keyboard focus, and a tap is no reliable :hover. So
        // it never turns; its intro shows under the front (the back's repeated picture and title hidden).
        $css = (string) file_get_contents(dirname(__DIR__) . '/src/FlipCards/FlipCards.css');
        $rules = (string) preg_replace('~/\*.*?\*/~s', '', $css);

        $this->assertStringContainsString('.pf-flip-cards:not(.pf-flip-cards--editing) .pf-flip-cards__card--static .pf-flip-cards__back > :not(.pf-flip-cards__intro)', $rules, 'only the intro of the back shows');
        preg_match_all('/([^{}]*)\{[^}]*(?:rotateY|backface-visibility|grid-area)[^}]*\}/', $rules, $turning);
        $this->assertNotEmpty($turning[1]);
        foreach ($turning[1] as $selectors) {
            foreach (array_map('trim', explode(',', $selectors)) as $selector) {
                $this->assertStringContainsString('.pf-flip-cards__card:not(.pf-flip-cards__card--static)', $selector, 'a rule that turns a card leaves the static ones alone: ' . $selector);
            }
        }
    }

    public function test_editing_render_shows_every_face(): void
    {
        $page = [self::block([self::card('c1', ['icon' => 'leaf', 'title' => 'Advice', 'intro' => 'Intro', 'details' => '<p>More.</p>'])])];

        $preview = $this->renderPreview('preview.twig', '{{ blocks(page) }}<!--head-->{{ assets() }}', ['page' => $page]);
        [$html, $assets] = explode('<!--head-->', $preview);

        $this->assertStringContainsString('data-block="b1"', $html, 'a preview render (the block marks)');
        $this->assertStringContainsString('<div class="pf-flip-cards pf-flip-cards--cols-3 pf-flip-cards--editing">', $html);
        foreach (['pf-flip-cards__front', 'pf-flip-cards__back', 'pf-flip-cards__intro', 'pf-flip-cards__hint', 'pf-flip-cards__details'] as $part) {
            $this->assertStringContainsString($part, $html, $part);
        }
        $this->assertStringNotContainsString('function initFlipCards(', $assets . $html, 'nothing turns while editing');

        $site = $this->render('site.twig', '{{ blocks(page) }}', ['page' => $page]);
        $this->assertStringNotContainsString('pf-flip-cards--editing', $site);
    }

    public function test_the_image_is_used_when_the_icon_is_empty(): void
    {
        $image = $this->image('forest', ['en' => 'A forest']);
        $page = [self::block([
            self::card('c1', ['icon' => '', 'image' => $image, 'title' => 'Picture']),
            self::card('c2', ['icon' => 'leaf', 'image' => $image, 'title' => 'Icon wins']),
            self::card('c3', ['icon' => 'gone', 'image' => 'missing-asset', 'title' => 'Bare']),
        ])];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);
        $items = explode('<li class="pf-flip-cards__item">', $html);

        $this->assertMatchesRegularExpression('#<span class="pf-flip-cards__media" aria-hidden="true">(<picture>.*?)?<img [^>]*alt=""[^>]*class="pf-flip-cards__image"#s', $items[1]);
        $this->assertSame(2, substr_count($items[1], 'class="pf-flip-cards__image"'), 'front and back');
        $this->assertStringContainsString('<svg', $items[2]);
        $this->assertStringNotContainsString('<img', $items[2], 'the icon is used when there is one');
        $this->assertStringNotContainsString('pf-flip-cards__media', $items[3], 'neither: no empty frame');
        $this->assertStringContainsString('<span class="pf-flip-cards__front"><span class="pf-flip-cards__title"', $items[3]);
    }

    public function test_empty_flip_cards_render_nothing(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [
            ['_uid' => 'b1', '_block' => 'flip_cards'],
            self::block([self::card('c1', ['title' => ' ', 'intro' => 'No title']), ['_uid' => 'x', '_block' => 'text', 'text' => '<p>Orphan</p>'], 'Orphan'], '3', 'b2'),
        ]]);

        $this->assertStringNotContainsString('pf-flip-cards', $html);
        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertStringNotContainsString('initFlipCards', $html);
    }

    public function test_a_card_with_only_a_title_renders_without_holes(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [self::block([self::card('c1', ['title' => 'Only'])], '9')]]);

        $this->assertStringContainsString('<div class="pf-flip-cards pf-flip-cards--cols-3">', $html, 'an unknown column count renders as 3');
        $this->assertStringContainsString('<div class="pf-flip-cards__card pf-flip-cards__card--static"><span class="pf-flip-cards__front"><span class="pf-flip-cards__title" id="', $html);
        $this->assertStringNotContainsString('pf-flip-cards__intro', $html);
        $this->assertStringNotContainsString('pf-flip-cards__media', $html);
    }

    public function test_blade_renders_what_twig_renders(): void
    {
        $page = [self::block([
            self::card('c1', ['icon' => 'leaf', 'title' => ['en' => 'A & <b>', 'de' => 'Ä'], 'intro' => "Two\nlines", 'details' => '<p>Text</p>', 'hint' => '']),
            self::card('c2', ['icon' => '', 'title' => 'No details', 'intro' => '']),
        ], '1')];

        $twig = [
            $this->render('preview.twig', '<main>{{ blocks(page, true) }}</main>', ['page' => $page], 'de'),
            $this->render('site.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]),
        ];
        $this->useEngine('blade');
        $blade = [
            $this->render('preview.blade.php', '<main>@blocks($page, true)</main>', ['page' => $page], 'de'),
            $this->render('site.blade.php', '<main>@blocks($page)</main>', ['page' => $page]),
        ];

        $this->assertStringContainsString('pf-flip-cards--editing', $twig[0]);
        $this->assertSame($twig, $blade);
    }

    /** The id of the nth card's details panel (the one FlipCards.js names in the button's aria-controls). */
    private function id(string $html, int $n): string
    {
        preg_match_all('/<div class="pf-flip-cards__details" id="([^"]+)"/', $html, $ids);

        return $ids[1][$n - 1] ?? '';
    }

    /**
     * @param list<mixed> $cards
     * @return array<string, mixed>
     */
    private static function block(array $cards, string $columns = '3', string $uid = 'b1'): array
    {
        return ['_uid' => $uid, '_block' => 'flip_cards', 'columns' => $columns, 'cards' => $cards];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function card(string $uid, array $values): array
    {
        return ['_uid' => $uid, '_block' => 'flip_card'] + $values;
    }
}
