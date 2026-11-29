<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests;

use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Tests\Fixtures\Locales\Figure;
use Preflow\Blocks\Tests\Fixtures\Locales\FigureNote;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\TypeRegistry;

/**
 * Block values resolve like a record's top-level values (since 0.95): a translatable block field's
 * locale map reads with the fallback chain even when it holds a locale the site does not configure
 * (content from a site with one more language, or a language the site dropped); a field that is not
 * translatable is never taken for a map because its keys look like locale codes. The app's content
 * locales are en and de.
 */
final class BlockLocalesTest extends BlocksAppTestCase
{
    private const array PAGE = [
        ['_uid' => 'f1', '_block' => 'figure', 'title' => ['en' => 'Seen', 'xx' => 'Extra'],
            'image' => ['de' => 'asset-7', 'url' => '/media/a.jpg'],
            'notes' => [['_uid' => 'n1', '_block' => 'figure_note', 'text' => ['en' => 'Noted', 'xx' => 'Extra note']]],
            'children' => [['_uid' => 'f2', '_block' => 'figure', 'title' => ['de' => 'Kind', 'en' => 'Child', 'xx' => 'Extra child']]]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . Figure::class . "::class, \\" . FigureNote::class . "::class]];\n");
    }

    public function test_a_translatable_block_field_with_a_locale_the_site_lacks_renders_its_text(): void
    {
        $html = $this->render('{{ blocks(page) }}', ['page' => self::PAGE]);

        $this->assertStringContainsString('[Seen]', $html);
        $this->assertStringContainsString('<i>Noted</i>', $html, 'a data-only block its parent prints');
        $this->assertStringContainsString('[Child]', $html, 'a child block rendered by blocks() in the template');
        $this->assertStringNotContainsString('Extra', $html);
    }

    public function test_the_fallback_chain_applies_inside_blocks(): void
    {
        $html = $this->render('{{ blocks(page) }}', ['page' => self::PAGE], 'de');

        $this->assertStringContainsString('[Seen]', $html, 'no German title: the English one');
        $this->assertStringContainsString('[Kind]', $html);
    }

    public function test_a_value_that_is_no_locale_map_stays_as_stored(): void
    {
        $html = $this->render('{{ blocks(page) }}', ['page' => self::PAGE]);

        $this->assertStringContainsString('{"de":"asset-7","url":"\/media\/a.jpg"}', $html);
    }

    public function test_the_registry_localizes_blocks_by_their_fields(): void
    {
        $registry = $this->app()->container()->get(BlockRegistry::class);

        $out = $registry->localized(self::PAGE, new Locales(['en', 'de'], 'en'), 'de');

        $this->assertSame('Seen', $out[0]['title']);
        $this->assertSame(['de' => 'asset-7', 'url' => '/media/a.jpg'], $out[0]['image']);
        $this->assertSame('Noted', $out[0]['notes'][0]['text']);
        $this->assertSame('Kind', $out[0]['children'][0]['title']);
        $this->assertSame(
            [['_uid' => 'u1', '_block' => 'unknown', 'title' => ['en' => 'Kept', 'xx' => 'as is']]],
            $registry->localized([['_uid' => 'u1', '_block' => 'unknown', 'title' => ['en' => 'Kept', 'xx' => 'as is']]], new Locales(['en', 'de'], 'en'), 'en'),
            'an unknown block: no field to go by, only maps of configured locales resolve',
        );
    }

    public function test_record_block_field_with_unknown_locale_keeps_text(): void
    {
        // A record's blocks field read through LocalizedRecord reads a non-translatable block text as
        // localizedBlock does: a blocks field is a list, never a locale map, so {en, xx} stays a map.
        $this->write('models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['sections' => ['type' => 'blocks']],
        ]));
        $locales = new Locales(['en', 'de'], 'en');
        $block = ['_uid' => 'f1', '_block' => 'figure', 'caption' => ['en' => 'A', 'xx' => 'B'], 'title' => ['en' => 'T']];
        $record = DynamicRecord::fromArray((new TypeRegistry($this->dir . '/models', $locales))->get('page'), ['uuid' => 'p1', 'sections' => [$block]]);

        $read = $record->localized('en')->get('sections');
        $byBlock = $this->app()->container()->get(BlockRegistry::class)->localizedBlock($block, $locales, 'en');

        $this->assertSame(['en' => 'A', 'xx' => 'B'], $read[0]['caption']);
        $this->assertSame($byBlock['caption'], $read[0]['caption'], 'as localizedBlock gives it');
    }
}
