<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Describe\ContentDescription;
use Preflow\Data\DataManager;
use Preflow\Data\Records\RecordInput;
use Preflow\Validation\ValidationException;

/**
 * The FAQ block, switched on in a site without Folio (Twig): questions and answers (the nested,
 * data-only "faq_item" blocks), each a <details> whose <summary> is the question, in the editor's
 * order, with no script; an optional title as <h2>. A faq_item is offered only inside a FAQ, and a
 * FAQ needs at least one question, through the API as in the editor.
 */
final class FaqBlockTest extends BlockLibraryAppTestCase
{
    private const string F = 'aaaaaaaaaaaaaaaa';
    private const string Q1 = 'bbbbbbbbbbbbbbbb';
    private const string Q2 = 'cccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
        $this->writeModel('landing', ['label' => 'Landings', 'fields' => ['sections' => ['type' => 'blocks']]]);
    }

    public function test_described_with_its_fields_and_its_nested_item(): void
    {
        $blocks = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']), true);
        $faq = $blocks['faq'];
        $item = $blocks['faq_item'];

        $this->assertSame(['block-library.faq.label', 'block-library.groups.content', 'block-library.faq.description', 'faq', false], [$faq['label'], $faq['group'], $faq['description'], $faq['icon'], $faq['nested']]);
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['translatable'], $field['required']];
        $this->assertSame([
            'title' => ['string', 'block-library.faq.fields.title.label', true, false],
            'items' => ['blocks', 'block-library.faq.fields.items.label', false, false],
        ], array_map($shape, $faq['fields']));
        $this->assertSame(['faq_item'], $faq['fields']['items']['config']['allowed']);
        $this->assertSame(1, $faq['fields']['items']['config']['min']);

        $this->assertSame(['block-library.faq_item.label', 'block-library.groups.content', 'block-library.faq_item.description', 'faq-item', true], [$item['label'], $item['group'], $item['description'], $item['icon'], $item['nested']]);
        $this->assertSame([
            'question' => ['string', 'block-library.faq_item.fields.question.label', true, true],
            'answer' => ['richtext', 'block-library.faq_item.fields.answer.label', true, true],
        ], array_map($shape, $item['fields']));
    }

    public function test_faq_item_is_not_offered_at_the_top_level(): void
    {
        $registry = $this->app()->container()->get(BlockRegistry::class);
        $keys = static fn (array $groups): array => array_map(static fn ($definition): string => $definition->key, array_merge(...array_values($groups)));

        $this->assertNotContains('faq_item', $keys($registry->grouped(null)), 'a field without "allowed" does not offer it');
        $this->assertContains('faq', $keys($registry->grouped(null)));
        $this->assertSame(['faq_item'], $keys($registry->grouped(['faq_item'])), 'the FAQ\'s field offers it');

        $this->assertSame(
            ['sections.' . self::Q1 . '._block' => ['"Question" can only be placed inside a block that offers it.']],
            $this->refused('l1', [self::item(self::Q1, 'Loose?', '<p>Yes.</p>')]),
        );
        $this->assertNull($this->data()->findType('landing', 'l1'));
    }

    public function test_the_api_refuses_a_faq_without_questions_and_a_question_without_text(): void
    {
        $this->assertSame(['sections.' . self::F . '.items' => ['Add at least 1 block.']], $this->refused('l1', [self::faq([])]), 'min: 1');
        $this->assertSame(
            ['sections.' . self::F . '.items.' . self::Q1 . '.question' => ['This field is required.'], 'sections.' . self::F . '.items.' . self::Q1 . '.answer' => ['This field is required.']],
            $this->refused('l2', [self::faq([self::item(self::Q1, '', '')])]),
            'question and answer are required',
        );
        $this->assertSame(
            ['sections.' . self::F . '.items.' . self::Q1 . '.answer' => ['This field is required.']],
            $this->refused('l4', [self::faq([self::item(self::Q1, 'Open?', '<div><br></div>')])]),
            'an answer an empty editor leaves is no answer',
        );
        $this->assertNull($this->data()->findType('landing', 'l1'));
        $this->assertNull($this->data()->findType('landing', 'l2'));

        $this->save('l3', [self::faq([self::item(self::Q1, 'Open on Sundays?', '<p>No.</p>')])]);
        $this->assertNotNull($this->data()->findType('landing', 'l3'), 'one question with its answer is saved');
    }

    public function test_a_column_that_does_not_take_faq_items_refuses_one_once(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['packages' => ['preflow/block-library' => true], 'column_blocks' => ['allowed' => ['text']]];\n");
        $columns = ['_uid' => self::F, '_block' => 'columns', 'columns' => ['layout' => '1-1', 'areas' => ['c1' => [self::item(self::Q1, 'Here?', '<p>No.</p>')], 'c2' => []]]];

        $this->assertSame(
            ['sections.' . self::F . '.columns.areas.c1' => ['The area "c1" does not take "faq_item" blocks. Move it to another area or remove it.']],
            $this->refused('l1', [$columns]),
            'the column\'s refusal, not a second one for the same block',
        );
    }

    public function test_renders_a_details_element_per_question_in_order(): void
    {
        $page = [self::faq([
            self::item('q1', ['en' => 'When are you <open>?', 'de' => 'Wann habt ihr offen?'], ['en' => '<p>Daily, <a href="/hours">see the hours</a>.</p><script>alert(1)</script>', 'de' => '<p>Täglich.</p>']),
            self::item('q2', 'Can I bring my dog?', '<p>Yes.</p><ul><li>On a lead</li></ul>'),
        ], ['en' => 'Questions & answers', 'de' => 'Fragen und Antworten'], 'f1')];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '<main>{{ blocks(page) }}</main><!--head-->{{ head() }}{{ assets() }}', ['page' => $page]));

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Faq-[0-9a-f]+-f1"><div class="pf-faq"><h2 class="pf-faq__heading">Questions &amp; answers</h2><div class="pf-faq__items">'
            . '<details class="pf-faq__item"><summary class="pf-faq__question">When are you &lt;open&gt;\?</summary><div class="pf-faq__answer"><p>Daily, <a href="/hours">see the hours</a>\.</p>\s*</div></details>'
            . '<details class="pf-faq__item"><summary class="pf-faq__question">Can I bring my dog\?</summary><div class="pf-faq__answer"><p>Yes\.</p><ul><li>On a lead</li></ul></div></details>'
            . '</div></div>\s*</div></main>$#',
            $html,
            'a <details> per question in the editor\'s order, the question escaped, the answer\'s rich text cleaned',
        );
        $this->assertStringNotContainsString('<script', $html, 'no script: <details> opens and closes by itself');
        $this->assertSame(substr_count($this->render('empty.twig', '{{ head() }}{{ assets() }}'), '<script'), substr_count($head, '<script'), 'nor does the block add one to the page');
        $this->assertSame(1, substr_count($head, 'The FAQ block (preflow/block-library)'));

        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('<h2 class="pf-faq__heading">Fragen und Antworten</h2>', $de);
        $this->assertStringContainsString('<summary class="pf-faq__question">Wann habt ihr offen?</summary><div class="pf-faq__answer"><p>Täglich.</p></div>', $de);
    }

    public function test_without_a_title_and_empty_questions_are_left_out(): void
    {
        $page = [
            self::faq([
                self::item('q1', 'Only this?', '<p>Yes.</p>'),
                self::item('q2', ' ', '<p>Orphan answer.</p>'),
                self::item('q3', 'Orphan question?', ''),
                self::item('q6', 'Orphan blank?', '<p></p>'),
                self::item('q8', "\u{00A0}\u{200B}", '<p>Orphan blank question.</p>'),
                self::item('q7', 'Orphan nbsp?', '<p>&nbsp;</p><p><br></p>'),
                ['_uid' => 'q4', '_block' => 'text', 'text' => '<p>Orphan text.</p>'],
                'Orphan string',
            ], '', 'f1'),
            // No question left to show: nothing renders.
            self::faq([self::item('q5', '', '<p>Orphan five.</p>')], 'Orphan heading', 'f2'),
            ['_uid' => 'f3', '_block' => 'faq', 'title' => 'Orphan empty'],
        ];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}', ['page' => $page]));

        $this->assertStringContainsString('<div class="pf-faq"><div class="pf-faq__items"><details class="pf-faq__item"><summary class="pf-faq__question">Only this?</summary><div class="pf-faq__answer"><p>Yes.</p></div></details></div></div>', $html, 'no empty <h2>');
        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertSame(1, substr_count($html, '<details'));
        $this->assertSame(1, substr_count($head, 'The FAQ block (preflow/block-library)'), 'the CSS once');
    }

    /**
     * A FAQ block holding $items.
     *
     * @param list<mixed> $items
     * @param array<string, string>|string $title
     * @return array<string, mixed>
     */
    private static function faq(array $items, array|string $title = '', string $uid = self::F): array
    {
        return ['_uid' => $uid, '_block' => 'faq', 'title' => $title, 'items' => $items];
    }

    /**
     * @param array<string, string>|string $question
     * @param array<string, string>|string $answer
     * @return array<string, mixed>
     */
    private static function item(string $uid, array|string $question, array|string $answer): array
    {
        return ['_uid' => $uid, '_block' => 'faq_item', 'question' => $question, 'answer' => $answer];
    }

    /** @param list<array<string, mixed>> $sections */
    private function save(string $id, array $sections): void
    {
        $type = $this->data()->getTypeRegistry()?->get('landing');
        $this->assertNotNull($type);
        $this->data()->saveType($this->app()->container()->get(RecordInput::class)->create($type, ['uuid' => $id, 'sections' => $sections]));
    }

    /**
     * The errors of an API write (RecordInput, then the save) of $sections.
     *
     * @param list<array<string, mixed>> $sections
     * @return array<string, list<string>>
     */
    private function refused(string $id, array $sections): array
    {
        try {
            $this->save($id, $sections);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('the write was saved');
    }

    private function data(): DataManager
    {
        return $this->app()->container()->get(DataManager::class);
    }
}
