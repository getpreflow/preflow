<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Field;

use PHPUnit\Framework\TestCase;
use Preflow\Data\Locales;
use Preflow\Folio\Field\FieldContext;
use Preflow\Folio\Field\FieldTypeRegistry;
use Preflow\Folio\Tests\Support\PublishingScaffold;

/**
 * The section block of preflow/block-library in Folio's editor (0.100): its background select lists
 * "none" and the variants the site names in config/blocks.php 'section_backgrounds', which the
 * block library fills in through the core's BlockFieldConfigSources. Folio's select draws them as
 * any options, with no code of its own for it.
 */
final class SectionBackgroundOptionsTest extends TestCase
{
    use PublishingScaffold;

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\BlockLibrary\\BlockLibraryServiceProvider::class];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\BlockLibrary\\Section\\Section::class], 'section_backgrounds' => ['cream' => 'Cream', 'dark' => 'Dark']];\n");
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    public function test_the_section_cards_background_select_lists_the_configured_variants(): void
    {
        $html = $this->app()->container()->get(FieldTypeRegistry::class)->get('blocks')->renderEditor(new FieldContext(
            name: 'sections',
            label: 'Sections',
            value: [['_uid' => 'aaaaaaaaaaaaaaaa', '_block' => 'section', 'title' => ['en' => 'About'], 'background' => 'cream']],
            config: [],
            locale: 'en',
            locales: Locales::single('en'),
        ));

        // Three options with a default: Folio's segmented choice (real radios), one per option.
        $choice = substr($html, (int) strpos($html, 'name="sections[aaaaaaaaaaaaaaaa][background]"') - 200);
        $choice = substr($choice, 0, (int) strpos($choice, '</fieldset>'));
        preg_match_all('#<input type="radio" name="sections\[aaaaaaaaaaaaaaaa\]\[background\]" value="([a-z]+)"( checked)?><span>([^<]*)</span>#', $choice, $m, PREG_SET_ORDER);
        $this->assertSame(['none', 'cream', 'dark'], array_column($m, 1), '"none", then the variants in the config\'s order');
        $this->assertSame(['Cream', 'Dark'], [$m[1][3] ?? null, $m[2][3] ?? null], 'labelled as the config names them');
        $this->assertSame(' checked', $m[1][2] ?? null, 'the stored variant chosen');
    }
}
