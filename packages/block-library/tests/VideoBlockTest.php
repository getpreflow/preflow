<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Preflow\Blocks\Describe\ContentDescription;

/**
 * The video block, switched on in a site without Folio (Twig): a video of YouTube or Vimeo drawn by
 * preflow/fields' embed_player() (the privacy player), so the page loads nothing from the video's
 * host before the visitor starts it; the caption in a <figcaption>, and as the player's name.
 */
final class VideoBlockTest extends BlockLibraryAppTestCase
{
    private const array YOUTUBE = ['provider' => 'youtube', 'id' => 'aqz-KE-bpKQ', 'url' => 'https://youtu.be/aqz-KE-bpKQ', 'poster' => null];
    private const array VIMEO = ['provider' => 'vimeo', 'id' => '76979871', 'url' => 'https://vimeo.com/76979871', 'poster' => null];

    /** The video hosts no attribute may load from before a click. */
    private const array HOSTS = ['youtube.com', 'youtube-nocookie.com', 'youtu.be', 'vimeo.com', 'player.vimeo.com', 'i.ytimg.com', 'vimeocdn.com'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields_labels_and_group(): void
    {
        $video = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['video']), true);

        $this->assertSame(['block-library.video.label', 'block-library.groups.media', 'block-library.video.description', 'video'], [$video['label'], $video['group'], $video['description'], $video['icon']]);
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['help'], $field['translatable'], $field['required']];
        $this->assertSame([
            'video' => ['embed', 'block-library.video.fields.video.label', 'block-library.video.fields.video.help', false, true],
            'caption' => ['string', 'block-library.video.fields.caption.label', null, true, false],
        ], array_map($shape, $video['fields']));
    }

    public function test_renders_the_privacy_player_with_its_caption(): void
    {
        $page = [['_uid' => 'v1', '_block' => 'video', 'video' => self::YOUTUBE, 'caption' => ['en' => 'Our <harbour>', 'de' => 'Unser Hafen']]];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '<main>{{ blocks(page) }}</main><!--head-->{{ head() }}{{ assets() }}', ['page' => $page]));

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Video-[0-9a-f]+-v1"><figure class="pf-video">'
            . '<div class="preflow-embed" data-preflow-embed data-provider="youtube"><button type="button" class="preflow-embed-play" data-preflow-embed-play aria-label="Play video: Our &lt;harbour&gt;">.*</button>'
            . '<template data-preflow-embed-frame><iframe class="preflow-embed-frame" src="https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ\?autoplay=1" title="Our &lt;harbour&gt;"[^>]*></iframe></template>'
            . '<p class="preflow-embed-note">The video plays from YouTube\. <a href="https://youtu.be/aqz-KE-bpKQ" rel="noopener noreferrer">Open on YouTube</a></p></div>'
            . '<figcaption class="pf-video__caption">Our &lt;harbour&gt;</figcaption></figure>\s*</div></main>$#s',
            $html,
            'the player of preflow/fields, named by the caption, and the caption below it',
        );
        $this->assertNothingLoadsFromTheHost($html);
        $this->assertStringContainsString('The video block (preflow/block-library)', $head);
        $this->assertStringContainsString('data-preflow-embed-play', $head, 'the player\'s own script, from preflow/fields');

        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('aria-label="Video abspielen: Unser Hafen"', $de);
        $this->assertStringContainsString('<figcaption class="pf-video__caption">Unser Hafen</figcaption></figure>', $de);
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'German' => ['de', 'aria-label="Video abspielen: Video"'],
            'French' => ['fr', 'aria-label="Lire la vidéo : Vidéo"'],
        ];
    }

    #[DataProvider('names')]
    public function test_without_a_caption_the_player_is_named_by_the_block_in_the_pages_language(string $locale, string $name): void
    {
        $this->write('config/i18n.php', "<?php\nreturn ['default' => 'en', 'available' => ['en', 'de', 'fr'], 'fallback' => 'en', 'url_strategy' => 'prefix'];\n");
        // A caption of a no-break space is no caption either.
        $page = [['_uid' => 'v1', '_block' => 'video', 'video' => self::VIMEO, 'caption' => ['en' => '', $locale => "\u{00A0}"]]];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page], $locale);

        $this->assertStringContainsString($name, $html);
        $this->assertStringNotContainsString('<figcaption', $html);
    }

    public function test_without_a_caption_the_player_is_named_by_the_block_and_no_figcaption_shows(): void
    {
        $page = [
            ['_uid' => 'v1', '_block' => 'video', 'video' => self::VIMEO, 'caption' => ' '],
            ['_uid' => 'v2', '_block' => 'video', 'video' => self::YOUTUBE],
        ];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}', ['page' => $page]));

        $this->assertStringContainsString('aria-label="Play video: Video"', $html);
        $this->assertStringContainsString('src="https://player.vimeo.com/video/76979871?dnt=1&amp;autoplay=1" title="Video"', $html, 'inside the inert template only');
        $this->assertStringNotContainsString('<figcaption', $html, 'no empty figcaption');
        $this->assertSame(2, substr_count($html, '<figure class="pf-video"><div class="preflow-embed"'));
        $this->assertNothingLoadsFromTheHost($html);
        $this->assertSame(1, substr_count($head, 'The video block (preflow/block-library)'), 'the CSS once for two videos');
    }

    public function test_no_video_or_an_unknown_host_renders_nothing(): void
    {
        $page = [
            ['_uid' => 'v1', '_block' => 'video', 'caption' => 'Orphan one'],
            ['_uid' => 'v2', '_block' => 'video', 'video' => ['provider' => 'youtube', 'id' => 'other', 'url' => 'https://youtu.be/aqz-KE-bpKQ'], 'caption' => 'Orphan two'],
            ['_uid' => 'v3', '_block' => 'video', 'video' => 'https://example.org/clip.mp4', 'caption' => 'Orphan three'],
            // A plain address of a known host (as a seed or the API may write it) plays.
            ['_uid' => 'v4', '_block' => 'video', 'video' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ'],
        ];

        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => $page]);

        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertSame(1, substr_count($html, '<figure'), 'only the video with an address of a known host');
        $this->assertStringContainsString('data-provider="youtube"', $html);
    }

    /** No src or srcset outside the player's inert <template> points to a video host. */
    private function assertNothingLoadsFromTheHost(string $html): void
    {
        $live = (string) preg_replace('#<template\b.*?</template>#s', '', $html);
        $this->assertStringNotContainsString('<iframe', $live, 'no iframe before a click');
        preg_match_all('#\s(?:src|srcset|poster|data)="([^"]*)"#', $live, $sources);
        foreach ($sources[1] as $source) {
            foreach (self::HOSTS as $host) {
                $this->assertStringNotContainsString($host, $source, 'nothing loads from ' . $host . ' before a click');
            }
        }
    }
}
