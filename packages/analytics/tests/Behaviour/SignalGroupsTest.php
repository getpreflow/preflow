<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Behaviour;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Behaviour\SignalGroups;

final class SignalGroupsTest extends TestCase
{
    public function test_of_maps_signals_to_groups(): void
    {
        $this->assertSame([], SignalGroups::of([]));
        $this->assertSame(['datacenter', 'headers'], SignalGroups::of(['net:dc:Example Cloud', 'hdr:no-lang']));
        $this->assertSame(['user_agent'], SignalGroups::of(['ua:lib', 'ua:short']), 'two signals of one group count the group once');
        $this->assertSame(
            ['volume', 'timing', 'crawl', 'no_script', 'swarm', 'burst'],
            SignalGroups::of(['beh:burst', 'beh:swarm', 'beh:no_script', 'beh:crawl', 'beh:timing', 'beh:volume']),
            'in the order of GROUPS',
        );
        $this->assertSame([], SignalGroups::of(['ai:GPTBot', 'dd:Googlebot', 'beh:volume_x']), 'other signals and near misses are in no group');
    }

    public function test_every_group_has_a_fragment_that_matches_the_json_of_its_signals(): void
    {
        $json = json_encode(['ua:lib', 'beh:no_script'], JSON_UNESCAPED_SLASHES);
        $hits = array_keys(array_filter(SignalGroups::GROUPS, static fn (string $fragment): bool => str_contains($json, $fragment)));

        $this->assertSame(['user_agent', 'no_script'], $hits);
    }
}
