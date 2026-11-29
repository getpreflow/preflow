<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Preflow\BlockLibrary\BlockLibraryServiceProvider;
use Preflow\BlockLibrary\Columns\Columns;
use Preflow\BlockLibrary\Tests\Fixtures\Note\Note;
use Preflow\Blocks\BlocksServiceProvider;
use Preflow\Core\Application;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\SystemClock;
use Preflow\Fields\FieldsServiceProvider;
use Preflow\Media\MediaLibrary;
use Preflow\Media\MediaServiceProvider;
use Preflow\View\TemplateEngineInterface;

/**
 * A temp app without Folio that lists BlocksServiceProvider and BlockLibraryServiceProvider, as a
 * site does: content locales en and de, the blocks "columns" and "note" (Fixtures\Note) in
 * config/blocks.php (the test app has no Composer metadata, so extra.preflow.blocks is not read).
 *
 * switchOn() makes it a site that installed the package and switched its blocks on: the package's
 * own composer.json entry in vendor/composer/installed.json, config/blocks.php 'packages', and the
 * providers the blocks need (FieldsServiceProvider, MediaServiceProvider).
 */
abstract class BlockLibraryAppTestCase extends TestCase
{
    protected string $dir;
    private ?Application $app = null;

    /** @var array<string, string> images made by withImages(), by name */
    private array $images = [];

