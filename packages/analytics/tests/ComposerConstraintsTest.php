<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use PHPUnit\Framework\TestCase;

/**
 * "^0.98.0 || @dev" in require matches any version (@dev is anything), so only "conflict" keeps
 * Composer from pairing analytics with a release that lacks the APIs it calls: core 0.98.0 and
 * data 0.98.0 (Driver\SqliteFile, the package's own SQLite file; core's response observers and
 * background work). devtools 0.98.0 carries the analytics:* commands and runs the background work
 * in pages:work; routing 0.59 added Router::compiled(), which the REST routes are built through.
 * preflow/auth stays optional: without it nobody is left out as staff and the REST routes are not
 * registered. matomo/device-detector reads browsers, systems, devices and known bots.
 */
final class ComposerConstraintsTest extends TestCase
{
    public function test_conflicts_with_releases_before_the_apis_it_calls(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

        $this->assertSame('>=8.4', $composer['require']['php'] ?? null);
        $this->assertSame('^0.98.0 || @dev', $composer['require']['preflow/core'] ?? null);
        $this->assertSame('^0.99.3 || @dev', $composer['require']['preflow/data'] ?? null, 'Driver\\MissingTable since 0.99.3');
        $this->assertSame('^6.4', $composer['require']['matomo/device-detector'] ?? null);
        $this->assertSame('^0.98.0 || @dev', $composer['require']['preflow/devtools'] ?? null, 'pages:work runs background work since 0.98.0');
        $this->assertSame('^0.59 || @dev', $composer['require']['preflow/routing'] ?? null, 'Router::compiled() since 0.59');
        $this->assertArrayNotHasKey('preflow/auth', $composer['require']);
        $this->assertArrayHasKey('preflow/auth', $composer['suggest'] ?? []);
        $this->assertSame('<0.98.0', $composer['conflict']['preflow/core'] ?? null);
        $this->assertSame('<0.99.3', $composer['conflict']['preflow/data'] ?? null);
        $this->assertSame('<0.98.0', $composer['conflict']['preflow/devtools'] ?? null);
        $this->assertSame('<0.59', $composer['conflict']['preflow/routing'] ?? null);
        // analytics_script() is added only where preflow/view runs the templates (addFunction since 0.91.0).
        $this->assertArrayNotHasKey('preflow/view', $composer['require']);
        $this->assertArrayHasKey('preflow/view', $composer['suggest'] ?? []);
        $this->assertSame('<0.91.0', $composer['conflict']['preflow/view'] ?? null);
        foreach (array_keys($composer['require']) as $package) {
            if (str_starts_with($package, 'preflow/')) {
                $this->assertArrayHasKey($package, $composer['conflict'], "conflict mirrors {$package}");
            }
        }
    }
}
