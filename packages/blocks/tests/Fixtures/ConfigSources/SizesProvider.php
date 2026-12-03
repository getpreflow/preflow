<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\ConfigSources;

use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockFieldConfigSources;
use Preflow\Blocks\Tests\Fixtures\Checks\Section;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;

/**
 * A package's provider: the section block's "size" select takes its options from config/blocks.php
 * 'sizes' (a value => label map), read each time the registry is built or loaded.
 */
final class SizesProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        $app = $container->get(Application::class);
        if (!$container->bound(BlockFieldConfigSources::class)) {
            $container->instance(BlockFieldConfigSources::class, new BlockFieldConfigSources());
        }
        $container->get(BlockFieldConfigSources::class)->add('section', 'size', static function (array $config, BlockDefinition $block) use ($app): array {
            if ($block->class !== Section::class) {
                return $config;
            }
            $blocks = $app->configFile('blocks');
            $sizes = is_array($blocks) && is_array($blocks['sizes'] ?? null) ? $blocks['sizes'] : [];

            return ['options' => $sizes] + $config;
        });
    }
}
