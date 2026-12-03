<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Field;

use PHPUnit\Framework\TestCase;
use Preflow\Data\Locales;
use Preflow\Folio\Field\FieldContext;
use Preflow\Folio\Field\FieldTypeRegistry;
use Preflow\Folio\Field\Types\BlocksFieldType;
use Preflow\Folio\Tests\Support\PublishingScaffold;

/**
 * The blocks editor's markup (0.75, board PageEditor): block cards with the family tile, the "…"
 * menu and the collapse chevron, the error and unknown states, the "Sections · N blocks" heading
 * with Collapse all, and the "Add block" picker with its search. The "+" insert lines (0.77) are
 * added by blocks.js, so they are not in this markup.
 */
final class BlocksTemplateTest extends TestCase
{
    use PublishingScaffold;

    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccc';

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    /**
     * @param list<array<string, mixed>>  $blocks
     * @param array<string, list<string>> $nestedErrors
     * @param array<string, mixed>        $config
     */
    private function render(array $blocks, array $nestedErrors = [], array $config = []): string
    {
        $type = $this->app()->container()->get(FieldTypeRegistry::class)->get('blocks');
        $this->assertInstanceOf(BlocksFieldType::class, $type);

        return $type->renderEditor(new FieldContext(
            name: 'sections',
            label: 'Sections',
            value: $blocks,
            config: $config,
            nestedErrors: $nestedErrors,
            locale: 'en',
            locales: Locales::single('en'),
        ));
    }

    /** The markup of one card, up to the next card or the picker. */
    private static function card(string $html, string $uid): string
    {
        $start = strpos($html, 'id="block-' . $uid . '"');
        self::assertNotFalse($start, 'card ' . $uid);
        $ends = array_filter([strpos($html, '<div class="folio-block-card', $start), strpos($html, 'data-blocks-picker', $start)], 'is_int');

        return substr($html, $start, $ends === [] ? null : min($ends) - $start);
    }

    public function test_the_card_tile_carries_the_block_family(): void
    {
        $html = $this->render([
            ['_uid' => self::A, '_block' => 'hero', 'headline' => 'Your models, editable'],
            ['_uid' => self::B, '_block' => 'link', 'label' => 'Docs', 'url' => '/docs'],
        ]);

        // #[Block(family: TypeFamily::Page)] on the hero fixture; the link block declares none (a neutral tile).
        $this->assertMatchesRegularExpression('#<span class="folio-type-icon" data-family="page" aria-hidden="true"><svg class="folio-icon"><use href="[^"]*\#block"></use></svg></span>\s*<span class="folio-block-label">Hero</span>#', self::card($html, self::A));
        $this->assertMatchesRegularExpression('#<span class="folio-type-icon" data-family="" aria-hidden="true"><svg class="folio-icon"><use href="[^"]*\#link"></use></svg></span>\s*<span class="folio-block-label">Link</span>#', self::card($html, self::B));
        // The one-line summary is the first text field, as before.
        $this->assertStringContainsString('<span class="folio-block-summary">Your models, editable</span>', self::card($html, self::A));
    }

