<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

/**
 * The entries a library block prints itself (icon list entries, flip cards, cards, FAQ questions:
 * data-only nested blocks) carry the preview marks in the live preview (block_mark(); 0.102), so a
 * click on an entry opens that entry in the editor, not the block around it. A visit gets no marks,
 * and Blade prints what Twig prints.
 */
final class NestedItemMarksTest extends BlockLibraryAppTestCase
{
    private const string A = 'a000000000000001';
    private const string B = 'b000000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
        $this->write('config/icons.php', "<?php\nreturn ['sets' => ['site' => 'resources/icons']];\n");
        $this->write('resources/icons/leaf.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/></svg>');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> the block and the element each entry starts with */
    public static function blocks(): array
    {
        return [
            'icon list' => [['_uid' => 'f000000000000001', '_block' => 'icon_list', 'items' => [
                ['_uid' => self::A, '_block' => 'icon_list_item', 'icon' => 'leaf', 'text' => 'One'],
                ['_uid' => self::B, '_block' => 'icon_list_item', 'icon' => '', 'text' => 'Two'],
            ]], '<li'],
            'flip cards' => [['_uid' => 'f000000000000001', '_block' => 'flip_cards', 'cards' => [
                ['_uid' => self::A, '_block' => 'flip_card', 'title' => 'One', 'details' => '<p>More</p>'],
                ['_uid' => self::B, '_block' => 'flip_card', 'title' => 'Two'],
            ]], '<li class="pf-flip-cards__item"'],
            'cards' => [['_uid' => 'f000000000000001', '_block' => 'cards', 'cards' => [
                ['_uid' => self::A, '_block' => 'card', 'title' => 'One'],
                ['_uid' => self::B, '_block' => 'card', 'title' => 'Two'],
            ]], '<li class="pf-cards__card"'],
            'faq' => [['_uid' => 'f000000000000001', '_block' => 'faq', 'items' => [
                ['_uid' => self::A, '_block' => 'faq_item', 'question' => 'One?', 'answer' => '<p>Yes</p>'],
                ['_uid' => self::B, '_block' => 'faq_item', 'question' => 'Two?', 'answer' => '<p>No</p>'],
            ]], '<details class="pf-faq__item"'],
        ];
    }

    /**
     * @param array<string, mixed> $block
     * @dataProvider blocks
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('blocks')]
    public function test_each_entry_is_marked_in_the_preview_and_not_on_a_visit(array $block, string $start): void
    {
        $preview = $this->renderPreview('preview.twig', '{{ blocks(page) }}', ['page' => [$block]]);

        $this->assertStringContainsString('data-block="f000000000000001"', $preview, 'the block itself');
        foreach ([self::A, self::B] as $uid) {
            $this->assertMatchesRegularExpression('#' . preg_quote($start, '#') . ' data-block="' . $uid . '" data-block-label="[^"]+">#', $preview, "entry {$uid}");
        }

        $site = $this->render('site.twig', '{{ blocks(page) }}', ['page' => [$block]]);
        $this->assertStringNotContainsString('data-block', $site);
        $this->assertStringContainsString($start . '>', $site, 'the entry as before on a visit');

        $twig = [$preview, $site];
        $this->useEngine('blade');
        $blade = [
            $this->renderPreview('preview.blade.php', '@blocks($page)', ['page' => [$block]]),
            $this->render('site.blade.php', '@blocks($page)', ['page' => [$block]]),
        ];
        $this->assertSame($twig, $blade, 'Blade prints what Twig prints');
    }
}
