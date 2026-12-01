<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Analytics;

use PHPUnit\Framework\TestCase;
use Preflow\Folio\Analytics\Extension;
use Preflow\Folio\Extension\ExtensionRegistry;
use Preflow\Folio\Tests\Support\TempRoots;

/** Folio carries the analytics screen: its built-in extension "analytics", there when preflow/analytics is installed. */
final class ExtensionDiscoveryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempRoots::path('folio_analytics_');
        @mkdir($this->dir . '/config/folio', 0777, true);
        @mkdir($this->dir . '/vendor/composer', 0777, true);
    }

    public function test_folio_discovers_the_analytics_screen_when_analytics_is_installed(): void
    {
        file_put_contents($this->dir . '/vendor/composer/installed.json', '{"packages": [{"name": "preflow/analytics"}]}');

        file_put_contents($this->dir . '/config/folio/extensions.json', '{"enabled": {"analytics": {"disabled_parts": []}}}');
        $definition = ExtensionRegistry::discover($this->dir, debug: true)->get('analytics');

        $this->assertSame(Extension::class, $definition->class);
        $this->assertSame('analytics-admin', $definition->translations);
        $this->assertSame(['screen:analytics'], array_column($definition->parts, 'id'));
    }

    public function test_without_preflow_analytics_there_is_no_analytics_screen(): void
    {
        file_put_contents($this->dir . '/vendor/composer/installed.json', '{"packages": []}');
        $this->assertSame([], ExtensionRegistry::discover($this->dir, debug: true)->all(), 'Composer does not list it');

        file_put_contents($this->dir . '/vendor/composer/installed.json', '{"packages": [{"name": "preflow/analytics"}]}');
        $registry = ExtensionRegistry::discover($this->dir, debug: true, builtIn: [Extension::class => ['package' => 'preflow/analytics', 'class' => 'Preflow\\Analytics\\NotInstalled']]);
        $this->assertSame([], $registry->all(), 'its classes are missing');
    }
}
