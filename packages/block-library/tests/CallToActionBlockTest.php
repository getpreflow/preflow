<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\Describe\ContentDescription;
use Preflow\Data\DataManager;
use Preflow\Data\Records\RecordInput;
use Preflow\Data\Records\RecordOutput;

/** The call to action block, switched on in a site without Folio (Twig): a title, a text, a button and, switched on, a second one. */
final class CallToActionBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_fields_labels_and_group(): void
    {
        $cta = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['call_to_action']), true);

        $this->assertSame(['block-library.call_to_action.label', 'block-library.groups.content', 'block-library.call_to_action.description', 'call-to-action'], [$cta['label'], $cta['group'], $cta['description'], $cta['icon']]);
        $shape = static fn (array $field): array => [$field['type'], $field['label'], $field['translatable'], $field['required']];
        $this->assertSame([
            'title' => ['string', 'block-library.call_to_action.fields.title.label', true, true],
            'text' => ['text', 'block-library.call_to_action.fields.text.label', true, false],
            'button' => ['link', 'block-library.call_to_action.fields.button.label', false, true],
            'has_second' => ['boolean', 'block-library.call_to_action.fields.has_second.label', false, false],
            'second_button' => ['link', 'block-library.call_to_action.fields.second_button.label', false, false],
        ], array_map($shape, $cta['fields']));
        $this->assertSame(['field' => 'has_second', 'in' => [true]], $cta['fields']['second_button']['config']['show_when']);
    }

    public function test_renders_title_text_and_both_buttons(): void
    {
        $page = [self::cta('c1', true)];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]);

        $this->assertMatchesRegularExpression(
            '#^<main><div id="CallToAction-[0-9a-f]+-c1"><div class="pf-call-to-action"><div class="pf-call-to-action__body">'
            . '<h2 class="pf-call-to-action__title">Join &lt;us&gt;</h2>'
            . "<p class=\"pf-call-to-action__text\">Meet the team.\nEvery Friday.</p><p class=\"pf-call-to-action__text\">Bring a friend.</p></div>"
            . '<p class="pf-call-to-action__actions"><a class="pf-call-to-action__button" href="/join">Sign up</a>'
            . '<a class="pf-call-to-action__button pf-call-to-action__button--second" href="https://example.org/faq" target="_blank" rel="noopener noreferrer">Questions</a></p>'
            . '</div>\s*</div></main>$#',
            $html,
        );

        $de = $this->render('de.twig', '{{ blocks(page) }}', ['page' => $page], 'de');
        $this->assertStringContainsString('<h2 class="pf-call-to-action__title">Mach mit</h2><p class="pf-call-to-action__text">Triff das Team.</p></div>', $de);
        $this->assertStringContainsString('>Anmelden</a>', $de);
        $this->assertStringContainsString('>Fragen</a>', $de);
    }

    public function test_second_button_only_when_switched_on_and_kept_when_off(): void
    {
        $this->writeModel('landing', ['label' => 'Landings', 'fields' => ['sections' => ['type' => 'blocks']]]);
        $data = $this->app()->container()->get(DataManager::class);
        $input = $this->app()->container()->get(RecordInput::class);
        $type = $data->getTypeRegistry()?->get('landing');
        $this->assertNotNull($type);

        $data->saveType($input->create($type, ['uuid' => 'l1', 'sections' => [self::cta('0123456789abcdef', true)]]));
        // The editor switches the second button off: the form still holds (and sends) the value of
        // the field it hides, and the write keeps it (a block in a list is written whole).
        $data->saveType($input->update($data->findType('landing', 'l1') ?? throw new \RuntimeException('not saved'), ['sections' => [self::cta('0123456789abcdef', false)]]));

        $stored = $data->findType('landing', 'l1')?->get('sections');
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $this->assertIsArray($stored);
        $this->assertFalse($stored[0]['has_second']);
        $this->assertSame('https://example.org/faq', $stored[0]['second_button']['target'] ?? null, 'the hidden second button keeps its stored value');

        $html = $this->render('off.twig', '{{ blocks(page) }}', ['page' => $stored]);
        $this->assertStringContainsString('>Sign up</a></p></div>', $html, 'off: the first button alone');
        $this->assertStringNotContainsString('Questions', $html);
        $this->assertStringNotContainsString('pf-call-to-action__button--second', $html);

        $stored[0]['has_second'] = true;
        $this->assertStringContainsString('>Questions</a></p>', $this->render('on.twig', '{{ blocks(page) }}', ['page' => $stored]), 'switched on again: the kept button shows');
    }

    public function test_api_round_trip_keeps_the_hidden_second_button(): void
    {
        $this->writeModel('landing', ['label' => 'Landings', 'fields' => ['sections' => ['type' => 'blocks']]]);
        $data = $this->app()->container()->get(DataManager::class);
        $input = $this->app()->container()->get(RecordInput::class);
        $type = $data->getTypeRegistry()?->get('landing');
        $this->assertNotNull($type);
        // Seeded past RecordInput (an import of what the editor stored while the button was on).
        $data->saveType(\Preflow\Data\DynamicRecord::fromArray($type, ['uuid' => 'l1', 'sections' => [self::cta('0123456789abcdef', false)]]), validate: false);
        $this->assertSame('https://example.org/faq', self::sections($data)[0]['second_button']['target'] ?? null, 'stored while off (seeded)');

        // A client reads the record (the hidden second button reads null) and writes it back unchanged.
        $read = $this->app()->container()->get(RecordOutput::class)->toArray($data->findType('landing', 'l1') ?? throw new \RuntimeException('not saved'));
        $this->assertNull($read['sections'][0]['second_button'], 'the API reads the hidden field as null');
        $data->saveType($input->update($data->findType('landing', 'l1') ?? throw new \RuntimeException('not saved'), ['sections' => $read['sections']]));

        $sections = self::sections($data);
        $this->assertSame('https://example.org/faq', $sections[0]['second_button']['target'] ?? null, 'the round trip keeps the stored button');
        $sections[0]['has_second'] = true;
        $this->assertStringContainsString('>Questions</a></p>', $this->render('on.twig', '{{ blocks(page) }}', ['page' => $sections]), 'switched on again: it shows');
    }

    /** @return list<array<string, mixed>> the stored sections of landing l1 */
    private static function sections(DataManager $data): array
    {
        $stored = $data->findType('landing', 'l1')?->get('sections');
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;

        return is_array($stored) ? array_values($stored) : [];
    }

    public function test_optional_parts_left_out_and_a_block_without_its_button_renders_nothing(): void
    {
        $page = [
            ['_uid' => 'c1', '_block' => 'call_to_action', 'title' => 'Only', 'button' => ['kind' => 'url', 'target' => '/go', 'label' => 'Go']],
            // Switched on, but the second button links nowhere, or has no label: left out.
            ['_uid' => 'c2', '_block' => 'call_to_action', 'title' => 'Two', 'button' => ['kind' => 'url', 'target' => '/go', 'label' => 'Go'], 'has_second' => true, 'second_button' => ['kind' => 'url', 'target' => 'javascript:alert(1)', 'label' => 'X']],
            ['_uid' => 'c3', '_block' => 'call_to_action', 'title' => 'Three', 'button' => ['kind' => 'url', 'target' => '/go', 'label' => 'Go'], 'has_second' => true, 'second_button' => ['kind' => 'url', 'target' => '/more']],
            ['_uid' => 'c4', '_block' => 'call_to_action', 'title' => 'Four', 'button' => ['kind' => 'url', 'target' => '/go', 'label' => 'Go'], 'has_second' => true],
            // The required button missing, nameless or linking nowhere, or no title: nothing renders.
            ['_uid' => 'c5', '_block' => 'call_to_action', 'title' => 'Orphan five'],
            ['_uid' => 'c6', '_block' => 'call_to_action', 'title' => 'Orphan six', 'button' => ['kind' => 'url', 'target' => '/go']],
            ['_uid' => 'c7', '_block' => 'call_to_action', 'title' => 'Orphan seven', 'button' => ['kind' => 'url', 'target' => 'javascript:x', 'label' => 'Go']],
            ['_uid' => 'c8', '_block' => 'call_to_action', 'title' => ' ', 'text' => 'Orphan eight', 'button' => ['kind' => 'url', 'target' => '/go', 'label' => 'Go']],
        ];

        [$html, $head] = explode('<!--head-->', $this->render('page.twig', '{{ blocks(page) }}<!--head-->{{ head() }}', ['page' => $page]));

        foreach (['Only', 'Two', 'Three', 'Four'] as $title) {
            $this->assertStringContainsString('<div class="pf-call-to-action"><div class="pf-call-to-action__body"><h2 class="pf-call-to-action__title">' . $title . '</h2></div><p class="pf-call-to-action__actions"><a class="pf-call-to-action__button" href="/go">Go</a></p></div>', $html, $title);
        }
        $this->assertStringNotContainsString('Orphan', $html);
        $this->assertStringNotContainsString('javascript', $html);
        $this->assertStringNotContainsString('/more', $html);
        $this->assertSame(1, substr_count($head, 'The call to action block (preflow/block-library)'), 'the CSS once for every block');
    }

    /** @return array<string, mixed> a call to action with both buttons, the second switched on or off */
    private static function cta(string $uid, bool $second): array
    {
        return ['_uid' => $uid, '_block' => 'call_to_action',
            'title' => ['en' => 'Join <us>', 'de' => 'Mach mit'],
            'text' => ['en' => "Meet the team.\nEvery Friday.\n\nBring a friend.", 'de' => 'Triff das Team.'],
            'button' => ['kind' => 'url', 'target' => '/join', 'label' => ['en' => 'Sign up', 'de' => 'Anmelden']],
            'has_second' => $second,
            'second_button' => ['kind' => 'url', 'target' => 'https://example.org/faq', 'label' => ['en' => 'Questions', 'de' => 'Fragen'], 'new_tab' => true],
        ];
    }
}