    /** Twig or Blade. */
    protected string $engine = 'twig';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/block_library_app_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/app', 0777, true);
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Block library', 'debug' => 1, 'engine' => '" . $this->engine . "', 'key' => 'block-library-test-key-0123456789abcdef'];\n");
        $this->providers([BlocksServiceProvider::class, BlockLibraryServiceProvider::class]);
        $this->write('config/i18n.php', "<?php\nreturn ['default' => 'en', 'available' => ['en', 'de'], 'fallback' => 'en', 'url_strategy' => 'prefix'];\n");
        $this->blocksConfig();
    }

    protected function tearDown(): void
    {
        Contexts::reset();
        $this->remove($this->dir);
    }

    /**
     * The package installed (its real composer.json name and extra in vendor/composer/installed.json)
     * and switched on: config/blocks.php 'packages' => ['preflow/block-library' => $value] (PHP
     * source, such as "true" or "['except' => ['quote']]") with the note block, and $providers.
     *
     * @param list<class-string> $providers
     */
    protected function switchOn(string $value = 'true', array $providers = [BlocksServiceProvider::class, FieldsServiceProvider::class, MediaServiceProvider::class, BlockLibraryServiceProvider::class]): void
    {
        $this->install();
        $this->providers($providers);
        // A site's storage (no types): the data package's field kinds describe the block fields' values.
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . Note::class . "::class], 'packages' => ['preflow/block-library' => " . $value . "]];\n");
    }

    /** The package installed, nothing switched on: its composer.json entry in vendor/composer/installed.json. */
    protected function install(): void
    {
        $this->write('vendor/composer/installed.json', (string) json_encode(['packages' => [['install-path' => dirname(__DIR__)] + self::composer()]]));
    }

    /** @return array<string, mixed> the package's composer.json */
    protected static function composer(): array
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

        return is_array($composer) ? $composer : [];
    }

    /**
     * Every block class the package declares: extra.preflow.blocks, then extra.preflow.blocks-on-request.
     *
     * @return list<class-string>
     */
    protected static function libraryBlocks(): array
    {
        $preflow = self::composer()['extra']['preflow'] ?? [];

        return [...($preflow['blocks'] ?? []), ...($preflow['blocks-on-request'] ?? [])];
    }

    /** The app renders with $engine from now on (a new app on the same files). */
    protected function useEngine(string $engine): void
    {
        $this->engine = $engine;
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Block library', 'debug' => 1, 'engine' => '" . $engine . "', 'key' => 'block-library-test-key-0123456789abcdef'];\n");
        Contexts::reset();
        $this->app = null;
    }

    /** @param list<class-string> $providers */
    protected function providers(array $providers): void
    {
        $this->write('config/providers.php', "<?php\nreturn [" . implode(', ', array_map(static fn (string $class): string => '\\' . $class . '::class', $providers)) . "];\n");
    }

    /** config/blocks.php with the columns and note blocks and $more keys (column_layouts, column_blocks). */
    protected function blocksConfig(string $more = ''): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . Columns::class . '::class, \\' . Note::class . "::class]" . ($more !== '' ? ', ' . $more : '') . "];\n");
    }

    protected function write(string $rel, string $content): void
    {
        $path = $this->dir . '/' . $rel;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);
    }

    protected function app(): Application
    {
        if ($this->app === null) {
            $this->app = Application::create($this->dir);
            $this->app->boot();
        }

        return $this->app;
    }

    /**
     * $template (a file name in the app's directory, written with $source) rendered as a visitor's
     * page in $locale.
     *
     * @param array<string, mixed> $context
     */
    protected function render(string $template, string $source, array $context = [], string $locale = 'en'): string
    {
        $this->write($template, $source);

        return Contexts::run(
            RenderContext::fromRequest(new ServerRequest('GET', '/'), $this->app()->site(), new SystemClock())->in($locale),
            fn (): string => $this->app()->container()->get(TemplateEngineInterface::class)->render($template, $context),
        );
    }

    /**
     * render() as a live preview renders: the purpose Preview, reading the working copies (drafts)
     * of publishing types, as Folio's preview does.
     *
     * @param array<string, mixed> $context
     */
    protected function renderPreview(string $template, string $source, array $context = [], string $locale = 'en'): string
    {
        $this->write($template, $source);

        return Contexts::run(
            RenderContext::fromRequest(new ServerRequest('GET', '/'), $this->app()->site(), new SystemClock())->in($locale)->because(Purpose::Preview)->workingCopies(),
            fn (): string => $this->app()->container()->get(TemplateEngineInterface::class)->render($template, $context),
        );
    }

    /**
     * A type in the app's storage (config/models/<key>.json, JSON storage, id field "uuid").
     *
     * @param array<string, mixed> $config label, fields, publishing, …
     */
    protected function writeModel(string $key, array $config): void
    {
        $this->write('config/models/' . $key . '.json', (string) json_encode(['key' => $key, 'table' => $key, 'storage' => 'json', 'id_field' => 'uuid'] + $config));
    }

    /**
     * A columns block with $layout and $areas (area name => note titles), uids from the titles.
     *
     * @param array<string, list<string>> $areas
     * @return array<string, mixed>
     */
    protected static function columns(string $uid, ?string $layout, array $areas): array
    {
        $map = [];
        foreach ($areas as $name => $titles) {
            $map[$name] = array_map(static fn (string $title): array => ['_uid' => $title, '_block' => 'note', 'title' => ['en' => $title, 'de' => $title . '-de']], $titles);
        }

        return ['_uid' => $uid, '_block' => 'columns', 'columns' => ['layout' => $layout, 'areas' => $map]];
    }

    /**
     * An image in the app's media library (a PNG of $width × $height, imported as $name.png) with
     * $alt (locale => text); its id.
     *
     * @param array<string, string> $alt
     */
    protected function image(string $name, array $alt = [], int $width = 640, int $height = 480): string
    {
        $file = $this->dir . '/' . $name . '.png';
        $image = imagecreatetruecolor($width, $height);
        imagepng($image, $file);
        $library = $this->app()->container()->get(MediaLibrary::class);
        $asset = $library->importFile($file, $name . '.png', null);
        if ($alt !== []) {
            $library->update($asset->id, ['alt' => $alt]);
        }
        unlink($file);

        return $asset->id;
    }

    /**
     * $value with each "asset:<name>" text replaced by the id of an image named so (made once per
     * name, alt text "<name>" in English and "<name>-de" in German, none for "noalt…"), so a data provider's rows
     * can name images before the app exists.
     */
    protected function withImages(mixed $value): mixed
    {
        if (is_string($value) && str_starts_with($value, 'asset:')) {
            $name = substr($value, strlen('asset:'));

            // A name starting with "noalt" makes an image without alt text.
            return $this->images[$name] ??= $this->image($name, str_starts_with($name, 'noalt') ? [] : ['en' => $name, 'de' => $name . '-de']);
        }
        if (!is_array($value)) {
            return $value;
        }

        return array_map($this->withImages(...), $value);
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }
}
