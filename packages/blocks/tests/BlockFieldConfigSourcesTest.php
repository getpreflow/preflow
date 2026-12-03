<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests;

use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockFieldConfigSources;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Tests\Fixtures\Checks\Section;
use Preflow\Blocks\Tests\Fixtures\Checks\SectionQuote;
use Preflow\Blocks\Tests\Fixtures\ConfigSources\SizesProvider;
use Preflow\Core\Application;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\TypeRegistry;
use Preflow\Validation\ValidationException;

/**
 * A package fills a block field's config from the site's config (BlockFieldConfigSources, since
 * 0.100): applied each time the registry is built and each time it is read from the cache or the
 * boot manifest, so a change of the config shows without clearing a cache, in the core checks too.
 */
final class BlockFieldConfigSourcesTest extends BlocksAppTestCase
{
    private const A = 'aaaaaaaaaaaaaaaa';

    public function test_a_source_fills_the_fields_config_and_leaves_the_others(): void
    {
        $sources = new BlockFieldConfigSources();
        $sources->add('section', 'size', static fn (array $config, BlockDefinition $block): array => ['options' => ['m' => 'Medium']] + $config);
        $registry = new BlockRegistry([Section::class, SectionQuote::class]);

        $filled = $registry->withFieldConfigs($sources);

        $this->assertSame(['m' => 'Medium'], $filled->get('section')?->fields['size']->config['options']);
        $this->assertSame(['s' => 'Small', 'l' => 'Large'], $registry->get('section')?->fields['size']->config['options'], 'the registry it came from is unchanged');
        $this->assertSame($registry->get('section')?->fields['kind'], $filled->get('section')?->fields['kind'], 'another field: as declared');
        $this->assertSame($registry->get('section_quote'), $filled->get('section_quote'), 'another block: as declared');
        $this->assertSame($registry, $registry->withFieldConfigs(new BlockFieldConfigSources()), 'no sources: the same registry');
    }

    public function test_the_config_change_shows_without_clearing_the_cache(): void
    {
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Blocks', 'debug' => 0, 'engine' => 'twig', 'key' => 'blocks-app-test-key-0123456789abcdef'];\n");
        $this->write('config/providers.php', "<?php\nreturn [\\" . SizesProvider::class . "::class, \\Preflow\\Blocks\\BlocksServiceProvider::class];\n");
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['sections' => ['type' => 'blocks']],
        ]));
        $blocksConfig = fn (array $sizes) => $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . Section::class . "::class, \\" . SectionQuote::class . "::class], 'sizes' => " . var_export($sizes, true) . "];\n");

        $blocksConfig(['m' => 'Medium']);
        $first = $this->boot();
        $this->assertSame(['m' => 'Medium'], $first->container()->get(BlockRegistry::class)->get('section')?->fields['size']->config['options'], 'built');
        $this->assertSame([], $this->sizeErrors($first, 'm'));
        $this->assertSame(['sections.' . self::A . '.size' => ['Must be one of: m.']], $this->sizeErrors($first, 's'), 'the core check sees the filled options');

        $this->assertFileExists($this->dir . '/storage/cache/blocks.cache', 'debug off: the registry is cached (fields as declared)');
        $this->assertStringContainsString('Small', (string) file_get_contents($this->dir . '/storage/cache/blocks.cache'));
        $this->assertStringNotContainsString('Medium', (string) file_get_contents($this->dir . '/storage/cache/blocks.cache'));

        $blocksConfig(['xl' => 'Extra large']);
        $second = $this->boot();
        $this->assertSame(['xl' => 'Extra large'], $second->container()->get(BlockRegistry::class)->get('section')?->fields['size']->config['options'], 'read from the cache, filled again');
        $this->assertSame(['sections.' . self::A . '.size' => ['Must be one of: xl.']], $this->sizeErrors($second, 'm'));
    }

    private function boot(): Application
    {
        $app = Application::create($this->dir);
        $app->boot();

        return $app;
    }

    /** @return array<string, list<string>> */
    private function sizeErrors(Application $app, string $size): array
    {
        $types = $app->container()->get(TypeRegistry::class);
        try {
            $app->container()->get(DataManager::class)->validate(DynamicRecord::fromArray($types->get('page'), ['uuid' => 'p1', 'sections' => [['_uid' => self::A, '_block' => 'section', 'title' => ['en' => 'Hello'], 'size' => $size]]]));
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return [];
    }
}
