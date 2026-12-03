<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\BlockLibrary\BlockLibraryServiceProvider;
use Preflow\BlockLibrary\Tests\Fixtures\Live\LiveAddressesProvider;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\BlocksServiceProvider;
use Preflow\Blocks\Describe\ContentDescription;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\SystemClock;
use Preflow\Data\DataManager;
use Preflow\Data\Records\RecordInput;
use Preflow\Fields\FieldsServiceProvider;
use Preflow\Media\MediaServiceProvider;
use Preflow\Publishing\Publisher;
use Preflow\Publishing\PublishingServiceProvider;
use Preflow\Publishing\RecordDeleter;
use Preflow\Validation\ValidationException;

/**
 * The cards block, switched on in a site without Folio (Twig), with publishing and the site's own
 * RecordAddresses (which also answers RecordTitles): cards an editor writes, and cards that link to
 * a post and show its title, as the page reads the post (the published copy on the site, the
 * working copy in a preview).
 */
final class CardsBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn('true', [BlocksServiceProvider::class, FieldsServiceProvider::class, MediaServiceProvider::class, PublishingServiceProvider::class, LiveAddressesProvider::class, BlockLibraryServiceProvider::class]);
        $this->writeModel('post', ['label' => 'Posts', 'publishing' => true, 'fields' => [
            'title' => ['type' => 'string', 'translatable' => true, 'validate' => ['required']],
        ]]);
        $this->writeModel('landing', ['label' => 'Landings', 'fields' => ['sections' => ['type' => 'blocks']]]);
    }

    public function test_described_with_its_fields_and_its_nested_card(): void
    {
        $blocks = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']), true);
        $cards = $blocks['cards'];
        $card = $blocks['card'];

        $this->assertSame(['block-library.cards.label', 'block-library.groups.content', 'block-library.cards.description', 'cards'], [$cards['label'], $cards['group'], $cards['description'], $cards['icon']]);
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['translatable'], $field['required']];
        $this->assertSame([
            'title' => ['string', 'block-library.cards.fields.title.label', true, false],
            'cards' => ['blocks', 'block-library.cards.fields.cards.label', false, false],
            'columns' => ['select', 'block-library.cards.fields.columns.label', false, false],
            'image_style' => ['select', 'block-library.cards.fields.image_style.label', false, false],
        ], array_map($shape, $cards['fields']));
        $this->assertSame('cover', $cards['fields']['image_style']['config']['default']);
        $this->assertSame(['cover', 'logo'], array_map('strval', array_keys($cards['fields']['image_style']['config']['options'])));
        $this->assertSame(['card'], $cards['fields']['cards']['config']['allowed']);
        $this->assertSame(1, $cards['fields']['cards']['config']['min']);
        $this->assertSame('3', $cards['fields']['columns']['config']['default']);

        $this->assertSame(['block-library.card.label', 'block-library.groups.content', 'block-library.card.description', 'card', true], [$card['label'], $card['group'], $card['description'], $card['icon'], $card['nested']]);
        $this->assertSame([
            'title' => ['string', 'block-library.card.fields.title.label', true, false],
            'text' => ['text', 'block-library.card.fields.text.label', true, false],
            'body' => ['richtext', 'block-library.card.fields.body.label', true, false],
            'image' => ['asset', 'block-library.card.fields.image.label', false, false],
            'link' => ['link', 'block-library.card.fields.link.label', false, false],
        ], array_map($shape, $card['fields']));
    }

    public function test_card_is_not_offered_at_the_top_level(): void
    {
        $registry = $this->app()->container()->get(BlockRegistry::class);
        $keys = static fn (array $groups): array => array_map(static fn ($definition): string => $definition->key, array_merge(...array_values($groups)));

        $this->assertNotContains('card', $keys($registry->grouped(null)), 'a field without "allowed" does not offer it');
        $this->assertContains('cards', $keys($registry->grouped(null)));
        $this->assertSame(['card'], $keys($registry->grouped(['card'])), 'the cards field offers it');

        $data = $this->app()->container()->get(DataManager::class);
        $type = $data->getTypeRegistry()?->get('landing');
        $this->assertNotNull($type);
        $card = ['_uid' => 'aaaaaaaaaaaaaaaa', '_block' => 'card', 'title' => 'Loose'];
        try {
            $data->saveType($this->app()->container()->get(RecordInput::class)->create($type, ['uuid' => 'l1', 'sections' => [$card]]));
            $this->fail('a card was written outside the cards block');
        } catch (ValidationException $e) {
            $this->assertSame(['sections.aaaaaaaaaaaaaaaa._block' => ['"Card" can only be placed inside a block that offers it.']], $e->errors());
        }
        $this->assertNull($data->findType('landing', 'l1'));

        $data->saveType($this->app()->container()->get(RecordInput::class)->create($type, ['uuid' => 'l2', 'sections' => [['_uid' => 'bbbbbbbbbbbbbbbb', '_block' => 'cards', 'cards' => [$card]]]]));
        $this->assertNotNull($data->findType('landing', 'l2'), 'inside the cards block it is saved');
    }

    public function test_renders_inline_cards_with_one_link_each(): void
    {
        $id = $this->image('boat', ['en' => 'A boat', 'de' => 'Ein Boot']);
        $page = [['_uid' => 'c1', '_block' => 'cards', 'title' => ['en' => 'Our <work>', 'de' => 'Unsere Arbeit'], 'columns' => '2', 'cards' => [
            ['_uid' => 'k1', '_block' => 'card', 'title' => ['en' => 'Boats', 'de' => 'Boote'], 'text' => ['en' => "Built here.\n\nSince 1920.", 'de' => 'Hier gebaut.'], 'image' => $id,
                'link' => ['kind' => 'url', 'target' => '/boats', 'label' => 'Ignored: the title names the link', 'new_tab' => true]],
            ['_uid' => 'k2', '_block' => 'card', 'title' => 'Nets', 'text' => 'Mended by hand.'],
        ]]];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]);

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Cards-[0-9a-f]+-c1"><div class="pf-cards pf-cards--columns-2"><h2 class="pf-cards__heading">Our &lt;work&gt;</h2><ul class="pf-cards__list">'
            . '<li class="pf-cards__card"><div class="pf-cards__body"><h3 class="pf-cards__title"><a class="pf-cards__link" href="/boats" target="_blank" rel="noopener noreferrer">Boats</a></h3>'
            . '<p class="pf-cards__text">Built here.</p><p class="pf-cards__text">Since 1920.</p></div><div class="pf-cards__media">(<picture>.*</picture>|<img [^>]*>)</div></li>'
            . '<li class="pf-cards__card"><div class="pf-cards__body"><h3 class="pf-cards__title">Nets</h3><p class="pf-cards__text">Mended by hand.</p></div></li>'
            . '</ul></div>\s*</div></main>$#s',
            $html,
            'the title and text first (the CSS shows the image above them), one link per card around its title',
        );
        $this->assertSame(1, substr_count($html, '<a '), 'one <a> for the linked card, none for the other; the image is not a second link');
        $this->assertStringContainsString('alt="A boat"', $html);
        $this->assertStringNotContainsString('Ignored', $html);

        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('<h2 class="pf-cards__heading">Unsere Arbeit</h2>', $de);
        $this->assertStringContainsString('>Boote</a></h3><p class="pf-cards__text">Hier gebaut.</p></div>', $de);
    }

    public function test_without_a_title_the_cards_are_the_headings_and_empty_cards_are_left_out(): void
    {
        $page = [
            ['_uid' => 'c1', '_block' => 'cards', 'columns' => '9', 'cards' => [
                ['_uid' => 'k1', '_block' => 'card', 'title' => 'One'],
                // No title and a link that is no record: not rendered (a link would have no name).
                ['_uid' => 'k2', '_block' => 'card', 'title' => ' ', 'text' => 'Orphan text', 'link' => ['kind' => 'url', 'target' => '/x', 'label' => 'Orphan label']],
                ['_uid' => 'k3', '_block' => 'card', 'text' => 'Orphan too'],
                // A link that leads nowhere: the title without a link.
                ['_uid' => 'k4', '_block' => 'card', 'title' => 'Four', 'link' => ['kind' => 'url', 'target' => 'javascript:alert(1)']],
            ]],
            // No card left to show: nothing renders.
            ['_uid' => 'c2', '_block' => 'cards', 'title' => 'Orphan heading', 'cards' => [['_uid' => 'k5', '_block' => 'card', 'text' => 'Orphan five']]],
            ['_uid' => 'c3', '_block' => 'cards', 'title' => 'Orphan empty'],
        ];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}', ['page' => $page]));

        $this->assertStringContainsString('<div class="pf-cards pf-cards--columns-3"><ul class="pf-cards__list"><li class="pf-cards__card"><div class="pf-cards__body"><h2 class="pf-cards__title">One</h2></div></li><li class="pf-cards__card"><div class="pf-cards__body"><h2 class="pf-cards__title">Four</h2></div></li></ul></div>', $html, 'an unknown column count reads as 3');
        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertStringNotContainsString('<a', $html);
        $this->assertSame(1, substr_count($head, 'The cards block (preflow/block-library)'), 'the CSS once');
    }

    public function test_the_default_image_style_renders_as_before(): void
    {
        $id = $this->image('boat', ['en' => 'A boat']);
        $cards = [['_uid' => 'k1', '_block' => 'card', 'title' => 'Boats', 'text' => 'Built here.', 'image' => $id]];
        $plain = $this->render('plain.twig', '{{ blocks(page) }}', ['page' => [['_uid' => 'c1', '_block' => 'cards', 'cards' => $cards]]]);
        $cover = $this->render('cover.twig', '{{ blocks(page) }}', ['page' => [['_uid' => 'c1', '_block' => 'cards', 'image_style' => 'cover', 'cards' => $cards]]]);
        $unknown = $this->render('unknown.twig', '{{ blocks(page) }}', ['page' => [['_uid' => 'c1', '_block' => 'cards', 'image_style' => 'bogus', 'cards' => $cards]]]);

        $this->assertStringContainsString('<div class="pf-cards pf-cards--columns-3"><ul class="pf-cards__list">', $plain);
        $this->assertStringNotContainsString('pf-cards--logo', $plain);
        $this->assertStringNotContainsString('pf-cards__rich', $plain);
        $this->assertSame($plain, $cover);
        $this->assertSame($plain, $unknown, 'an unknown style reads as cover');
    }

    public function test_the_logo_style_adds_its_class_and_keeps_the_card_link(): void
    {
        $id = $this->image('mark', ['en' => 'A mark']);
        $page = [['_uid' => 'c1', '_block' => 'cards', 'image_style' => 'logo', 'columns' => '4', 'cards' => [
            ['_uid' => 'k1', '_block' => 'card', 'title' => 'Partner', 'image' => $id, 'link' => ['kind' => 'url', 'target' => '/partner']],
            ['_uid' => 'k2', '_block' => 'card', 'title' => 'Other', 'image' => $id],
        ]]];

        $html = $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}{{ assets() }}', ['page' => $page]);
        [$html, $head] = explode('<!--head-->', $html);

        $this->assertStringContainsString('<div class="pf-cards pf-cards--columns-4 pf-cards--logo">', $html);
        $this->assertSame(1, substr_count($html, '<a '), 'the card with a link is linked (one link over the whole card), the other is not');
        $this->assertSame(2, substr_count($html, 'class="pf-cards__media"'));
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__) . '/src/Cards/Cards.css'));
        $this->assertMatchesRegularExpression('/\.pf-cards--logo \.pf-cards__media img\s*\{[^}]*object-fit:\s*contain/', $css);
        $this->assertStringContainsString('--pf-cards-logo-height', $head);
    }

    public function test_a_rich_body_follows_the_text_and_is_printed_cleaned(): void
    {
        $page = [['_uid' => 'c1', '_block' => 'cards', 'cards' => [
            ['_uid' => 'k1', '_block' => 'card', 'title' => 'Both', 'text' => 'Intro.', 'body' => ['en' => '<p>Rich <strong>text</strong></p><ul><li>One</li></ul>', 'de' => '<p>Reich</p>']],
            ['_uid' => 'k2', '_block' => 'card', 'title' => 'Body only', 'body' => '<p>Only this.</p>'],
        ]]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('<p class="pf-cards__text">Intro.</p><div class="pf-cards__rich"><p>Rich <strong>text</strong></p><ul><li>One</li></ul></div></div></li>', $html);
        $this->assertStringContainsString('<h2 class="pf-cards__title">Body only</h2><div class="pf-cards__rich"><p>Only this.</p></div></div></li>', $html);
        $this->assertStringNotContainsString('<p class="pf-cards__text"></p>', $html);
        $this->assertStringContainsString('<div class="pf-cards__rich"><p>Reich</p></div>', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'));
    }

    public function test_links_in_a_rich_body_sit_above_the_cards_stretched_link(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__) . '/src/Cards/Cards.css'));

        $this->assertMatchesRegularExpression('/\.pf-cards__rich a\s*\{[^}]*position:\s*relative[^}]*z-index:\s*1/', $css, 'a body link stays clickable on a linked card');
        $this->assertMatchesRegularExpression('/\.pf-cards__rich a:focus-visible\s*\{[^}]*outline:/', $css, 'and shows its own focus ring');
    }

    public function test_a_card_with_neither_text_nor_body_prints_no_empty_paragraph_or_body(): void
    {
        $page = [['_uid' => 'c1', '_block' => 'cards', 'cards' => [
            ['_uid' => 'k1', '_block' => 'card', 'title' => 'Bare', 'text' => '  ', 'body' => '<p> </p>'],
            ['_uid' => 'k2', '_block' => 'card', 'title' => 'Bare too'],
        ]]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringNotContainsString('<p', $html);
        $this->assertStringNotContainsString('pf-cards__rich', $html);
        $this->assertSame(2, substr_count($html, '<div class="pf-cards__body"><h3 class="pf-cards__title">') + substr_count($html, '<div class="pf-cards__body"><h2 class="pf-cards__title">'));
    }

    public function test_record_card_shows_the_records_title(): void
    {
        $this->post('p1', ['en' => 'Harbour walk', 'de' => 'Hafenrundgang']);
        $this->publisher()->publish($this->stored('p1'), null);
        $page = [self::cards([
            self::recordCard('k1', 'p1'),
            // An own title wins over the record's.
            self::recordCard('k2', 'p1', ['en' => 'Walk with us']),
        ])];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);
        $this->assertStringContainsString('<li class="pf-cards__card"><div class="pf-cards__body"><h2 class="pf-cards__title"><a class="pf-cards__link" href="/posts/p1">Harbour walk</a></h2></div></li>', $html);
        $this->assertStringContainsString('<a class="pf-cards__link" href="/posts/p1">Walk with us</a>', $html);
        $this->assertStringContainsString('>Hafenrundgang</a>', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'), 'the title in the page\'s language');
    }

    public function test_record_card_without_title_follows_the_records_state(): void
    {
        // p1: published, then changed in its working copy; p2: never published; p3: deleted.
        $this->post('p1', ['en' => 'Harbour walk']);
        $this->publisher()->publish($this->stored('p1'), null);
        $this->post('p1', ['en' => 'Harbour walk (draft)']);
        $this->post('p2', ['en' => 'Draft only']);
        $this->post('p3', ['en' => 'Gone soon']);
        $this->publisher()->publish($this->stored('p3'), null);
        $this->app()->container()->get(RecordDeleter::class)->delete('post', ['p3']);
        $page = [self::cards([
            self::recordCard('k1', 'p1'),
            self::recordCard('k2', 'p2'),
            self::recordCard('k3', 'p3'),
            // With an own title a card shows also when its record is not there: without a link.
            self::recordCard('k4', 'p2', 'Coming up'),
        ])];

        $site = $this->render('site.twig', '{{ blocks(page) }}', ['page' => $page]);
        $this->assertStringContainsString('<a class="pf-cards__link" href="/posts/p1">Harbour walk</a>', $site, 'the site: the published title');
        $this->assertStringNotContainsString('(draft)', $site);
        $this->assertStringNotContainsString('Draft only', $site, 'the site: no card for an unpublished record');
        $this->assertStringNotContainsString('Gone soon', $site, 'nor for a deleted one');
        $this->assertStringNotContainsString('/posts/p2', $site);
        $this->assertStringNotContainsString('/posts/p3', $site);
        $this->assertStringContainsString('<li class="pf-cards__card"><div class="pf-cards__body"><h2 class="pf-cards__title">Coming up</h2></div></li>', $site, 'no empty or broken link');
        $this->assertSame(2, substr_count($site, '<li '));
        $this->assertSame(1, substr_count($site, '<a '));

        $preview = $this->renderPreview('preview.twig', '{{ blocks(page, true) }}', ['page' => $page]);
        $this->assertStringContainsString('<a class="pf-cards__link" href="/posts/p1">Harbour walk (draft)</a>', $preview, 'the preview: the working copy\'s title');
        $this->assertStringContainsString('<a class="pf-cards__link" href="/posts/p2">Draft only</a>', $preview);
        $this->assertStringContainsString('<a class="pf-cards__link" href="/posts/p2">Coming up</a>', $preview);
        $this->assertStringNotContainsString('Gone soon', $preview, 'deleted: not in the preview either');
        $this->assertSame(3, substr_count($preview, '<li '));
    }

    public function test_a_records_title_is_trimmed_of_every_blank_character(): void
    {
        $this->post('p1', ['en' => "\u{00A0}\u{200B} Harbour walk\u{2060}\u{00A0}"]);
        $this->publisher()->publish($this->stored('p1'), null);

        $html = $this->render('site.twig', '{{ blocks(page) }}', ['page' => [self::cards([self::recordCard('k1', 'p1')])]]);

        $this->assertStringContainsString('<a class="pf-cards__link" href="/posts/p1">Harbour walk</a>', $html, 'no-break and zero-width characters trimmed as Blank counts them');
    }

    public function test_record_card_without_an_address_on_this_page_is_not_shown(): void
    {
        // p1 is written in English only: on a German page it has no address, though its title falls back.
        $this->post('p1', ['en' => 'Harbour walk']);
        $this->publisher()->publish($this->stored('p1'), null);
        $page = [self::cards([self::recordCard('k1', 'p1'), self::recordCard('k2', 'p1', ['en' => 'Walk', 'de' => 'Rundgang'])])];

        $this->assertStringContainsString('<a class="pf-cards__link" href="/posts/p1">Harbour walk</a>', $this->render('en.twig', '{{ blocks(page) }}', ['page' => $page]));
        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringNotContainsString('Harbour walk', $de, 'a title from the record needs the record\'s address on this page: no card linking nowhere');
        $this->assertStringContainsString('<li class="pf-cards__card"><div class="pf-cards__body"><h2 class="pf-cards__title">Rundgang</h2></div></li>', $de, 'an own title shows, without a link');
        $this->assertSame(1, substr_count($de, '<li '));
    }

    public function test_without_record_titles_a_record_card_needs_its_own_title(): void
    {
        // The site's RecordAddresses answers addresses only (no RecordTitles).
        $this->switchOn('true', [BlocksServiceProvider::class, FieldsServiceProvider::class, MediaServiceProvider::class, PublishingServiceProvider::class, BlockLibraryServiceProvider::class]);
        $this->post('p1', ['en' => 'Harbour walk']);
        $this->publisher()->publish($this->stored('p1'), null);
        $page = [self::cards([self::recordCard('k1', 'p1'), self::recordCard('k2', 'p1', 'Own title')])];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringNotContainsString('Harbour walk', $html);
        $this->assertStringContainsString('<li class="pf-cards__card"><div class="pf-cards__body"><h2 class="pf-cards__title">Own title</h2></div></li>', $html, 'nothing bound: a record link has no href');
        $this->assertSame(1, substr_count($html, '<li '));
    }

    public function test_card_without_title_or_page_is_refused(): void
    {
        $this->post('p1', ['en' => 'Harbour walk']);
        $this->publisher()->publish($this->stored('p1'), null);
        $this->post('p2', ['en' => 'Draft only']); // never published: an address and a title in its working copy only

        $refused = [
            ['_uid' => 'a1a1a1a1a1a1a1a1', '_block' => 'card', 'text' => 'No title, no link'],
            ['_uid' => 'a2a2a2a2a2a2a2a2', '_block' => 'card', 'title' => ['en' => " \u{00A0}", 'de' => 'Nur Deutsch'], 'link' => ['kind' => 'url', 'target' => '/x']],
            self::recordCard('a4a4a4a4a4a4a4a4', 'gone'),
        ];
        $kept = [
            self::recordCard('a5a5a5a5a5a5a5a5', 'p1'),
            ['_uid' => 'a6a6a6a6a6a6a6a6', '_block' => 'card', 'title' => 'Own title'],
            self::recordCard('a7a7a7a7a7a7a7a7', 'p2', 'Own title too'),
            // Judged by the working copy, whatever the write reads (0.96): the site leaves it out until p2 is published.
            self::recordCard('a3a3a3a3a3a3a3a3', 'p2'),
        ];
        $expected = static fn (string $text): array => [
            'sections.c1c1c1c1c1c1c1c1.cards.a1a1a1a1a1a1a1a1.title' => [$text],
            'sections.c1c1c1c1c1c1c1c1.cards.a2a2a2a2a2a2a2a2.title' => [$text],
            'sections.c1c1c1c1c1c1c1c1.cards.a4a4a4a4a4a4a4a4.title' => [$text],
        ];

        $this->assertSame($expected('A card needs a title, or a link to a page whose title it shows.'), $this->landingErrors('l1', [...$refused, ...$kept], 'en'));
        $this->assertSame($expected('Eine Karte braucht einen Titel oder einen Link auf eine Seite, deren Titel sie zeigt.'), $this->landingErrors('l1', [...$refused, ...$kept], 'de'), 'in the language of the write');
        $this->assertSame($expected('A card needs a title, or a link to a page whose title it shows.'), $this->landingErrors('l1', [...$refused, ...$kept], 'en', true), 'the same verdict in a write that reads working copies');
        $this->assertNull($this->app()->container()->get(DataManager::class)->findType('landing', 'l1'));

        $this->assertSame([], $this->landingErrors('l2', $kept, 'en'), 'a title of its own, or a link to a record whose title it shows');
        $this->assertNotNull($this->app()->container()->get(DataManager::class)->findType('landing', 'l2'));
        $this->assertStringNotContainsString('Draft only', $this->render('site.twig', '{{ blocks(page) }}', ['page' => [self::cards([self::recordCard('a3a3a3a3a3a3a3a3', 'p2')])]]), 'the site: no card for the draft');
    }

    public function test_card_linking_a_record_without_a_page_is_refused(): void
    {
        // A snippet has a title but no pages; p1 is written in German only: no page in the default language.
        $this->writeModel('snippet', ['label' => 'Snippets', 'publishing' => true, 'fields' => ['title' => ['type' => 'string', 'validate' => ['required']]]]);
        $this->writeModel('post', ['label' => 'Posts', 'publishing' => true, 'fields' => ['title' => ['type' => 'string', 'translatable' => true]]]);
        $data = $this->app()->container()->get(DataManager::class);
        $snippet = $data->getTypeRegistry()?->get('snippet');
        $this->assertNotNull($snippet);
        $data->saveType($this->app()->container()->get(RecordInput::class)->create($snippet, ['uuid' => 's1', 'title' => 'Opening hours']));
        $this->publisher()->publish($data->findType('snippet', 's1') ?? throw new \RuntimeException('s1'), null);
        $this->post('p1', ['de' => 'Hafenrundgang']);
        $this->publisher()->publish($this->stored('p1'), null);
        $snippetCard = ['_uid' => 'a1a1a1a1a1a1a1a1', '_block' => 'card', 'link' => ['kind' => 'record', 'target' => ['type' => 'snippet', 'id' => 's1']]];
        $germanOnly = ['_uid' => 'a2a2a2a2a2a2a2a2', '_block' => 'card', 'link' => ['kind' => 'record', 'target' => ['type' => 'post', 'id' => 'p1']]];

        $this->assertSame([
            'sections.c1c1c1c1c1c1c1c1.cards.a1a1a1a1a1a1a1a1.title' => ['A card needs a title, or a link to a page whose title it shows.'],
            'sections.c1c1c1c1c1c1c1c1.cards.a2a2a2a2a2a2a2a2.title' => ['A card needs a title, or a link to a page whose title it shows.'],
        ], $this->landingErrors('l1', [$snippetCard, $germanOnly], 'en'), 'a record with a title but no page in the default language: the page would not show the card');
        $this->assertStringNotContainsString('<li', $this->render('page.twig', '{{ blocks(page) }}', ['page' => [self::cards([$snippetCard, $germanOnly])]]), 'as the page shows neither');
    }

    public function test_without_record_titles_a_card_linking_a_record_is_kept(): void
    {
        // The site's RecordAddresses answers addresses only (no RecordTitles): any record link may be a page.
        $this->switchOn('true', [BlocksServiceProvider::class, FieldsServiceProvider::class, MediaServiceProvider::class, PublishingServiceProvider::class, BlockLibraryServiceProvider::class]);

        $this->assertSame([], $this->landingErrors('l1', [self::recordCard('a1a1a1a1a1a1a1a1', 'gone')], 'en'));
        $this->assertSame(
            ['sections.c1c1c1c1c1c1c1c1.cards.a2a2a2a2a2a2a2a2.title' => ['A card needs a title, or a link to a page whose title it shows.']],
            $this->landingErrors('l2', [['_uid' => 'a2a2a2a2a2a2a2a2', '_block' => 'card', 'link' => ['kind' => 'url', 'target' => '/x']]], 'en'),
        );
    }

    /**
     * The errors of saving landing $id with one cards block (uid c1c1…) of $cards, written as a console
     * command writes (reading published copies, or working copies as an admin request reads), in
     * $locale; [] when it saved.
     *
     * @param list<array<string, mixed>> $cards
     * @return array<string, list<string>>
     */
    private function landingErrors(string $id, array $cards, string $locale, bool $workingCopies = false): array
    {
        $data = $this->app()->container()->get(DataManager::class);
        $type = $data->getTypeRegistry()?->get('landing');
        $this->assertNotNull($type);
        $record = $this->app()->container()->get(RecordInput::class)->create($type, ['uuid' => $id, 'sections' => [['_uid' => 'c1c1c1c1c1c1c1c1'] + self::cards($cards)]]);
        try {
            $ctx = RenderContext::console($this->app()->site(), new SystemClock())->in($locale);
            Contexts::run($workingCopies ? $ctx->workingCopies() : $ctx, static fn () => $data->saveType($record));
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return [];
    }

    /** @param array<string, string> $title */
    private function post(string $id, array $title): void
    {
        $data = $this->app()->container()->get(DataManager::class);
        $type = $data->getTypeRegistry()?->get('post');
        $this->assertNotNull($type);
        $input = $this->app()->container()->get(RecordInput::class);
        $existing = $data->findType('post', $id);
        $data->saveType($existing !== null ? $input->update($existing, ['title' => $title]) : $input->create($type, ['uuid' => $id, 'title' => $title]));
    }

    private function stored(string $id): \Preflow\Data\DynamicRecord
    {
        return $this->app()->container()->get(DataManager::class)->findType('post', $id) ?? throw new \RuntimeException('missing post ' . $id);
    }

    private function publisher(): Publisher
    {
        return $this->app()->container()->get(Publisher::class);
    }

    /**
     * A cards block without a title holding $cards.
     *
     * @param list<array<string, mixed>> $cards
     * @return array<string, mixed>
     */
    private static function cards(array $cards): array
    {
        return ['_uid' => 'c1', '_block' => 'cards', 'cards' => $cards];
    }

    /**
     * A card linking to post $id, with $title of its own (none: '').
     *
     * @param array<string, string>|string $title
     * @return array<string, mixed>
     */
    private static function recordCard(string $uid, string $id, array|string $title = ''): array
    {
        return ['_uid' => $uid, '_block' => 'card', 'title' => $title, 'link' => ['kind' => 'record', 'target' => ['type' => 'post', 'id' => $id]]];
    }

    public function test_titles_of_invisible_spaces_are_no_titles(): void
    {
        $page = [['_uid' => 'c1', '_block' => 'cards', 'title' => "\u{00A0}", 'cards' => [
            ['_uid' => 'k1', '_block' => 'card', 'title' => 'One'],
            ['_uid' => 'k2', '_block' => 'card', 'title' => " \u{00A0}\u{200B}", 'text' => 'Orphan text'],
        ]]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringNotContainsString('pf-cards__heading', $html, 'no empty heading over the cards');
        $this->assertStringContainsString('<ul class="pf-cards__list"><li class="pf-cards__card"><div class="pf-cards__body"><h2 class="pf-cards__title">One</h2></div></li></ul>', $html, 'the cards are the headings; a card without a visible title is left out');
        $this->assertStringNotContainsString('Orphan', $html);
    }
}
