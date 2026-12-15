<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Behaviour;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Behaviour\BehaviourConfig;
use Preflow\Analytics\Behaviour\Checks;

final class ChecksTest extends TestCase
{
    private int $n = 0;

    /** @param array<string, mixed> $o */
    private function row(string $visitor, array $o = []): array
    {
        return $o + [
            'id' => 'r' . ++$this->n, 'visitor' => $visitor, 'visit' => 1, 'at' => 1000 + $this->n,
            'kind' => 'html', 'path' => '/p' . $this->n, 'userAgent' => 'UA', 'referrer' => null,
            'sameSite' => null, 'script' => false, 'leftMs' => null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $visitor, int $count, array $o = []): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->row($visitor, $o);
        }

        return $out;
    }

    private function only(array $config): Checks
    {
        return new Checks(BehaviourConfig::from($config + ['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null]));
    }

    public function test_volume_fires_above_150_not_at_150(): void
    {
        $c = new Checks(BehaviourConfig::from(['timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null]));
        $this->assertSame([], $c->score($this->rows('a', 150, ['sameSite' => true])));
        $rows = $this->rows('b', 151, ['sameSite' => true]);
        $rows[] = $this->row('b', ['kind' => 'asset', 'sameSite' => true]);
        $result = $c->score($rows);
        $this->assertCount(152, $result);
        $this->assertSame('volume', $result[$rows[0]['id']]);
        $this->assertSame('volume', $result[$rows[151]['id']]);
    }

    /** @return list<array<string, mixed>> */
    private function timed(string $visitor, int $visit, int $views, array $gaps): array
    {
        $rows = [];
        $at = 5000;
        for ($i = 0; $i < $views; $i++) {
            $rows[] = $this->row($visitor, ['visit' => $visit, 'at' => $at, 'path' => "/t{$visit}-{$i}"]);
            $at += $gaps[$i % count($gaps)];
        }

        return $rows;
    }

    public function test_timing_fires_on_regular_gaps_within_a_visit(): void
    {
        $c = $this->only(['timing' => ['views' => 10, 'median_gap' => 2.0, 'spread' => 0.10]]);
        // `at` is whole seconds, so "5 s apart" is exactly 5 s: the spread is 0, under 10 %.
        $this->assertCount(10, $c->score($this->timed('a', 1, 10, [5, 5, 5, 5, 5, 5, 5, 5, 5])));
        $this->assertSame([], $c->score($this->timed('b', 1, 9, [5])));
    }

    public function test_timing_fires_on_sub_two_second_median(): void
    {
        $c = $this->only(['timing' => ['views' => 10, 'median_gap' => 2.0, 'spread' => 0.10]]);
        $result = $c->score($this->timed('a', 1, 10, [1, 30, 1, 40, 1, 20, 1, 50, 1]));
        $this->assertCount(10, $result);
        $this->assertContains('timing', $result);
    }

    public function test_timing_never_fires_on_a_visit_of_one_row(): void
    {
        $c = new Checks(new BehaviourConfig(volume: null, timing: ['views' => 1, 'median_gap' => 2.0, 'spread' => 0.10], crawl: null, noScript: null, swarm: null));
        $this->assertSame([], $c->score($this->timed('a', 1, 1, [5])));
    }

    public function test_timing_ignores_gaps_across_visits(): void
    {
        $c = $this->only(['timing' => ['views' => 10, 'median_gap' => 2.0, 'spread' => 0.10]]);
        $rows = array_merge($this->timed('a', 1, 6, [5]), $this->timed('a', 2, 6, [5]));
        $this->assertSame([], $c->score($rows));
    }

    public function test_crawl_fires_on_40_distinct_paths_without_same_site_referrer(): void
    {
        $c = $this->only(['crawl' => 40]);
        $this->assertCount(40, $c->score($this->rows('a', 40, ['sameSite' => false])));
        $this->assertSame([], $c->score($this->rows('b', 39, ['sameSite' => false])));
    }

    public function test_crawl_not_when_a_path_repeats(): void
    {
        $rows = $this->rows('a', 40, ['sameSite' => false]);
        $rows[1]['path'] = $rows[0]['path'];
        $this->assertSame([], $this->only(['crawl' => 40])->score($rows));
    }

    public function test_crawl_not_when_a_row_came_from_the_site(): void
    {
        $rows = $this->rows('a', 40, ['sameSite' => false]);
        $rows[5]['sameSite'] = true;
        $this->assertSame([], $this->only(['crawl' => 40])->score($rows));
    }

    public function test_crawl_skips_visitor_days_with_pre_0106_rows(): void
    {
        $rows = $this->rows('a', 40, ['sameSite' => false]);
        $rows[5]['sameSite'] = null;
        $this->assertSame([], $this->only(['crawl' => 40])->score($rows));
    }

    public function test_no_script_fires_on_8_script_pages_without_beacon(): void
    {
        $c = $this->only(['no_script' => 8]);
        $this->assertCount(8, $c->score($this->rows('a', 8, ['script' => true])));
        $this->assertSame([], $c->score($this->rows('b', 7, ['script' => true])));
    }

    public function test_no_script_not_when_one_beacon_arrived(): void
    {
        $rows = $this->rows('a', 8, ['script' => true]);
        $rows[3]['leftMs'] = 4000;
        $this->assertSame([], $this->only(['no_script' => 8])->score($rows));
    }

    public function test_no_script_ignores_rows_without_script(): void
    {
        $this->assertSame([], $this->only(['no_script' => 8])->score($this->rows('a', 20, ['script' => false])));
    }

    /** @return list<array<string, mixed>> */
    private function singles(int $count, string $prefix = 's'): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = $this->row("{$prefix}{$i}");
        }

        return $rows;
    }

    private function swarm(): Checks
    {
        return $this->only(['swarm' => ['visitor_days' => 30, 'share' => 0.9]]);
    }

    public function test_swarm_fires_for_30_single_page_visitors_of_one_ua(): void
    {
        $rows = $this->singles(30);
        $this->assertCount(30, $this->swarm()->score($rows));
        $this->assertSame([], $this->swarm()->score($this->singles(29)));
    }

    public function test_swarm_not_below_share(): void
    {
        $rows = $this->singles(30);
        for ($i = 0; $i < 4; $i++) {
            $rows = array_merge($rows, $this->rows("m{$i}", 2));
        }
        $this->assertSame([], $this->swarm()->score($rows));
    }

    public function test_swarm_not_when_singles_have_referrers(): void
    {
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = $this->row("s{$i}", ['referrer' => 'https://example.org/']);
        }
        $this->assertSame([], $this->swarm()->score($rows));
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = $this->row("s{$i}", ['sameSite' => true]);
        }
        $this->assertSame([], $this->swarm()->score($rows));
    }

    public function test_swarm_leaves_the_ua_s_multi_page_visitors(): void
    {
        $rows = $this->singles(60);
        $multi = $this->rows('multi', 2);
        $result = $this->swarm()->score(array_merge($rows, $multi));
        $this->assertCount(60, $result);
        $this->assertArrayNotHasKey($multi[0]['id'], $result);
    }

    public function test_swarm_groups_by_exact_user_agent(): void
    {
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = $this->row("s{$i}", ['userAgent' => $i % 2 ? 'A' : 'B']);
        }
        $this->assertSame([], $this->swarm()->score($rows));
    }

    public function test_single_page_visit_alone_is_never_evidence(): void
    {
        $all = new Checks(new BehaviourConfig());
        $this->assertSame([], $all->score($this->singles(1)));
        $this->assertSame([], $all->score($this->singles(29)));
    }

    public function test_precedence_names_the_first_firing_check(): void
    {
        $c = new Checks(new BehaviourConfig(volume: 5, crawl: 6, noScript: 6, timing: null, swarm: null));
        $rows = $this->rows('a', 6, ['sameSite' => false, 'script' => true]);
        $this->assertSame(['volume'], array_values(array_unique($c->score($rows))));
    }

    public function test_null_check_is_off(): void
    {
        $c = new Checks(BehaviourConfig::from(['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null]));
        $this->assertSame([], $c->score($this->rows('a', 500, ['sameSite' => false, 'script' => true])));
    }

    public function test_behaviour_false_turns_all_off(): void
    {
        $config = BehaviourConfig::from(false);
        $this->assertFalse($config->any());
        $this->assertSame([], (new Checks($config))->score($this->rows('a', 500)));
    }
}
