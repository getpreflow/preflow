<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\AnalyticsConfig;

final class AnalyticsConfigTest extends TestCase
{
    public function test_behaviour_defaults_and_false(): void
    {
        $this->assertSame(150, AnalyticsConfig::from([], '/site')->behaviour->volume);
        $this->assertFalse(AnalyticsConfig::from(['behaviour' => false], '/site')->behaviour->any());
    }

    public function test_behaviour_config_rejects_wrong_types_naming_the_key(): void
    {
        $cases = [
            'behaviour' => ['behaviour' => 'on'],
            'volume' => ['behaviour' => ['volume' => 'many']],
            'timing' => ['behaviour' => ['timing' => ['views' => 'x']]],
            'timing views' => ['behaviour' => ['timing' => ['views' => 1]]],
            'crawl' => ['behaviour' => ['crawl' => 1.5]],
            'no_script' => ['behaviour' => ['no_script' => true]],
            'swarm' => ['behaviour' => ['swarm' => ['share' => 'all']]],
        ];
        foreach ($cases as $key => $config) {
            try {
                AnalyticsConfig::from($config, '/site');
                $this->fail("{$key} was accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($key, $e->getMessage());
            }
        }
    }
}
