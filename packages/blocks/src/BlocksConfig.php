<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Blocks\Layouts\LayoutConfigException;
use Preflow\Core\Application;

/**
 * config/blocks.php (a missing file means the defaults):
 *
 *   'classes'    block classes to register besides app/Components and app/Blocks
 *   'packages'   (since 0.95) installed packages whose blocks the site switches on, by name:
 *                ['preflow/block-library' => true] registers the blocks the package offers on request
 *                (composer.json extra.preflow.blocks-on-request) besides its always-on ones
 *                (extra.preflow.blocks, registered by installing it); ['preflow/block-library' =>
 *                ['except' => ['gallery']]] all of them but the keys listed, always-on ones included.
 *                A package not listed keeps its always-on blocks only. A site block with a package
 *                block's key replaces it (BlockRegistry::replaced()).
 *   'layouts'    page layout classes (#[Layout]) to register besides app/Layouts
 *   'max_depth'  how many levels of blocks there are in all (a field's blocks are level 1, the blocks
 *                in their blocks fields level 2, …), default 4; the editor enforces it, rendering notes it
 *   'cache_path' where blocks.cache and layouts.cache is kept when debug is off: storage/cache, or a path
 *                (absolute, or relative to the project root)
 */
final readonly class BlocksConfig
{
    public const int DEFAULT_MAX_DEPTH = 4;

    /**
     * @param list<class-string> $classes
     * @param list<class-string> $layouts page layout classes (since 0.92)
     * @param array<string, true|array{except: list<string>}> $packages config/blocks.php 'packages' (since 0.95): the installed
     *                                                                   packages whose blocks the site switches on
     */
    public function __construct(
        public array $classes = [],
        public int $maxDepth = self::DEFAULT_MAX_DEPTH,
        public string $cacheFile = '',
        public array $layouts = [],
        public string $layoutsCacheFile = '',
        public array $packages = [],
    ) {}

    public static function fromApp(Application $app): self
    {
        $config = $app->configFile('blocks');
        $config = is_array($config) ? $config : [];
        $cachePath = $config['cache_path'] ?? null;

        $dir = self::cacheDir($app, is_string($cachePath) ? $cachePath : null);

        return new self(
            array_values(array_unique((array) ($config['classes'] ?? []))),
            (int) ($config['max_depth'] ?? self::DEFAULT_MAX_DEPTH),
            $dir . '/blocks.cache',
            self::layoutClasses($config['layouts'] ?? []),
            $dir . '/layouts.cache',
            self::packages($config['packages'] ?? []),
        );
    }

    /**
     * config/blocks.php 'packages' (since 0.95), each value true or ['except' => [block keys]]; any
     * other shape is refused naming what to write. Whether each package is installed and has the
     * keys is checked when the registry is built (BlocksServiceProvider).
     *
     * @return array<string, true|array{except: list<string>}>
     * @throws BlockConfigException
     */
    private static function packages(mixed $declared): array
    {
        if (!is_array($declared)) {
            throw new BlockConfigException("config/blocks.php 'packages' must be an array of package names, such as ['preflow/block-library' => true].");
        }
        $packages = [];
        foreach ($declared as $name => $value) {
            if (!is_string($name)) {
                $shown = is_string($value) ? $value : '<package name>';
                throw new BlockConfigException("config/blocks.php packages lists \"{$shown}\" without a value; write '{$shown}' => true.");
            }
            if ($value === true) {
                $packages[$name] = true;
                continue;
            }
            $except = is_array($value) && array_keys($value) === ['except'] ? $value['except'] : null;
            if (!is_array($except) || !array_is_list($except) || array_filter($except, static fn (mixed $key): bool => !is_string($key) || $key === '') !== []) {
                $shown = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($value === false) {
                    // false has no meaning of its own: a package the site does not list stays off.
                    throw new BlockConfigException("config/blocks.php packages \"{$name}\" is false; leave the entry out to keep its blocks off (its always-on ones stay on), or write true to switch them on, or ['except' => ['<block key>']] to leave some out.");
                }
                throw new BlockConfigException("config/blocks.php packages \"{$name}\" is " . ($shown !== false ? $shown : get_debug_type($value))
                    . "; write true to switch its blocks on, or ['except' => ['<block key>']] to leave some out.");
            }
            $packages[$name] = ['except' => array_values(array_filter($except, 'is_string'))];
        }

        return $packages;
    }

    /**
     * config/blocks.php 'layouts' as class names; a name that is not a class is refused, as a
     * package's extra.preflow.layouts is.
     *
     * @return list<class-string>
     */
    private static function layoutClasses(mixed $declared): array
    {
        $classes = [];
        foreach ((array) $declared as $class) {
            $class = is_string($class) ? ltrim($class, '\\') : '';
            if ($class === '' || !class_exists($class)) {
                throw new LayoutConfigException("config/blocks.php 'layouts' lists " . ($class !== '' ? "{$class}, which is not a class" : 'a value that is not a class name') . '.');
            }
            $classes[] = $class;
        }

        return array_values(array_unique($classes));
    }

    private static function cacheDir(Application $app, ?string $path): string
    {
        $path = rtrim(trim((string) $path), '/\\');
        if ($path === '') {
            return $app->basePath('storage/cache');
        }
        $absolute = str_starts_with($path, '/') || preg_match('~^[A-Za-z]:~', $path) === 1;

        return $absolute ? $path : $app->basePath($path);
    }
}
