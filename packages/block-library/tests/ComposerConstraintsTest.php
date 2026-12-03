<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use PHPUnit\Framework\TestCase;

/**
 * "^0.92.0 || @dev" in require matches any version (@dev is anything), so only "conflict" keeps
 * Composer from pairing the block library with a release that lacks the APIs it calls:
 * Since 0.92.0 (the package's first release): blocks 0.92.0 (AreaLayoutSets, AreasValue and the
 * areas field the columns block's columns are). Components, core, i18n and view 0.91.0: the
 * release before it, raised with the package (BlockComponent's base, the service provider and
 * Application::configFile(), Translator::addDefaultsIfMissing() with a scope, AssetCollector).
 * Since 0.95.0: blocks 0.95.0 (#[Block(nested: true)], which card and faq_item carry; BlocksConfig::$packages and
 * extra.preflow.blocks-on-request, with which a site switches the library's blocks on); fields 0.95.0 and media 0.94.0 (the starter blocks' link, embed and table helpers,
 * media_image() and media_url(), raised to the release's constraint with it; fields' RecordTitles,
 * which the cards block asks for a linked record's title). It also names in
 * composer.json extra.preflow.blocks the class BlocksServiceProvider registers when the package is
 * installed, and in extra.preflow.blocks-on-request those it registers when a site switches the
 * package on (config/blocks.php 'packages').
 * Since 0.96.0: blocks 0.96.0 (BlockRuleSources, through which the card's rule is given);
 * validation 0.96.0 (Blank, the one definition of blank text; Message's English for a key of
 * another group); data 0.95.0, the
 * release blocks 0.95.0 requires, named since the card's rule reads the content locales (Locales)
 * and the block fields' definitions (TypeFieldDefinition) itself; fields 0.96.0 (RecordsAsWritten,
 * through which the card's rule reads a linked record as written).
 * Since 0.100.0: blocks 0.100.0 (Menu\MenuSection and Menu\Anchors, which the section block implements
 * and uses; a blocks field's "except", with which it leaves itself out; BlockFieldConfigSources, which
 * fills its background options from config/blocks.php); fields 0.100.0 (IconSets, which draws the icon
 * list's icons).
 * Since 0.102.0: blocks 0.102.0 (BlockRenderer::markOf(), with which the icon list, cards, flip cards and
 * FAQ mark their entries for click-to-edit).
 */
final class ComposerConstraintsTest extends TestCase
{
    public function test_conflicts_with_releases_before_the_apis_it_calls(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

        $this->assertSame([
            'preflow/blocks' => '<0.102.0',
            'preflow/components' => '<0.91.0',
            'preflow/core' => '<0.91.0',
            'preflow/data' => '<0.95.0',
            'preflow/fields' => '<0.100.0',
            'preflow/i18n' => '<0.91.0',
            'preflow/media' => '<0.94.0',
            'preflow/validation' => '<0.96.0',
            'preflow/view' => '<0.91.0',
        ], $composer['conflict'] ?? null);
        foreach ($composer['conflict'] as $package => $below) {
            $this->assertSame('^' . substr($below, 1) . ' || @dev', $composer['require'][$package] ?? null, $package);
        }
    }

    public function test_installing_the_package_registers_its_blocks_and_texts(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

        $this->assertSame(['Preflow\\BlockLibrary\\Columns\\Columns'], $composer['extra']['preflow']['blocks'] ?? null, 'always on: installing the package is enough');
        $this->assertSame([
            'Preflow\\BlockLibrary\\Hero\\Hero',
            'Preflow\\BlockLibrary\\Text\\Text',
            'Preflow\\BlockLibrary\\Image\\Image',
            'Preflow\\BlockLibrary\\Gallery\\Gallery',
            'Preflow\\BlockLibrary\\Quote\\Quote',
            'Preflow\\BlockLibrary\\Quotes\\Quotes',
            'Preflow\\BlockLibrary\\Divider\\Divider',
        ], array_slice($composer['extra']['preflow']['blocks-on-request'] ?? [], 0, 7), 'on request: a site lists the package in config/blocks.php packages');
        $this->assertSame(['block-library' => ['path' => 'lang', 'scope' => 'public']], $composer['extra']['preflow']['translations'] ?? null);
        foreach ([...$composer['extra']['preflow']['blocks'], ...$composer['extra']['preflow']['blocks-on-request']] as $class) {
            $this->assertTrue(class_exists($class), $class);
        }
    }
}
