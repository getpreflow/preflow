<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Behaviour\BehaviourConfig;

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
            'burst factor' => ['behaviour' => ['burst' => ['factor' => 'big']]],
            'burst min' => ['behaviour' => ['burst' => ['min' => 2.5]]],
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

    public function test_behaviour_config_rejects_unknown_and_null_keys_naming_the_key(): void
    {
        $cases = [
            'volum' => ['behaviour' => ['volum' => 100]],
            'median_gapp' => ['behaviour' => ['timing' => ['median_gapp' => 1.0]]],
            'share_x' => ['behaviour' => ['swarm' => ['share_x' => 0.5]]],
            'timing views' => ['behaviour' => ['timing' => ['views' => null]]],
            'swarm share' => ['behaviour' => ['swarm' => ['share' => null]]],
            'burst_x' => ['behaviour' => ['burst' => ['burst_x' => 5]]],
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

    public function test_a_top_level_null_turns_one_check_off(): void
    {
        $behaviour = AnalyticsConfig::from(['behaviour' => ['no_script' => null, 'swarm' => null]], '/site')->behaviour;

        $this->assertNull($behaviour->noScript);
        $this->assertNull($behaviour->swarm);
        $this->assertSame(150, $behaviour->volume);
    }

    public function test_burst_group_is_validated_and_can_be_turned_off(): void
    {
        $this->assertNull(AnalyticsConfig::from([], '/site')->behaviour->burst, 'off by default (the release gate: it moved real people)');
        $this->assertNull(AnalyticsConfig::from(['behaviour' => ['volume' => 300]], '/site')->behaviour->burst, 'naming other checks leaves it off');
        $this->assertSame(['factor' => 5.0, 'min' => 20], AnalyticsConfig::from(['behaviour' => ['burst' => []]], '/site')->behaviour->burst, "'burst' => [] turns it on with the starting values");
        $this->assertSame(BehaviourConfig::BURST_START, AnalyticsConfig::from(['behaviour' => ['burst' => []]], '/site')->behaviour->burst);
        $this->assertSame(['factor' => 5.0, 'min' => 40], AnalyticsConfig::from(['behaviour' => ['burst' => ['min' => 40]]], '/site')->behaviour->burst);
        $this->assertSame(1, AnalyticsConfig::from([], '/site')->behaviour->noScript);
        $this->assertSame(['factor' => 3.0, 'min' => 20], AnalyticsConfig::from(['behaviour' => ['burst' => ['factor' => 3]]], '/site')->behaviour->burst, 'merged over the starting values');
        $this->assertNull(AnalyticsConfig::from(['behaviour' => ['burst' => null]], '/site')->behaviour->burst);
        foreach ([['factor' => 1], ['factor' => 0.5], ['min' => 0], ['min' => null], ['factor' => null], ['what' => 1]] as $burst) {
            try {
                AnalyticsConfig::from(['behaviour' => ['burst' => $burst]], '/site');
                $this->fail('burst ' . json_encode($burst) . ' was accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('burst', $e->getMessage());
            }
        }
        // Set back on after null, the group has its defaults again.
        $this->assertNull(AnalyticsConfig::from(['behaviour' => false], '/site')->behaviour->burst);
        $this->assertTrue(AnalyticsConfig::from(['behaviour' => ['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => []]], '/site')->behaviour->any(), 'burst alone keeps the checks on');
        $this->assertFalse(AnalyticsConfig::from(['behaviour' => ['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null]], '/site')->behaviour->any(), 'burst is off unless named');
    }

    public function test_source_groups_default_to_none_and_reject_wrong_types(): void
    {
        $this->assertSame([], AnalyticsConfig::from([], '/site')->sourceGroups);
        $this->assertSame(['a.example' => 'A'], AnalyticsConfig::from(['source_groups' => ['a.example' => 'A']], '/site')->sourceGroups);
        foreach ([['source_groups' => 'x'], ['source_groups' => ['a.example' => 1]], ['source_groups' => ['A']]] as $config) {
            try {
                AnalyticsConfig::from($config, '/site');
                $this->fail('expected an exception');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('source_groups', $e->getMessage());
            }
        }
    }
}
