<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Menu;

use PHPUnit\Framework\TestCase;
use Preflow\Blocks\Menu\Anchors;
use Preflow\Blocks\Tests\Fixtures\Menu\MenuPart;
use Preflow\Blocks\Tests\Fixtures\Menu\MenuPlain;

/** @since 0.100.0 a section's anchor: its stored anchor or its title's slug, and the next free one for a copy. */
final class AnchorsTest extends TestCase
{
    public function test_of_slugs_a_title(): void
    {
        $this->assertSame('ueber-mich', Anchors::of('Über mich'));
        $this->assertSame('unser-angebot', Anchors::of('Unser Angebot'));
        $this->assertSame('strasse-co', Anchors::of('Straße & Co.'));
        $this->assertSame('', Anchors::of('  '));
        $this->assertSame('usp-beispiel', Anchors::of('USP Beispiel'));
        $this->assertSame('aerger-oel-uebel', Anchors::of('ÄRGER Öl Übel'), 'capital umlauts');
        $this->assertSame('cafe-creme-nino', Anchors::of('Café Crème Niño'), 'other letters folded to ASCII');
        $this->assertSame('kontakt', Anchors::of('--Kontakt--'));
        $this->assertSame('ueber-mich', Anchors::of("U\u{0308}ber mich"), 'a decomposed umlaut');
        $this->assertSame('orsted', Anchors::of('Ørsted'), 'a letter without a decomposed form');
    }

    public function test_next_free_counts_up_from_two(): void
    {
        $this->assertSame('kontakt-3', Anchors::nextFree('kontakt', ['kontakt', 'kontakt-2']));
        $this->assertSame('kontakt-2', Anchors::nextFree('kontakt', ['kontakt']));
        $this->assertSame('kontakt', Anchors::nextFree('kontakt', ['angebot']), 'a free anchor stays');
        $this->assertSame('kontakt-4', Anchors::nextFree('kontakt-2', ['kontakt', 'kontakt-2', 'kontakt-3']), 'a numbered copy counts on from its base');
        $this->assertSame('covid-19-2', Anchors::nextFree('covid-19', ['covid-19']), 'a number of its own stays');
    }

    public function test_effective_prefers_the_stored_anchor(): void
    {
        $this->assertSame('kontakt', Anchors::effective(['_block' => 'menu_part', 'heading' => 'Schreib uns', 'hash' => ' Kontakt '], MenuPart::class, 'de'));
        $this->assertSame('schreib-uns', Anchors::effective(['_block' => 'menu_part', 'heading' => 'Schreib uns', 'hash' => '  '], MenuPart::class, 'de'), 'a blank anchor: the title');
        $this->assertSame('schreib-uns', Anchors::effective(['_block' => 'menu_part', 'heading' => 'Schreib uns'], MenuPart::class, 'de'), 'no anchor: the title');
        $this->assertSame('', Anchors::effective(['_block' => 'menu_part'], MenuPart::class, 'de'), 'neither');
    }

    public function test_effective_reads_a_locale_map(): void
    {
        $block = ['_block' => 'menu_part', 'heading' => ['de' => 'Über mich', 'en' => 'About me'], 'hash' => ['de' => '', 'en' => '']];

        $this->assertSame('ueber-mich', Anchors::effective($block, MenuPart::class, 'de'));
        $this->assertSame('about-me', Anchors::effective($block, MenuPart::class, 'en'));
        $this->assertSame('ueber-mich', Anchors::effective(['_block' => 'menu_part', 'heading' => ['de' => 'Über mich']], MenuPart::class, 'en'), 'a missing translation: the first value');
    }

    public function test_effective_refuses_a_class_that_is_no_menu_section(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Anchors::effective(['heading' => 'X'], MenuPlain::class, 'de');
    }
}
