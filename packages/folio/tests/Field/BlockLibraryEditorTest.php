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
}
