<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Data\Migration\MigrationRegistry;

/**
 * A temp app with the analytics provider on SQLite (no Folio). config/analytics.php is written
 * only when a test calls analytics(); without it analytics is off.
 */
abstract class AnalyticsAppTestCase extends TestCase
{
    protected string $dir;
    private ?Application $app = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/analytics_app_' . bin2hex(random_bytes(4));
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Analytics', 'debug' => 1, 'engine' => 'twig', 'key' => 'analytics-app-test-key-0123456789abcdef', 'url' => 'https://example.test', 'timezone' => 'Europe/Zurich'];\n");
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Analytics\\AnalyticsServiceProvider::class];\n");
        $this->write('config/data.php', "<?php\nreturn " . var_export([
            'default' => 'sqlite',
            'drivers' => [
                'sqlite' => ['path' => $this->dir . '/storage/app.sqlite'],
                'json' => ['path' => $this->dir . '/storage/data'],
            ],
        ], true) . ";\n");
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    protected function write(string $rel, string $content): void
    {
        $path = $this->dir . '/' . $rel;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);
    }

    /** @param array<string, mixed> $config config/analytics.php */
    protected function analytics(array $config): void
    {
        $this->write('config/analytics.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    }

    protected function app(): Application
    {
        if ($this->app !== null) {
            return $this->app;
        }
        $app = Application::create($this->dir);
        $this->beforeBoot($app);
        $app->boot();

        return $this->app = $app;
    }

    /** A test's own providers, middleware and settings, before the app boots. */
    protected function beforeBoot(Application $app): void
    {
    }

    /** Runs the package's migration step, as `preflow migrate` does. */
    protected function migrate(): void
    {
        $steps = $this->app()->container()->get(MigrationRegistry::class)->steps();
        $this->assertArrayHasKey('analytics.tables', $steps);
        $steps['analytics.tables']();
    }
}
