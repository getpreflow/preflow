<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Field;

use PHPUnit\Framework\TestCase;
use Preflow\Data\Locales;
use Preflow\Folio\Field\FieldTypeRegistry;
use Preflow\Folio\Field\Types\BlocksFieldType;
use Preflow\Folio\Tests\Support\PublishingScaffold;

/**
 * Duplicate on a section of a one-page site: the copy gets the next free anchor (0.100), and its menu
 * label is cleared (0.102), so the menu does not show the same entry twice until the editor names it.
 */
final class DuplicateAnchorTest extends TestCase
{
    use PublishingScaffold;

    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccc';

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => ["
            . "\\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\AnchoredSectionBlock::class, \\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\PlainAnchorSectionBlock::class, \\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\LinkBlock::class]];\n");
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    /**
     * @param array<string, mixed> $list the posted blocks list (name[_order], name[<uid>][…])
     */
    private function duplicate(array $list, string $uid, ?Locales $locales = null): string
    {
        $type = $this->app()->container()->get(FieldTypeRegistry::class)->get('blocks');
        $this->assertInstanceOf(BlocksFieldType::class, $type);
        $html = $type->renderDuplicate('sections', $uid, $list[$uid], null, $locales ?? new Locales(['en', 'de'], 'en'), 'en', 0, null, $list);
        $this->assertNotNull($html);

        return $html;
    }

    /** @return array<string, mixed> */
    private static function section(string $uid, string $anchor, string $title = 'Contact'): array
    {
        // The editor posts the language it shows, as a plain string.
        return ['_block' => 'anchored', 'heading' => $title, 'hash' => $anchor, 'nav' => 'Menu'];
    }

    private static function value(string $html, string $field): ?string
    {
        return preg_match('#name="sections\[[a-f0-9]{16}\]\[' . $field . '\]"[^>]*value="([^"]*)"#', $html, $m) === 1 ? $m[1] : null;
    }

    public function test_duplicating_a_menu_section_gives_the_copy_the_next_free_anchor(): void
    {
        $list = ['_order' => [self::A], self::A => self::section(self::A, 'kontakt')];
        $html = $this->duplicate($list, self::A);
        $this->assertSame('kontakt-2', self::value($html, 'hash'));
        $this->assertSame('Contact', self::value($html, 'heading'), 'the rest is copied');

        // The other blocks of the posted list count as taken.
        $list = ['_order' => [self::A, self::B], self::A => self::section(self::A, 'kontakt'), self::B => self::section(self::B, 'kontakt-2', 'Other')];
        $this->assertSame('kontakt-3', self::value($this->duplicate($list, self::A), 'hash'));
    }

    public function test_the_copy_of_a_menu_section_has_no_menu_label(): void
    {
        $list = ['_order' => [self::A], self::A => self::section(self::A, 'partner', 'Our partners')];
        $html = $this->duplicate($list, self::A);

        $this->assertSame('', self::value($html, 'nav'), 'out of the menu until the editor names it');
        $this->assertSame('partner-2', self::value($html, 'hash'));
        $this->assertSame('Our partners', self::value($html, 'heading'), 'the title is copied');
    }

    public function test_a_section_without_a_stored_anchor_gets_its_titles_slug_numbered(): void
    {
        $list = ['_order' => [self::A], self::A => self::section(self::A, '', 'Über mich')];
        $this->assertSame('ueber-mich-2', self::value($this->duplicate($list, self::A), 'hash'));
    }

    public function test_a_plain_anchor_stays_plain(): void
    {
        $list = ['_order' => [self::A, self::B], self::A => ['_block' => 'plain_anchored', 'heading' => 'Contact', 'hash' => 'kontakt', 'nav' => 'x'], self::B => ['_block' => 'plain_anchored', 'heading' => 'B', 'hash' => 'kontakt-2', 'nav' => 'y']];
        $html = $this->duplicate($list, self::A);
        $this->assertSame('kontakt-3', self::value($html, 'hash'));
    }

    public function test_a_block_that_is_no_menu_section_is_copied_unchanged(): void
    {
        $list = ['_order' => [self::A, self::C], self::A => ['_block' => 'link', 'label' => 'Docs', 'url' => '/docs'], self::C => self::section(self::C, 'kontakt')];
        $html = $this->duplicate($list, self::A);
        $this->assertStringContainsString('value="Docs"', $html);
        $this->assertStringContainsString('value="/docs"', $html);
        $this->assertStringNotContainsString('kontakt', $html);
    }
}