    public function test_the_card_menu_holds_move_duplicate_and_remove_then_the_chevron(): void
    {
        $card = self::card($this->render([['_uid' => self::A, '_block' => 'hero', 'headline' => 'H']]), self::A);

        $this->assertMatchesRegularExpression('#<details class="folio-row-menu folio-block-menu" data-folio-row-menu>\s*<summary class="btn btn-ghost btn-icon btn-sm" aria-label="Actions for Hero" title="Actions for Hero" aria-haspopup="menu">#', $card);
        $this->assertMatchesRegularExpression('#<div class="folio-menu folio-row-menu-panel" role="menu" aria-label="Actions for Hero">#', $card);
        preg_match_all('#<button type="button" class="folio-menu-item[^"]*" role="menuitem" (data-block-[a-z]+)#', $card, $items);
        $this->assertSame(['data-block-up', 'data-block-down', 'data-block-duplicate', 'data-block-remove'], $items[1], 'Hide is on the header since 0.102, not in the menu');
        // Hide / Show (0.101) is one click: an eye button on the header, before the menu, named for screen readers.
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-ghost btn-icon btn-sm folio-block-hide" data-block-hide\s+data-text-hide="Hide" data-text-show="Show" aria-label="Hide" title="Hide"><svg class="folio-icon" aria-hidden="true"><use href="[^"]*\#ui-eye"></use></svg></button>\s*<details class="folio-row-menu folio-block-menu"#', $card);
        $this->assertSame(1, substr_count($card, 'data-block-hide'));
        // The duplicate request posts the whole list (0.100: a section's copy needs its siblings' anchors); Remove is the danger item after a divider.
        $this->assertMatchesRegularExpression('#data-block-duplicate\s+hx-post="/folio/_blocks/duplicate\?name=sections&amp;uid=' . self::A . '[^"]*" hx-include="closest \[data-blocks-list\], \[name=_csrf_token\]"\s+hx-target="closest \[data-block-card\]" hx-swap="afterend" hx-disabled-elt="this">#', $card);
        $this->assertMatchesRegularExpression('#<div class="folio-menu-sep" role="separator"></div>\s*<button type="button" class="folio-menu-item is-danger" role="menuitem" data-block-remove>#', $card);
        // After the menu: the collapse chevron, the card's one toggle, named by the block.
        $this->assertMatchesRegularExpression('#</details>\s*<button type="button" class="btn btn-ghost btn-icon btn-sm folio-block-toggle" data-block-collapse aria-expanded="false"><svg class="folio-icon folio-block-chevron" aria-hidden="true">[^<]*<use[^>]*\#ui-chevron"></use></svg><span class="folio-sr">Hero</span></button>#', $card);
        $this->assertSame(1, substr_count($card, 'data-block-collapse'));
    }

    public function test_a_hidden_card_offers_show_with_the_eye_crossed_out(): void
    {
        $html = $this->render([['_uid' => self::A, '_block' => 'hero', 'headline' => 'H', '_hidden' => true]]);
        $card = self::card($html, self::A);

        $this->assertStringContainsString('folio-block-card is-hidden" id="block-' . self::A . '"', $html, 'muted');
        $this->assertMatchesRegularExpression('#data-block-hidden-badge>Hidden</span>#', $card, 'with its badge');
        $this->assertMatchesRegularExpression('#data-block-hide\s+data-text-hide="Hide" data-text-show="Show" aria-label="Show" title="Show"><svg class="folio-icon" aria-hidden="true"><use href="[^"]*\#ui-eye-off"></use></svg></button>#', $card);
    }

    /**
     * 0.102.1: in a narrow form column the "Hidden" badge spilled out of the card's title and lay over
     * the eye button (a hidden block could not be shown again), and every summary was dropped, so a list
     * of sections read "Section, Section, …". The title clips what does not fit, the label gives way
     * (ellipsis) before the badge, and a narrow column moves the summary to a line of its own.
     */
    public function test_the_card_head_keeps_the_badge_off_the_buttons_and_the_summary_visible(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../../assets/admin.css');
        $rule = static function (string $selector) use ($css): string {
            preg_match_all('~(?:^|\})\s*' . preg_quote($selector, '~') . '\s*\{([^}]*)\}~m', $css, $m);

            return implode(';', $m[1]);
        };

        $this->assertMatchesRegularExpression('~overflow:\s*hidden~', $rule('.folio-block-title'), 'nothing of the title paints over the eye or the menu');
        $this->assertMatchesRegularExpression('~flex:\s*none~', $rule('.folio-block-hidden-badge'), 'the badge keeps its size');
        $this->assertMatchesRegularExpression('~flex:\s*0 1 auto~', $rule('.folio-block-label'), 'the label gives way first');
        $this->assertMatchesRegularExpression('~min-width:\s*0~', $rule('.folio-block-label'));
        preg_match('~@container \(max-width: 380px\) \{(.*?)\n\}~s', $css, $narrow);
        $this->assertNotEmpty($narrow, 'the narrow column rule is there');
        $this->assertStringNotContainsString('display: none', $narrow[1], 'a narrow column keeps the summaries');
        $this->assertMatchesRegularExpression('~\.folio-block-summary[^{]*\{[^}]*flex-basis:\s*100%~', $narrow[1], 'on a line of its own');
    }

    public function test_a_label_with_an_ampersand_is_escaped_once_in_the_menu(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\QaBlock::class]];\n");

