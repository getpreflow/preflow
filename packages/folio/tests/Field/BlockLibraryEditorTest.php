<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Field;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Testing\ChecksFrameBalance;

/**
 * The starter blocks of preflow/block-library in Folio's editor (0.95): each block's icon is drawn
 * by Folio's sprite, and a block's select options, given as keys of the package's lang files, show
 * in the interface language, as its field labels and help do.
 */
final class BlockLibraryEditorTest extends TestCase
{
    use ChecksFrameBalance;
    use PublishingScaffold;

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\BlockLibrary\\BlockLibraryServiceProvider::class];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\BlockLibrary\\Divider\\Divider::class, \\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\ProseBlock\\ProseBlock::class]];\n");
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    public function test_every_library_block_has_its_icon_in_the_sprite(): void
    {
        $preflow = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/block-library/composer.json'), true)['extra']['preflow'];
        $sprite = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/icons.svg');

        foreach ([...$preflow['blocks'], ...$preflow['blocks-on-request']] as $class) {
            $icon = (new \ReflectionClass($class))->getAttributes(\Preflow\Blocks\Block::class)[0]->newInstance()->icon;
            $this->assertNotNull($icon, $class);
            $this->assertStringContainsString('<symbol id="' . $icon . '" viewBox="0 0 24 24"', $sprite, $class . ': its icon is drawn by Folio\'s sprite');
        }
    }

    /** @return array<string, array{string, list<string>}> */
    public static function languages(): array
    {
        return [
            'English' => ['en', ['Divider', 'Kind', 'Line', 'Space', 'Size', 'Small', 'Medium', 'Large', 'A line shows; a space only adds room.']],
            'German' => ['de', ['Trenner', 'Art', 'Linie', 'Abstand', 'Größe', 'Klein', 'Mittel', 'Groß', 'Eine Linie ist sichtbar; ein Abstand schafft nur Raum.']],
        ];
    }

    /** @param list<string> $texts */
    #[RunInSeparateProcess]
    #[DataProvider('languages')]
    public function test_divider_options_in_the_interface_language(string $locale, array $texts): void
    {
        $this->write('config/folio.php', "<?php\nreturn ['path' => '/folio', 'locale' => " . var_export($locale, true) . "];\n");
        $this->working('post', 'p1', [
            'title' => ['en' => 'Hello'],
            'slug' => ['en' => 'hello'],
            'sections' => [['_uid' => '9a9a9a9a9a9a9a9a', '_block' => 'divider', 'kind' => 'space', 'size' => 'l']],
        ]);

        $response = $this->get('/folio/post/p1/edit');
        $form = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), substr($form, 0, 3000));

        foreach ($texts as $text) {
            $this->assertStringContainsString(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5), $form);
        }
        $this->assertStringNotContainsString('block-library.divider', $form, 'no key shown as a text');
        $this->assertMatchesRegularExpression('~value="space"[^>]*checked|checked[^>]*value="space"|<option value="space" selected~', $form, 'the stored kind is chosen');
    }

    /** A select option labelled by plain text shows as written in the form, next to one labelled by a key (in the interface language). */
    #[RunInSeparateProcess]
    public function test_select_option_labels_given_as_text_show_as_written_in_the_form(): void
    {
        $this->write('config/folio.php', "<?php\nreturn ['path' => '/folio', 'locale' => 'de'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\PrintSizeBlock::class]];\n");
        $this->write('lang/de/site.php', "<?php\nreturn ['blocks' => ['print' => ['large' => 'Großdruck']]];\n");
        $this->working('post', 'p1', [
            'title' => ['en' => 'Hello'],
            'slug' => ['en' => 'hello'],
            'sections' => [['_uid' => '3c3c3c3c3c3c3c3c', '_block' => 'print_size', 'size' => 'l']],
        ]);

        $response = $this->get('/folio/post/p1/edit');
        $form = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), substr($form, 0, 3000));

        $this->assertMatchesRegularExpression('~<option value="s"[^>]*>Small print</option>~', $form, 'a plain label stays as written');
        $this->assertMatchesRegularExpression('~<option value="l"[^>]*selected[^>]*>Großdruck</option>~', $form, 'a key in the interface language, the stored option chosen');
        $this->assertStringNotContainsString('site.blocks.print', $form);
    }

    /** @return array<string, array{string, string}> */
    public static function cardRefusals(): array
    {
        return [
            'English' => ['en', 'A card needs a title, or a link to a page whose title it shows.'],
            'German' => ['de', 'Eine Karte braucht einen Titel oder einen Link auf eine Seite, deren Titel sie zeigt.'],
        ];
    }

    /**
     * The card's rule (preflow/block-library's TitleOrPage) answers with a key of the package's
     * lang files: Folio's form shows its text in the interface language, never the key.
     */
    #[RunInSeparateProcess]
    #[DataProvider('cardRefusals')]
    public function test_card_without_title_or_page_is_refused_in_the_interface_language(string $locale, string $text): void
    {
        $this->write('config/folio.php', "<?php\nreturn ['path' => '/folio', 'locale' => " . var_export($locale, true) . "];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\BlockLibrary\\Cards\\Cards::class, \\Preflow\\BlockLibrary\\Card\\Card::class]];\n");
        $this->writeModel('event', ['label' => 'Events', 'publishing' => false, 'fields' => ['name' => ['type' => 'string'], 'sections' => ['type' => 'blocks']]]);
        $this->working('event', 'e1', ['name' => 'Fair']);
        $cards = '1c1c1c1c1c1c1c1c';
        $card = '2c2c2c2c2c2c2c2c';

        $refused = $this->post('/folio/event/e1', ['name' => 'Fair', 'sections' => [
            '_order' => [$cards],
            $cards => ['_block' => 'cards', 'columns' => '3', 'cards' => ['_order' => [$card], $card => ['_block' => 'card', 'title' => ' ', 'text' => 'No title, no link']]],
        ]]);

        $body = html_entity_decode((string) $refused->getBody(), ENT_QUOTES | ENT_HTML5);
        $this->assertSame(422, $refused->getStatusCode(), substr($body, 0, 3000));
        $this->assertStringContainsString($text, $body);
        $this->assertStringNotContainsString('block-library.card.needs_title', $body, 'no key shown as a text');
        $this->assertNull($this->stored('event', 'e1')->get('sections'), 'nothing saved');
    }

    /**
     * The card's rule judges a write by the records as editors write them (their working copies),
     * whatever the request reads (0.96): a card without a title of its own that links to a page
     * which is still a draft is saved by Folio's form and by the write class (REST, a script, a
     * seed, an import) alike. The site leaves the card out until the page is published.
     */
    public function test_a_card_linking_a_draft_page_gets_one_verdict_through_the_form_and_the_write_class(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\BlockLibrary\\Cards\\Cards::class, \\Preflow\\BlockLibrary\\Card\\Card::class]];\n");
        $this->writeModel('event', ['label' => 'Events', 'publishing' => false, 'fields' => ['name' => ['type' => 'string'], 'sections' => ['type' => 'blocks']]]);
        // p9 has an address and a title in its working copy and was never published.
        $this->working('post', 'p9', ['title' => ['en' => 'Draft only'], 'slug' => ['en' => 'draft-only']]);
        $this->working('event', 'form', ['name' => 'Fair']);
        $this->working('event', 'api', ['name' => 'Fair']);
        $cards = '1c1c1c1c1c1c1c1c';
        $card = '2c2c2c2c2c2c2c2c';

        $response = $this->post('/folio/event/form', ['name' => 'Fair', '_locale' => 'en', 'sections' => [
            '_order' => [$cards],
            $cards => ['_block' => 'cards', 'columns' => '3', 'cards' => ['_order' => [$card], $card => ['_block' => 'card', 'title' => '', 'link' => ['kind' => 'record', 'type' => 'post', 'record' => ['post' => 'p9']]]]],
        ]]);
        $this->assertSame(302, $response->getStatusCode(), substr(html_entity_decode((string) $response->getBody(), ENT_QUOTES | ENT_HTML5), 0, 3000));

        $app = $this->app();
        $dm = $app->container()->get(\Preflow\Data\DataManager::class);
        $dm->saveType($app->container()->get(\Preflow\Data\Records\RecordInput::class)->update($this->stored('event', 'api'), ['sections' => [
            ['_uid' => $cards, '_block' => 'cards', 'columns' => '3', 'cards' => [['_uid' => $card, '_block' => 'card', 'link' => ['kind' => 'record', 'target' => ['type' => 'post', 'id' => 'p9']]]]],
        ]]));

        $linked = static fn (mixed $sections): mixed => (is_string($sections) ? json_decode($sections, true) : $sections)[0]['cards'][0]['link']['target'] ?? null;
        $this->assertSame(['type' => 'post', 'id' => 'p9'], $linked($this->stored('event', 'form')->get('sections')), 'the form saved the card');
        $this->assertSame(['type' => 'post', 'id' => 'p9'], $linked($this->stored('event', 'api')->get('sections')), 'the write class saved it too');
    }
}
