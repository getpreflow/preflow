<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\Describe\ContentDescription;

/** The text block, switched on in a site without Folio (Twig): what an API learns about it, what it renders. */
final class TextBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_field_label_and_group(): void
    {
        $this->assertSame([
            'label' => 'block-library.text.label',
            'group' => 'block-library.groups.content',
            'description' => 'block-library.text.description',
            'icon' => 'text',
            'family' => null,
            'renders' => true,
            'nested' => false,
            'fields' => [
                'text' => [
                    'type' => 'richtext',
                    'label' => 'block-library.text.fields.text.label',
                    'help' => null,
                    'translatable' => true,
                    'required' => true,
                    'list' => false,
                    'config' => [],
                    'value' => 'rich_text',
                ],
            ],
        ], json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['text']), true));
    }

    public function test_renders_the_cleaned_rich_text_in_the_page_language(): void
    {
        $page = [['_uid' => 't1', '_block' => 'text', 'text' => [
            'en' => '<h2>Opening hours</h2><p>Open <strong>daily</strong>.<script>alert(1)</script></p>',
            'de' => '<p>Täglich offen.</p>',
        ]]];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]);

        $this->assertMatchesRegularExpression('#^<main><div id="Text-[0-9a-f]+-t1"><div class="pf-text"><h2>Opening hours</h2><p>Open <strong>daily</strong>.</p></div>\s*</div></main>$#', $html, 'cleaned as every rich text: no script');
        $this->assertStringContainsString('<div class="pf-text"><p>Täglich offen.</p></div>', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'));
    }

    public function test_blank_rich_text_renders_nothing(): void
    {
        foreach (['<p></p>', '<p><br></p>', '<p>&nbsp;</p>'] as $blank) {
            $page = [['_uid' => 't1', '_block' => 'text', 'text' => $blank]];
            $html = $this->render('blank.twig', '<main>{{ blocks(page) }}</main>{{ head() }}', ['page' => $page]);
            $this->assertStringNotContainsString('class="pf-text"', $html, $blank);
            $this->assertStringNotContainsString('.pf-text {', $html, $blank . ': no style for nothing');
        }
    }

    public function test_css_is_added_once_for_two_blocks(): void
    {
        $page = [
            ['_uid' => 't1', '_block' => 'text', 'text' => '<p>One</p>'],
            ['_uid' => 't2', '_block' => 'text', 'text' => '<p>Two</p>'],
        ];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>{{ head() }}', ['page' => $page]);
        [$main, $assets] = explode('</main>', $html, 2);

        $this->assertSame(1, substr_count($assets, 'The text block (preflow/block-library)'), 'one style rule set for the page');
        $this->assertMatchesRegularExpression('#<style nonce="[^"]+">[^<]*\.pf-text \{#', $assets, 'in the page\'s style element with its nonce');
        $this->assertStringNotContainsString('style="', $main);
    }
}
