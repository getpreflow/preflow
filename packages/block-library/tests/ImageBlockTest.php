<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\Describe\ContentDescription;

/** The image block, switched on in a site without Folio (Twig): an image from the media library in a figure, with its caption and width. */
final class ImageBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields_labels_and_group(): void
    {
        $image = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['image']), true);

        $this->assertSame(['block-library.image.label', 'block-library.groups.media', 'block-library.image.description', 'image'], [$image['label'], $image['group'], $image['description'], $image['icon']]);
        $this->assertSame(['image', 'caption', 'width'], array_keys($image['fields']));
        $this->assertSame(['asset', 'block-library.image.fields.image.label', true, false, false], [$image['fields']['image']['type'], $image['fields']['image']['label'], $image['fields']['image']['required'], $image['fields']['image']['translatable'], $image['fields']['image']['list']]);
        $this->assertSame(['string', true, false], [$image['fields']['caption']['type'], $image['fields']['caption']['translatable'], $image['fields']['caption']['required']]);
        $this->assertSame([
            'options' => [
                'content' => 'block-library.image.options.width.content',
                'wide' => 'block-library.image.options.width.wide',
                'full' => 'block-library.image.options.width.full',
            ],
            'default' => 'content',
        ], $image['fields']['width']['config']);
        $this->assertSame('block-library.image.fields.width.help', $image['fields']['width']['help']);
    }

    public function test_renders_a_figure_with_the_library_alt_and_the_caption(): void
    {
        $id = $this->image('door', ['en' => 'A red door', 'de' => 'Eine rote Tür']);
        $page = [['_uid' => 'i1', '_block' => 'image', 'image' => $id, 'caption' => ['en' => 'The <b>old</b> door', 'de' => 'Die alte Tür'], 'width' => 'wide']];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]);

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Image-[0-9a-f]+-i1"><figure class="pf-image pf-image--wide">(<picture>.*</picture>|<img [^>]*>)'
            . '<figcaption class="pf-image__caption">The &lt;b&gt;old&lt;/b&gt; door</figcaption></figure>\s*</div></main>$#s',
            $html,
            'the image, then the caption escaped',
        );
        $this->assertStringContainsString('alt="A red door"', $html, 'the alt text from the media library');
        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('alt="Eine rote Tür"', $de);
        $this->assertStringContainsString('<figcaption class="pf-image__caption">Die alte Tür</figcaption>', $de);
    }

    public function test_without_caption_or_width_and_without_an_image(): void
    {
        $id = $this->image('door', ['en' => 'A red door']);
        $page = [
            ['_uid' => 'i1', '_block' => 'image', 'image' => $id, 'caption' => '  '],
            // A value a later release or an import could have stored: the default, never a class from it.
            ['_uid' => 'i2', '_block' => 'image', 'image' => $id, 'width' => 'huge" onclick="x'],
            ['_uid' => 'i3', '_block' => 'image', 'image' => $id, 'width' => 'full'],
            // The asset is gone (deleted, or never there): nothing renders, not an empty figure.
            ['_uid' => 'i4', '_block' => 'image', 'image' => 'gone', 'caption' => 'Lost'],
            ['_uid' => 'i5', '_block' => 'image', 'image' => ''],
        ];

        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}', ['page' => $page]);

        $this->assertSame(2, substr_count($html, '<figure class="pf-image pf-image--content">'), 'an empty or unknown width is "content"');
        $this->assertSame(1, substr_count($html, '<figure class="pf-image pf-image--full">'));
        $this->assertStringNotContainsString('<figcaption', $html, 'no empty figcaption, and no figure for a lost image');
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('Lost', $html);
        $this->assertMatchesRegularExpression('#<div id="Image-[0-9a-f]+-i4">\s*</div>#', $html);
        $this->assertSame(1, substr_count($html, 'The image block (preflow/block-library)'), 'the CSS once for five images');
    }

    public function test_a_caption_of_invisible_spaces_shows_no_figcaption(): void
    {
        $id = $this->image('door', ['en' => 'A red door']);
        $page = [['_uid' => 'i1', '_block' => 'image', 'image' => $id, 'caption' => " \u{00A0}\u{200B} "]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('<figure class="pf-image pf-image--content">', $html);
        $this->assertStringNotContainsString('<figcaption', $html, 'no-break and zero-width spaces are blank too');
    }
}
