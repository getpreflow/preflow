<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use PHPUnit\Framework\TestCase;

/**
 * "^0.98.0 || @dev" in require matches any version (@dev is anything), so only "conflict" keeps
 * Composer from pairing analytics with a release that lacks the APIs it calls: core 0.98.0 and
 * data 0.98.0 (Driver\SqliteFile, the package's own SQLite file; core's response observers and
 * background work). devtools carries the analytics:* commands and routing the REST routes.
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
        $this->assertSame('^0.98.0 || @dev', $composer['require']['preflow/data'] ?? null);
        $this->assertSame('^6.4', $composer['require']['matomo/device-detector'] ?? null);
        $this->assertArrayHasKey('preflow/devtools', $composer['require']);
        $this->assertArrayHasKey('preflow/routing', $composer['require']);
        $this->assertArrayNotHasKey('preflow/auth', $composer['require']);
        $this->assertArrayHasKey('preflow/auth', $composer['suggest'] ?? []);
        $this->assertSame('<0.98.0', $composer['conflict']['preflow/core'] ?? null);
        $this->assertSame('<0.98.0', $composer['conflict']['preflow/data'] ?? null);
        foreach (array_keys($composer['require']) as $package) {
            if (str_starts_with($package, 'preflow/')) {
                $this->assertArrayHasKey($package, $composer['conflict'], "conflict mirrors {$package}");
            }
        }
    }
}