        $card = self::card($this->render([['_uid' => self::A, '_block' => 'qa', 'question' => 'Why?']]), self::A);

        $this->assertStringContainsString('aria-label="Actions for Q&amp;A" title="Actions for Q&amp;A"', $card);
        $this->assertStringContainsString('role="menu" aria-label="Actions for Q&amp;A"', $card);
        $this->assertStringNotContainsString('&amp;amp;', $card);
    }

    public function test_an_invalid_card_is_open_with_the_message_in_the_summary_slot(): void
    {
        $card = self::card($this->render(
            [['_uid' => self::A, '_block' => 'hero', 'headline' => '', 'intro' => 'Some intro']],
            [self::A . '.headline' => ['This field is required.']],
        ), self::A);

        $this->assertMatchesRegularExpression('#^id="block-' . self::A . '"#', $card);
        $this->assertStringContainsString('<span class="folio-block-summary is-error">Headline: This field is required.</span>', $card);
        $this->assertStringNotContainsString('>Some intro</span>', $card, 'the error takes the summary slot');
        $this->assertStringContainsString('aria-expanded="true"', $card);
    }

    public function test_the_card_class_list_marks_open_and_error(): void
    {
        $html = $this->render(
            [['_uid' => self::A, '_block' => 'hero', 'headline' => '']],
            [self::A . '.headline' => ['This field is required.']],
        );

        $this->assertStringContainsString('<div class="folio-block-card is-open has-error" id="block-' . self::A . '"', $html);
    }

    public function test_an_unknown_block_is_a_dashed_card_with_a_warning_and_remove(): void
    {
        $card = self::card($this->render([['_uid' => self::C, '_block' => 'gone', 'foo' => 'bar']]), self::C);

        $this->assertStringContainsString('<span class="folio-type-icon is-warning" aria-hidden="true"><svg class="folio-icon"><use href=', $card);
        $this->assertStringContainsString('#ui-warn"></use>', $card);
        $this->assertStringContainsString('Unknown block “gone”', $card);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-ghost btn-sm" data-tone="danger" data-block-remove>[^<]*<svg class="folio-icon" aria-hidden="true"><use[^>]*\#ui-trash"></use></svg><span>Remove</span></button>#', $card);
        $this->assertStringContainsString('name="sections[' . self::C . '][_raw]"', $card, 'the stored data still goes back');
    }

    public function test_a_field_nested_too_deep_is_a_dashed_card_with_a_warning(): void
    {
        $type = $this->app()->container()->get(FieldTypeRegistry::class)->get('blocks');
        $method = new \ReflectionMethod($type, 'renderField');
        $html = $method->invoke($type, 'x', 'Links', null, [], [], [], [], Locales::single('en'), 'en', 99);

        $this->assertMatchesRegularExpression('#^<div class="folio-blocks is-too-deep">\s*<span class="folio-type-icon is-warning" aria-hidden="true"><svg class="folio-icon"><use[^>]*\#ui-warn"></use></svg></span>#', $html);
        $this->assertStringContainsString('Nested too deep to edit here.', $html);
    }

    public function test_the_heading_counts_the_blocks_and_offers_collapse_all(): void
    {
        $html = $this->render([
            ['_uid' => self::A, '_block' => 'hero', 'headline' => 'H'],
            ['_uid' => self::B, '_block' => 'link', 'label' => 'L'],
        ]);

        $this->assertMatchesRegularExpression('#<div class="folio-blocks-head">\s*<span class="form-label">Sections <span class="folio-blocks-count" data-blocks-count data-one=":count block" data-other=":count blocks">· 2 blocks</span></span>#', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="folio-blocks-collapse-all" data-blocks-collapse-all data-text-collapse="Collapse all" data-text-expand="Expand all" hidden>Expand all</button>#', $html);
    }

    public function test_the_picker_is_a_button_with_a_searchable_popover(): void
    {
        $html = $this->render([]);

        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-secondary folio-blocks-open" data-blocks-picker-open aria-haspopup="dialog" aria-expanded="false" aria-controls="(folio-picker-[a-f0-9]+)" hidden>#', $html);
        preg_match('#aria-controls="(folio-picker-[a-f0-9]+)"#', $html, $m);
        // A named group without script (the groups listed in place); blocks.js makes it role="dialog".
        $this->assertMatchesRegularExpression('#<div class="folio-blocks-popover" id="' . $m[1] . '" role="group" aria-label="Add block" data-blocks-popover>#', $html);
        // The search (three block types here), not a record field: no name, never an edit of the record.
        $this->assertMatchesRegularExpression('#<input type="search" class="folio-blocks-search-input" data-blocks-search data-folio-no-edit placeholder="Add a block — type to filter 3" aria-label="Add a block — type to filter 3" autocomplete="off">#', $html);
        // Each item: the type tile and its label, on the existing fragment request; searchable by label and description.
        $this->assertMatchesRegularExpression('#<button type="button" class="folio-blocks-add" data-blocks-item data-search="hero big opening section"\s+hx-get="/folio/_blocks/hero/new\?name=sections&amp;locale=en&amp;depth=0" hx-target="closest \[data-blocks-picker\]" hx-swap="beforebegin" hx-disabled-elt="this"\s+title="Big opening section">\s*<span class="folio-type-icon" data-family="page" aria-hidden="true">#', $html);
        $this->assertMatchesRegularExpression('#<span class="folio-blocks-group-label" id="[^"]+">Sections</span>\s*<div class="folio-blocks-items" role="group" aria-labelledby="#', $html);
        $this->assertMatchesRegularExpression('#<p class="folio-blocks-empty" data-blocks-empty data-text="No block matches “:query”." hidden></p>#', $html);
    }

    /**
     * A blocks field's "except" (since 0.100) leaves its blocks out of the picker, which the "+" insert
     * lines (blocks.js) open too; with "allowed", "allowed" first, then "except".
     */
    public function test_the_picker_leaves_out_the_blocks_the_field_excepts(): void
    {
        $offered = static function (string $html): array {
            preg_match_all('#hx-get="/folio/_blocks/([a-z_]+)/new#', $html, $m);

            return $m[1];
        };
        $all = $offered($this->render([]));
        $this->assertContains('hero', $all);

        $this->assertSame(array_values(array_diff($all, ['hero'])), $offered($this->render([], [], ['except' => ['hero']])));
        $this->assertSame(['link'], $offered($this->render([], [], ['allowed' => ['hero', 'link'], 'except' => ['hero']])));
    }

    /**
     * The "+" insert lines (0.77) are blocks.js's: without script the page has no dead buttons, the
     * cards follow one another with their [_order][] inputs (the saved order is their DOM order), and
     * the end picker stays listed in place after the last card.
     */
    public function test_insert_lines_are_script_only_and_the_end_picker_stays_last(): void
    {
        $html = $this->render([
            ['_uid' => self::A, '_block' => 'hero', 'headline' => 'One'],
            ['_uid' => self::B, '_block' => 'link', 'label' => 'Docs', 'url' => '/docs'],
        ]);

        $this->assertStringNotContainsString('data-blocks-insert', $html);
        $this->assertStringNotContainsString('folio-blocks-insert', $html);
        preg_match_all('#name="sections\[_order\]\[\]" value="([a-z]+)"#', $html, $m);
        $this->assertSame([self::A, self::B], $m[1]);
        $this->assertGreaterThan(strpos($html, 'id="block-' . self::B . '"'), strrpos($html, '<div class="folio-blocks-picker'), 'the field\'s own picker comes after its last card');
        $this->assertMatchesRegularExpression('#hx-target="closest \[data-blocks-picker\]" hx-swap="beforebegin"#', $html);
    }

    public function test_a_field_with_one_block_type_keeps_its_single_button(): void
    {
        $html = $this->render([], [], ['allowed' => ['link']]);

        $this->assertStringNotContainsString('data-blocks-popover', $html);
        $this->assertStringNotContainsString('data-blocks-search', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-secondary folio-blocks-add"\s+hx-get="/folio/_blocks/link/new\?#', $html);
        $this->assertStringContainsString('Add Link', $html);
    }
}
