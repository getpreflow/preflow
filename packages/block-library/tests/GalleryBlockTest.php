<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Preflow\Blocks\Describe\ContentDescription;
use Preflow\Media\ImageTag;
use Preflow\Media\MediaLibrary;

/**
 * The gallery block, switched on in a site without Folio (Twig): a list of images from the media
 * library, each linked to its file, in two to four columns; with the lightbox on, Gallery.js (the
 * library's only script) once per page with the page's CSP nonce, and the lightbox's words from
 * the lang files.
 */
final class GalleryBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields_labels_and_group(): void
    {
        $gallery = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['gallery']), true);

        $this->assertSame(['block-library.gallery.label', 'block-library.groups.media', 'block-library.gallery.description', 'gallery'], [$gallery['label'], $gallery['group'], $gallery['description'], $gallery['icon']]);
        $this->assertSame(['images', 'columns', 'lightbox'], array_keys($gallery['fields']));
        $images = $gallery['fields']['images'];
        $this->assertSame(['asset', 'block-library.gallery.fields.images.label', true, true], [$images['type'], $images['label'], $images['required'], $images['list']], 'a required list of asset ids');
        $this->assertSame([
            'options' => ['2' => 'block-library.gallery.options.columns.2', '3' => 'block-library.gallery.options.columns.3', '4' => 'block-library.gallery.options.columns.4'],
            'default' => '3',
        ], $gallery['fields']['columns']['config']);
        $this->assertSame(['boolean', 'block-library.gallery.fields.lightbox.help'], [$gallery['fields']['lightbox']['type'], $gallery['fields']['lightbox']['help']]);
    }

    public function test_links_each_image_to_its_file_in_columns_without_a_script(): void
    {
        $a = $this->image('sea', ['en' => 'The sea', 'de' => 'Das Meer']);
        $b = $this->image('hill', ['en' => 'A hill']);
        $library = $this->app()->container()->get(MediaLibrary::class);
        $page = [['_uid' => 'g1', '_block' => 'gallery', 'images' => [$a, 'gone', $b], 'columns' => '4']];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>{{ assets() }}', ['page' => $page]);

        $url = static fn (string $id): string => preg_quote('/media/' . (string) $library->find($id)?->path, '#');
        $this->assertMatchesRegularExpression(
            '#^<main><div id="Gallery-[0-9a-f]+-g1"><div class="pf-gallery pf-gallery--columns-4"><ul class="pf-gallery__list">'
            . '<li class="pf-gallery__item"><a class="pf-gallery__link" href="' . $url($a) . '">(<picture>.*?</picture>|<img [^>]*>)</a></li>'
            . '<li class="pf-gallery__item"><a class="pf-gallery__link" href="' . $url($b) . '">(<picture>.*?</picture>|<img [^>]*>)</a></li>'
            . '</ul></div>\s*</div></main>$#s',
            $html,
            'each image a link to its file (it works without a script); an image no longer in the library is left out',
        );
        $this->assertStringContainsString('alt="The sea"', $html);
        $this->assertStringContainsString('alt="A hill"', $html);
        $this->assertStringNotContainsString('data-pf-gallery', $html, 'no lightbox hooks without the lightbox');
        $this->assertStringNotContainsString('function preflowGallery(', $html, 'no script without the lightbox');
        $this->assertStringContainsString('alt="Das Meer"', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'));
    }

    public function test_an_image_without_alt_text_names_its_link_by_its_place(): void
    {
        $a = $this->image('sea', ['en' => 'The sea']);
        $bare = $this->image('bare');
        $page = [['_uid' => 'g1', '_block' => 'gallery', 'images' => [$a, $bare]]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);
        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');

        $this->assertMatchesRegularExpression('#<a class="pf-gallery__link" href="[^"]+">(<picture>|<img )[^§]*?alt="The sea"#', $html, 'an image with alt text: the alt names the link');
        $this->assertSame(1, substr_count($html, 'aria-label='));
        $this->assertMatchesRegularExpression('#<a class="pf-gallery__link" href="[^"]+" aria-label="Image 2 of 2">#', $html, 'without alt text: its place, from the lang file');
        $this->assertMatchesRegularExpression('#<a class="pf-gallery__link" href="[^"]+" aria-label="Bild 2 von 2">#', $de);
        $this->assertSame(1, substr_count($de, 'aria-label='), 'the sea has its English alt text in German too (the default language\'s)');
    }

    public function test_unknown_columns_render_the_default_and_no_images_render_nothing(): void
    {
        $a = $this->image('sea');
        $page = [
            ['_uid' => 'g1', '_block' => 'gallery', 'images' => [$a]],
            ['_uid' => 'g2', '_block' => 'gallery', 'images' => [$a], 'columns' => '7" onclick="x'],
            ['_uid' => 'g3', '_block' => 'gallery', 'images' => ['gone'], 'lightbox' => true],
            ['_uid' => 'g4', '_block' => 'gallery', 'images' => null],
        ];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}{{ assets() }}', ['page' => $page]));

        $this->assertSame(2, substr_count($html, '<div class="pf-gallery pf-gallery--columns-3">'));
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertMatchesRegularExpression('#<div id="Gallery-[0-9a-f]+-g3">\s*</div>#', $html, 'no empty list');
        $this->assertStringNotContainsString('function preflowGallery(', $head, 'a lightbox without images needs no script');
        $this->assertSame(1, substr_count($head, 'The gallery block (preflow/block-library)'), 'the CSS once for four galleries');
    }

    public function test_lightbox_adds_its_words_and_the_script_once_with_the_nonce(): void
    {
        $a = $this->image('sea');
        $b = $this->image('hill');
        $page = [
            ['_uid' => 'g1', '_block' => 'gallery', 'images' => [$a, $b], 'columns' => '2', 'lightbox' => true],
            ['_uid' => 'g2', '_block' => 'gallery', 'images' => [$b], 'lightbox' => true],
            ['_uid' => 'g3', '_block' => 'gallery', 'images' => [$a]],
        ];

        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}{{ assets() }}', ['page' => $page], 'de');

        $this->assertSame(2, substr_count(
            $html,
            ' data-pf-gallery data-pf-gallery-label="Bildansicht" data-pf-gallery-close="Schließen" data-pf-gallery-previous="Vorheriges Bild" data-pf-gallery-next="Nächstes Bild" data-pf-gallery-position="Bild :n von :count"><ul class="pf-gallery__list">',
        ), 'the lightbox\'s words in the page\'s language, for the script to label its buttons with');
        $this->assertStringContainsString('<div class="pf-gallery pf-gallery--columns-3"><ul', $html, 'a gallery without the lightbox keeps plain links');
        // The page's nonce, as its style element carries it.
        $this->assertSame(1, preg_match('#<style nonce="([^"]+)">#', $html, $style));
        $nonce = $style[1];
        $this->assertSame(1, substr_count($html, 'function preflowGallery('), 'the script once for two galleries with the lightbox');
        $at = (int) strpos($html, 'function preflowGallery(');
        $opened = (int) strrpos(substr($html, 0, $at), '<script');
        $this->assertStringStartsWith('<script nonce="' . $nonce . '">', substr($html, $opened), 'inline, in a script element with the page\'s CSP nonce');
        $this->assertStringNotContainsString('</script>', substr($html, $opened, $at - $opened));
        $this->assertStringNotContainsString('Bildansicht', (string) file_get_contents(dirname(__DIR__) . '/src/Gallery/Gallery.js'), 'no words in the script');
    }

    /**
     * The dialog centres itself: a site's reset (`* { margin: 0 }`, common) removes the browser's
     * `margin: auto` on a modal dialog, which then sticks to the top left corner.
     */
    public function test_lightbox_dialog_is_centred_whatever_the_sites_reset(): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__) . '/src/Gallery/Gallery.css'));
        $this->assertSame(1, preg_match('/\.pf-gallery__dialog\s*\{([^}]*)\}/', $css, $rule));
        $this->assertMatchesRegularExpression('/(^|;|\{)\s*margin:\s*auto;/', $rule[1]);
    }

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['Twig' => ['twig'], 'Blade' => ['blade']];
    }

    #[DataProvider('engines')]
    public function test_large_is_the_widest_variant(string $engine): void
    {
        $big = $this->image('big', ['en' => 'Big'], 2400, 1600);
        $small = $this->image('small', ['en' => 'Small']);
        $library = $this->app()->container()->get(MediaLibrary::class);
        $sizes = fn (string $id): array => $this->app()->container()->get(ImageTag::class)->sizes($library->find($id) ?? throw new \RuntimeException($id));
        $this->assertGreaterThan(1, count($sizes($big)), 'the media package made variants of the big image');
        $page = [['_uid' => 'g1', '_block' => 'gallery', 'images' => [$big, $small], 'lightbox' => true]];

        $html = $this->renderWith($engine, $page);

        $widest = static fn (array $sizes): string => (string) $sizes[max(array_keys($sizes))];
        $link = static fn (string $id, string $large): string => '<a class="pf-gallery__link" href="' . $library->url($library->find($id) ?? throw new \RuntimeException($id)) . '" data-pf-gallery-large="' . $large . '">';
        $this->assertStringEndsWith('-1600.webp', $widest($sizes($big)));
        $this->assertStringContainsString($link($big, $widest($sizes($big))), $html, 'the widest variant for the lightbox; the link keeps the file (without a script)');
        $this->assertStringContainsString($link($small, $widest($sizes($small))), $html);
    }

    #[DataProvider('engines')]
    public function test_large_falls_back_to_the_file(string $engine): void
    {
        // Above max_pixels an image is kept but gets no variants.
        $this->write('config/media.php', "<?php\nreturn ['max_pixels' => 100000];\n");
        $id = $this->image('wide', [], 640, 480);
        $library = $this->app()->container()->get(MediaLibrary::class);
        $asset = $library->find($id);
        $this->assertNotNull($asset);
        $this->assertSame([], $this->app()->container()->get(ImageTag::class)->sizes($asset), 'no variants');
        $page = [['_uid' => 'g1', '_block' => 'gallery', 'images' => [$id], 'lightbox' => true]];

        $html = $this->renderWith($engine, $page);

        $url = $library->url($asset);
        $this->assertStringContainsString('<a class="pf-gallery__link" href="' . $url . '" data-pf-gallery-large="' . $url . '" aria-label="Image 1 of 1">', $html);
    }

    #[DataProvider('engines')]
    public function test_a_private_image_opens_its_file(string $engine): void
    {
        $file = $this->dir . '/secret.png';
        imagepng(imagecreatetruecolor(2400, 1600), $file);
        $library = $this->app()->container()->get(MediaLibrary::class);
        $asset = $library->importFile($file, 'secret.png', null, private: true);
        unlink($file);
        $id = $asset->id;
        $this->assertTrue($asset->private);
        $this->assertSame([], $this->app()->container()->get(ImageTag::class)->sizes($asset), 'a private image has no variants');
        $page = [['_uid' => 'g1', '_block' => 'gallery', 'images' => [$id], 'lightbox' => true]];

        $html = $this->renderWith($engine, $page);

        $url = $library->url($asset);
        $this->assertStringContainsString('<a class="pf-gallery__link" href="' . $url . '" data-pf-gallery-large="' . $url . '" aria-label="Image 1 of 1">', $html);
    }

    /** @return array<string, array{string, string}> */
    public static function columnSizes(): array
    {
        return [
            // Gallery.css: 0.75rem between columns, a column at least 8rem wide.
            '2 columns' => ['2', '(min-width: 16.75rem) calc((100vw - 0.75rem) / 2), 100vw'],
            '3 columns' => ['3', '(min-width: 25.5rem) calc((100vw - 1.5rem) / 3), 100vw'],
            '4 columns' => ['4', '(min-width: 34.25rem) calc((100vw - 2.25rem) / 4), 100vw'],
        ];
    }

    #[DataProvider('columnSizes')]
    public function test_sizes_follow_the_columns_and_their_gaps(string $columns, string $sizes): void
    {
        $page = [['_uid' => 'g1', '_block' => 'gallery', 'images' => [$this->image('sea', [], 2400, 1600)], 'columns' => $columns]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringContainsString('sizes="' . $sizes . '"', $html);
    }

    /**
     * $page rendered as a visitor's page with $engine.
     *
     * @param list<array<string, mixed>> $page
     */
    private function renderWith(string $engine, array $page): string
    {
        if ($engine === 'blade') {
            $this->useEngine('blade');

            return $this->render('page.blade.php', '@blocks($page)', ['page' => $page]);
        }

        return $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);
    }

    public function test_an_alt_text_of_invisible_spaces_does_not_name_the_link(): void
    {
        $blank = $this->image('blank', ['en' => "\u{00A0}"]);
        $page = [['_uid' => 'g1', '_block' => 'gallery', 'images' => [$blank]]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertMatchesRegularExpression('#<a class="pf-gallery__link" href="[^"]+" aria-label="Image 1 of 1">#', $html, 'the link is named by its place, not left with a blank name');
    }
}
