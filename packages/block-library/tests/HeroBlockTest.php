<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\Describe\ContentDescription;

/** The hero block, switched on in a site without Folio (Twig): a title, a text, a button and an image beside them. */
final class HeroBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields_labels_and_group(): void
    {
        $hero = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['hero']), true);

        $this->assertSame(['block-library.hero.label', 'block-library.groups.content', 'block-library.hero.description', 'hero'], [$hero['label'], $hero['group'], $hero['description'], $hero['icon']]);
        $this->assertSame(['title', 'text', 'image', 'button'], array_keys($hero['fields']));
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['translatable'], $field['required']];
        $this->assertSame([
            'title' => ['string', 'block-library.hero.fields.title.label', true, true],
            'text' => ['text', 'block-library.hero.fields.text.label', true, false],
            'image' => ['asset', 'block-library.hero.fields.image.label', false, false],
            'button' => ['link', 'block-library.hero.fields.button.label', false, false],
        ], array_map($shape, $hero['fields']));
    }

    public function test_renders_title_text_button_and_image(): void
    {
        $id = $this->image('harbour', ['en' => 'The harbour at dawn', 'de' => 'Der Hafen am Morgen']);
        $page = [['_uid' => 'h1', '_block' => 'hero',
            'title' => ['en' => 'Welcome <home>', 'de' => 'Willkommen'],
            'text' => ['en' => "Fresh fish.\nEvery day.\n\nOpen from six.", 'de' => 'Frischer Fisch.'],
            'image' => $id,
            'button' => ['kind' => 'url', 'target' => '/visit', 'label' => ['en' => 'Plan a visit', 'de' => 'Besuch planen'], 'new_tab' => true],
        ]];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]);

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Hero-[0-9a-f]+-h1"><div class="pf-hero"><div class="pf-hero__body"><div class="pf-hero__intro">'
            . '<h2 class="pf-hero__title">Welcome &lt;home&gt;</h2>'
            . "<p class=\"pf-hero__text\">Fresh fish.\nEvery day.</p><p class=\"pf-hero__text\">Open from six.</p></div>"
            . '<p class="pf-hero__action"><a class="pf-hero__button" href="/visit" target="_blank" rel="noopener noreferrer">Plan a visit</a></p></div>'
            . '<div class="pf-hero__media">(<picture>.*</picture>|<img [^>]*>)</div></div>\s*</div></main>$#s',
            $html,
            'the text first, the image after it (the CSS puts it beside the text, or above it when narrow)',
        );
        $this->assertStringContainsString('alt="The harbour at dawn"', $html);

        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('<h2 class="pf-hero__title">Willkommen</h2><p class="pf-hero__text">Frischer Fisch.</p></div>', $de);
        $this->assertStringContainsString('>Besuch planen</a>', $de);
        $this->assertStringContainsString('alt="Der Hafen am Morgen"', $de);
    }

    public function test_title_alone_leaves_text_button_and_image_out(): void
    {
        $page = [
            ['_uid' => 'h1', '_block' => 'hero', 'title' => 'Just a title', 'text' => " \n ", 'image' => 'gone'],
            // A button that links nowhere (a javascript: address, a link without its label) is left out.
            ['_uid' => 'h2', '_block' => 'hero', 'title' => 'Two', 'button' => ['kind' => 'url', 'target' => 'javascript:alert(1)', 'label' => 'Click']],
            ['_uid' => 'h3', '_block' => 'hero', 'title' => 'Three', 'button' => ['kind' => 'url', 'target' => '/x']],
            // A label that is blank, or only in a language outside the page's (fr on an en page), names no link.
            ['_uid' => 'h5', '_block' => 'hero', 'title' => 'Five', 'button' => ['kind' => 'url', 'target' => '/x', 'label' => '']],
            ['_uid' => 'h6', '_block' => 'hero', 'title' => 'Six', 'button' => ['kind' => 'url', 'target' => '/x', 'label' => ['en' => ' ', 'de' => '']]],
            ['_uid' => 'h7', '_block' => 'hero', 'title' => 'Seven', 'button' => ['kind' => 'url', 'target' => '/x', 'label' => []]],
            ['_uid' => 'h8', '_block' => 'hero', 'title' => 'Eight', 'button' => ['kind' => 'url', 'target' => '/x', 'label' => ['fr' => 'Visiter']]],
            // No title (a required field an import left empty): nothing renders, not an empty heading.
            ['_uid' => 'h4', '_block' => 'hero', 'title' => ' ', 'text' => 'Orphan'],
        ];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}', ['page' => $page]));

        $this->assertStringContainsString('<div class="pf-hero"><div class="pf-hero__body"><div class="pf-hero__intro"><h2 class="pf-hero__title">Just a title</h2></div></div></div>', $html);
        $this->assertStringContainsString('<h2 class="pf-hero__title">Two</h2></div></div></div>', $html);
        $this->assertStringContainsString('<h2 class="pf-hero__title">Three</h2></div></div></div>', $html);
        foreach (['Five', 'Six', 'Seven', 'Eight'] as $title) {
            $this->assertStringContainsString('<h2 class="pf-hero__title">' . $title . '</h2></div></div></div>', $html, $title . ': no button without a name');
        }
        $this->assertStringNotContainsString('Visiter', $html);
        $this->assertStringNotContainsString('pf-hero__media', $html);
        $this->assertStringNotContainsString('pf-hero__action', $html);
        $this->assertStringNotContainsString('javascript', $html);
        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertSame(1, substr_count($head, 'The hero block (preflow/block-library)'), 'the CSS once for eight heroes');
    }
}
