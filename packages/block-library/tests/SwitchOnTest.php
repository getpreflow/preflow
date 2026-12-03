<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\BlockLibrary\BlockLibraryServiceProvider;
use Preflow\Blocks\BlockConfigException;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\BlocksServiceProvider;
use Preflow\Fields\FieldsServiceProvider;
use Preflow\Media\MediaServiceProvider;

/**
 * Installing the package registers columns only; config/blocks.php 'packages' switches the starter
 * blocks on. Switched on, they need FieldsServiceProvider and MediaServiceProvider (Folio lists
 * both); without one the boot is refused naming the provider to add, or how to switch them off.
 */
final class SwitchOnTest extends BlockLibraryAppTestCase
{
    private const string NEEDS = 'The blocks of preflow/block-library are switched on (config/blocks.php packages) and need the template functions of %s; add %s to config/providers.php (a site with Folio has them already), or remove "preflow/block-library" from config/blocks.php packages to switch them off.';

    public function test_installed_registers_columns_only(): void
    {
        $this->install();
        $this->write('config/blocks.php', "<?php\nreturn [];\n");

        $this->assertSame(['columns'], array_keys($this->app()->container()->get(BlockRegistry::class)->all()));
    }

    public function test_switched_on_registers_the_starter_blocks(): void
    {
        $this->switchOn();

        $keys = array_keys($this->app()->container()->get(BlockRegistry::class)->all());

        $this->assertSame(
            ['hero', 'text', 'quote', 'quotes', 'call_to_action', 'cards', 'card', 'faq', 'faq_item', 'icon_list', 'icon_list_item', 'flip_cards', 'flip_card', 'image', 'gallery', 'video', 'table', 'columns', 'divider', 'section'],
            array_slice($keys, 0, 20),
            'the package\'s order by its groups (content, media, layout); in each, always-on, then on request',
        );
        $this->assertSame('note', $keys[array_key_last($keys)], 'config/blocks.php classes after the packages\'');
    }

    public function test_except_leaves_single_blocks_out(): void
    {
        $this->switchOn("['except' => ['quote']]");

        $registry = $this->app()->container()->get(BlockRegistry::class);
        $this->assertNull($registry->get('quote'));
        $this->assertNotNull($registry->get('text'));
        $this->assertNotNull($registry->get('columns'));
    }

    public function test_installed_but_off_needs_no_provider(): void
    {
        $this->install();
        $this->write('config/blocks.php', "<?php\nreturn [];\n");
        $this->providers([BlocksServiceProvider::class, BlockLibraryServiceProvider::class]);

        $this->assertSame(['columns'], array_keys($this->app()->container()->get(BlockRegistry::class)->all()), 'booted without fields and media');
    }

    public function test_every_starter_block_left_out_needs_no_provider(): void
    {
        $keys = [];
        foreach (self::composer()['extra']['preflow']['blocks-on-request'] as $class) {
            $keys[] = (new \ReflectionClass($class))->getAttributes(\Preflow\Blocks\Block::class)[0]->newInstance()->key;
        }
        $this->switchOn("['except' => " . var_export($keys, true) . ']', [BlocksServiceProvider::class, BlockLibraryServiceProvider::class]);

        $this->assertSame(['columns', 'note'], array_keys($this->app()->container()->get(BlockRegistry::class)->all()));
    }

    public function test_switched_on_without_media_provider_is_refused(): void
    {
        $this->switchOn('true', [BlocksServiceProvider::class, FieldsServiceProvider::class, BlockLibraryServiceProvider::class]);

        $this->assertRefused(sprintf(self::NEEDS, 'preflow/media', '\\Preflow\\Media\\MediaServiceProvider::class'));
    }

    public function test_switched_on_without_fields_provider_is_refused(): void
    {
        $this->switchOn('true', [BlocksServiceProvider::class, MediaServiceProvider::class, BlockLibraryServiceProvider::class]);

        $this->assertRefused(sprintf(self::NEEDS, 'preflow/fields', '\\Preflow\\Fields\\FieldsServiceProvider::class'));
    }

    public function test_switched_on_without_both_names_both(): void
    {
        $this->switchOn('true', [BlocksServiceProvider::class, BlockLibraryServiceProvider::class]);

        $this->assertRefused(sprintf(self::NEEDS, 'preflow/fields and preflow/media', '\\Preflow\\Fields\\FieldsServiceProvider::class and \\Preflow\\Media\\MediaServiceProvider::class'));
    }

    public function test_the_order_in_providers_does_not_matter(): void
    {
        $this->switchOn('true', [BlockLibraryServiceProvider::class, MediaServiceProvider::class, BlocksServiceProvider::class, FieldsServiceProvider::class]);

        $this->assertNotNull($this->app()->container()->get(BlockRegistry::class)->get('text'));
    }

    private function assertRefused(string $message): void
    {
        try {
            $this->app();
            $this->fail('the app booted');
        } catch (BlockConfigException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
