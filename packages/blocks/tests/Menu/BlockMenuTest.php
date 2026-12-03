<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Menu;

use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\DefaultBlockLocale;
use Preflow\Blocks\Menu\BlockMenu;
use Preflow\Blocks\Menu\MenuEntry;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Blocks\Tests\Fixtures\Menu\MenuPart;
use Preflow\Blocks\Tests\Fixtures\Menu\MenuPlain;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\NoRenderContext;
use Preflow\Data\Locales;

/** @since 0.100.0 a one-page site's menu: its sections' entries, in order, from the stored blocks. */
final class BlockMenuTest extends BlocksAppTestCase
{
    private const A = 'aaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbb';
    private const C = 'cccccccccccccccc';
    private const D = 'dddddddddddddddd';

    private static function menu(): BlockMenu
    {
        return new BlockMenu(new BlockRegistry([MenuPart::class, MenuPlain::class]), new DefaultBlockLocale(new Locales(['de', 'en'], 'de')));
    }

    /** @return list<array<string, mixed>> */
    private static function sections(): array
    {
        return [
            ['_uid' => self::A, '_block' => 'menu_part', 'heading' => 'Über mich', 'nav' => 'Über mich'],
            ['_uid' => self::B, '_block' => 'menu_plain', 'heading' => 'Plain', 'nav' => 'Plain'],
            ['_uid' => self::C, '_block' => 'menu_part', 'heading' => 'Intro', 'nav' => '  '],
            ['_uid' => self::D, '_block' => 'menu_part', 'heading' => 'Schreib uns', 'hash' => 'Kontakt', 'nav' => ['de' => 'Kontakt', 'en' => 'Contact'], 'inner' => [
                ['_uid' => 'eeeeeeeeeeeeeeee', '_block' => 'menu_part', 'heading' => 'Nested', 'nav' => 'Nested'],
            ]],
            ['_uid' => 'ffffffffffffffff', '_block' => 'gone', 'nav' => 'Gone'],
        ];
    }

    public function test_entries_in_order_sections_with_a_label_only(): void
    {
        $this->assertEquals([
            new MenuEntry('ueber-mich', 'Über mich', self::A),
            new MenuEntry('kontakt', 'Kontakt', self::D),
        ], self::menu()->entries(self::sections(), 'de'), 'a plain block, a blank label, a nested section and an unknown key are left out');
    }

    public function test_a_translatable_label_in_the_locale(): void
    {
        $entries = self::menu()->entries(self::sections(), 'en');

        $this->assertSame('Contact', $entries[1]->label);
        $this->assertSame('kontakt', $entries[1]->anchor, 'the stored anchor is not translated');
    }

    public function test_no_blocks_no_entries(): void
    {
        $this->assertSame([], self::menu()->entries([], 'de'));
        $this->assertSame([], self::menu()->entries(json_decode('[]', true), 'de'));
    }

    public function test_without_a_locale_the_render_decides(): void
    {
        $this->assertSame('Contact', Contexts::run($this->visit()->in('en'), static fn (): string => self::menu()->entries(self::sections())[1]->label));

        $this->expectException(NoRenderContext::class);
        self::menu()->entries(self::sections());
    }

    public function test_the_template_function_in_the_render_locale(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . MenuPart::class . '::class, \\' . MenuPlain::class . "::class]];\n");
        // One template for every call (Twig keeps a compiled template by its name).
        $template = '{% for e in blocks_menu(sections) %}<a href="#{{ e.anchor }}" data-uid="{{ e.uid }}">{{ e.label }}</a>{% endfor %}';
        $german = '<a href="#ueber-mich" data-uid="' . self::A . '">Über mich</a><a href="#kontakt" data-uid="' . self::D . '">Kontakt</a>';

        $this->assertSame($german, $this->render($template, ['sections' => self::sections()], 'de'));
        $this->assertSame(str_replace('>Kontakt<', '>Contact<', $german), $this->render($template, ['sections' => self::sections()], 'en'));
        $this->assertSame($german, $this->render($template, ['sections' => (string) json_encode(self::sections())], 'de'), 'a list stored as JSON text');
        $this->assertSame('', $this->render($template, ['sections' => null], 'de'), 'no list');
        $this->assertSame('', $this->render($template, ['sections' => ''], 'de'), 'an empty text');
        $this->assertInstanceOf(BlockMenu::class, $this->app()->container()->get(BlockMenu::class));
    }

    /**
     * A section's values read in a locale carry its anchor as fromStored() gives it, so the menu,
     * the uniqueness rule, Folio's Duplicate and the rendered id read one anchor (since 0.100).
     */
    public function test_a_localized_section_carries_its_anchor_from_the_stored_block(): void
    {
        $registry = new BlockRegistry([MenuPart::class, MenuPlain::class]);
        $locales = new Locales(['en', 'de'], 'en');
        $block = ['_uid' => self::A, '_block' => 'menu_part', 'heading' => ['en' => 'About', 'de' => '  '], 'nav' => ['en' => 'About', 'de' => 'Über'], 'inner' => [
            ['_uid' => self::B, '_block' => 'menu_part', 'heading' => ['fr' => 'À propos', 'en' => 'Inner']],
        ]];

        $read = $registry->localizedBlock($block, $locales, 'de');

        $this->assertSame('about', $read['hash']);
        $this->assertSame('  ', $read['heading'], 'the title itself is read as before');
        $this->assertSame('inner', $read['inner'][0]['hash'], 'nested sections too');
        $this->assertSame([['about', 'Über']], array_map(static fn (MenuEntry $e): array => [$e->anchor, $e->label], (new BlockMenu($registry, new DefaultBlockLocale($locales)))->entries([$block], 'de')));
        $this->assertSame('kein anker', $registry->localizedBlock(['_block' => 'menu_plain', 'heading' => 'X', 'hash' => 'kein anker'], $locales, 'de')['hash'], 'a block that is no section keeps its value as stored');
    }
}
