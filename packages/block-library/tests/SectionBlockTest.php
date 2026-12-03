<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\BlockLibrary\Tests\Fixtures\Note\Note;
use Preflow\Blocks\BlockConfigException;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Menu\BlockMenu;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Validation\ValidationException;

/**
 * The section block, switched on in a site without Folio (Twig): a page section with its anchor
 * (the id the menu links to), title, menu label and background (a variant a site names in
 * config/blocks.php 'section_backgrounds', or an image, with parallax), holding other blocks.
 */
final class SectionBlockTest extends BlockLibraryAppTestCase
{
    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
        $this->backgrounds("['cream' => 'Cream', 'dark' => 'block-library.section.options.background.none']");
    }

    public function test_renders_anchor_title_and_inner_blocks(): void
    {
        $page = [self::section('s1', ['title' => ['en' => 'About me', 'de' => 'Über mich'], 'anchor' => 'about', 'menu_label' => ['en' => 'About'], 'blocks' => [self::text('t1', 'Hello <there>')]])];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page], 'de');

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Section-[0-9a-f]+-s1"><section id="about" class="pf-section pf-section--none"><h2 class="pf-section__title">Über mich</h2>'
            . '<div class="pf-section__body"><div id="Text-[0-9a-f]+-t1"><div class="pf-text"><p>Hello &lt;there&gt;</p></div>\s*</div></div></section>\s*</div></main>$#',
            $html,
        );
        $this->assertStringNotContainsString('style="', $html);
    }

    public function test_anchor_falls_back_to_the_title_slug(): void
    {
        $page = [self::section('s1', ['title' => ['en' => 'About me', 'de' => 'Über mich'], 'anchor' => ''])];

        $this->assertStringContainsString('<section id="about-me" class="pf-section', $this->render('en.twig', '{{ blocks(page) }}', ['page' => $page]));
        $this->assertStringContainsString('<section id="ueber-mich" class="pf-section', $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de'), 'the title of the page\'s language');
        $this->assertStringContainsString('<section id="kontakt-2" class="pf-section', $this->render('typed.twig', '{{ blocks(page) }}', ['page' => [self::section('s2', ['title' => 'Kontakt', 'anchor' => 'Kontakt 2'])]]), 'a typed anchor as a slug');
    }

    public function test_is_a_menu_section(): void
    {
        $page = [
            self::section(self::A, ['title' => ['en' => 'About me', 'de' => 'Über mich'], 'menu_label' => ['en' => 'About', 'de' => 'Über']]),
            self::section(self::B, ['title' => 'Imprint']),
        ];

        $entries = $this->app()->container()->get(BlockMenu::class)->entries($page, 'de');

        $this->assertSame([['ueber-mich', 'Über', self::A]], array_map(static fn ($entry): array => [$entry->anchor, $entry->label, $entry->uid], $entries), 'a section without a menu label is not in the menu');
    }

    /** @return array<string, array{array<string, string>}> titles whose language the page does not have, or has blank */
    public static function titlesInOtherLanguages(): array
    {
        return [
            'only languages the page lacks' => [['fr' => 'À propos', 'en' => 'About']],
            'blank in the page\'s language' => [['en' => 'About', 'de' => '  ']],
            'unconfigured language first, page language blank' => [['fr' => 'À propos', 'de' => ' ', 'en' => 'About']],
        ];
    }

    /**
     * The rendered id is the anchor the menu links to, however the title's languages fall back.
     *
     * @param array<string, string> $title
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('titlesInOtherLanguages')]
    public function test_the_id_is_the_menus_anchor(array $title): void
    {
        $page = [self::section(self::A, ['title' => $title, 'menu_label' => ['en' => 'About', 'de' => 'Über']])];

        $html = $this->render('page.twig', '{% for entry in blocks_menu(page) %}<a href="#{{ entry.anchor }}">{% endfor %}{{ blocks(page) }}', ['page' => $page], 'de');

        $this->assertSame(1, preg_match('#<a href="\#([^"]*)">#', $html, $menu), $html);
        $this->assertNotSame('', $menu[1], 'the menu links to an anchor');
        $this->assertStringContainsString('<section id="' . $menu[1] . '" class="pf-section', $html, 'the section carries the anchor the menu links to');
    }

    public function test_background_variant_from_config_becomes_a_class(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}', ['page' => [self::section('s1', ['title' => 'Team', 'background' => 'cream'])]]);

        $this->assertStringContainsString('<section id="team" class="pf-section pf-section--cream">', $html);
        $this->assertStringContainsString('The section block (preflow/block-library)', $html, 'its CSS in the page\'s style element');

        $field = $this->app()->container()->get(BlockRegistry::class)->get('section')?->fields['background'];
        $this->assertSame(
            ['none' => 'block-library.section.options.background.none', 'cream' => 'Cream', 'dark' => 'block-library.section.options.background.none'],
            $field?->config['options'],
            'the editor\'s options: none, then the site\'s variants with their labels (texts or translation keys)',
        );
        $this->assertSame('none', $field->config['default']);
    }

    public function test_unknown_variant_renders_as_none(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [
            self::section('s1', ['title' => 'Old', 'background' => 'green']),
            self::section('s2', ['title' => 'Odd', 'background' => '" onload="x']),
        ]]);

        $this->assertStringContainsString('<section id="old" class="pf-section pf-section--none">', $html, 'a variant the config no longer has');
        $this->assertStringContainsString('<section id="odd" class="pf-section pf-section--none">', $html);
    }

    public function test_a_stored_variant_outside_the_options_is_refused_on_write(): void
    {
        $this->writeModel('page', ['fields' => ['sections' => ['type' => 'blocks']]]);

        $this->assertSame([], $this->errors([self::section(self::A, ['title' => 'A', 'background' => 'cream'])]));
        $this->assertSame(['sections.' . self::A . '.background' => ['Must be one of: none, cream, dark.']], $this->errors([self::section(self::A, ['title' => 'A', 'background' => 'green'])]));
    }

    public function test_empty_section_renders_no_empty_heading(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}', ['page' => [self::section('s1', ['title' => ['en' => '  '], 'blocks' => []])]]);

        $this->assertMatchesRegularExpression('#<div id="Section-[0-9a-f]+-s1"><section class="pf-section pf-section--none"></section>#', $html, 'no id without an anchor, no heading, no empty body');
    }

    public function test_section_cannot_be_nested_in_section(): void
    {
        $this->writeModel('page', ['fields' => ['sections' => ['type' => 'blocks']]]);
        $registry = $this->app()->container()->get(BlockRegistry::class);
        $config = $registry->get('section')?->fields['blocks']->config ?? [];
        $offered = array_map(static fn ($block): string => $block->key, array_merge(...array_values($registry->grouped($config['allowed'] ?? null, $config['except'] ?? []))));

        $this->assertSame(['section'], $config['except'] ?? null);
        $this->assertNotContains('section', $offered);
        $this->assertContains('text', $offered);
        $this->assertContains('columns', $offered);

        $this->assertSame(
            ['sections.' . self::A . '.blocks.' . self::B . '._block' => ['"Section" cannot be placed here. Move it elsewhere or remove it.']],
            $this->errors([self::section(self::A, ['title' => 'Outer', 'blocks' => [self::section(self::B, ['title' => 'Inner'])]])]),
        );
    }

    public function test_image_background_with_parallax(): void
    {
        $page = $this->withImages([self::section('s1', ['title' => 'Company', 'image' => 'asset:forest', 'parallax' => true])]);
        $this->assertIsArray($page);

        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}{{ assets() }}', ['page' => $page]);

        $this->assertStringContainsString('<section id="company" class="pf-section pf-section--none pf-section--image pf-section--parallax"><div class="pf-section__backdrop" aria-hidden="true">', $html);
        $this->assertMatchesRegularExpression('#<img [^>]*alt="" loading="lazy"[^>]*class="pf-section__bg"#', $html, 'the image is decoration: no alt text, behind the content');
        $this->assertSame(1, preg_match('#<style nonce="([^"]+)">#', $html, $style));
        $at = (int) strpos($html, 'function initSectionParallax(');
        $this->assertGreaterThan(0, $at, 'the parallax script');
        $opened = (int) strrpos(substr($html, 0, $at), '<script');
        $this->assertStringStartsWith('<script nonce="' . $style[1] . '">', substr($html, $opened), 'with the page\'s CSP nonce');
        $this->assertStringNotContainsString('style="', $html);

        $still = $this->render('still.twig', '{{ blocks(page) }}{{ head() }}{{ assets() }}', ['page' => $this->withImages([self::section('s2', ['title' => 'Still', 'image' => 'asset:forest'])])]);
        $this->assertStringContainsString('class="pf-section pf-section--none pf-section--image">', $still);
        $this->assertStringNotContainsString('initSectionParallax', $still, 'no script without parallax');
    }

    public function test_parallax_without_image_is_ignored(): void
    {
        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}{{ assets() }}', ['page' => [
            self::section('s1', ['title' => 'Plain', 'parallax' => true]),
            self::section('s2', ['title' => 'Gone', 'image' => 'no-such-asset', 'parallax' => true]),
        ]]);
        $markup = substr($html, 0, (int) strpos($html, '<style'));

        $this->assertStringContainsString('<section id="plain" class="pf-section pf-section--none">', $html);
        $this->assertStringContainsString('<section id="gone" class="pf-section pf-section--none">', $html, 'an image the library no longer has: no backdrop');
        $this->assertStringNotContainsString('pf-section__bg', $markup);
        $this->assertStringNotContainsString('initSectionParallax', $html, 'no script');
    }

    public function test_bad_backgrounds_config_is_refused_naming_the_entry(): void
    {
        $this->backgrounds("['none' => 'Nothing']");
        try {
            $this->app()->container()->get(BlockRegistry::class);
            $this->fail('a variant named "none" was taken');
        } catch (BlockConfigException $e) {
            $this->assertStringContainsString('section_backgrounds', $e->getMessage());
            $this->assertStringContainsString('"none"', $e->getMessage());
        }
    }

    public function test_bad_backgrounds_key_is_refused(): void
    {
        $this->backgrounds("['Dark Blue' => 'Dark blue']");
        $this->expectException(BlockConfigException::class);
        $this->expectExceptionMessage('config/blocks.php section_backgrounds "Dark Blue"');
        $this->app()->container()->get(BlockRegistry::class);
    }

    /** config/blocks.php as switchOn() writes it, with 'section_backgrounds' => $php (PHP source). */
    private function backgrounds(string $php): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . Note::class . "::class], 'packages' => ['preflow/block-library' => true], 'section_backgrounds' => " . $php . "];\n");
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @return array<string, list<string>>
     */
    private function errors(array $sections): array
    {
        $data = $this->app()->container()->get(DataManager::class);
        $type = $data->getTypeRegistry()?->get('page');
        $this->assertNotNull($type);
        try {
            $data->validate(DynamicRecord::fromArray($type, ['uuid' => 'p1', 'sections' => $sections]));
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return [];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function section(string $uid, array $values = []): array
    {
        return ['_uid' => $uid, '_block' => 'section'] + $values;
    }

    /** @return array<string, mixed> */
    private static function text(string $uid, string $text): array
    {
        return ['_uid' => $uid, '_block' => 'text', 'text' => '<p>' . htmlspecialchars($text) . '</p>'];
    }
}
