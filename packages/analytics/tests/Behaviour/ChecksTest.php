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
            'reported' => false, 'hour' => 12, 'campaign' => false,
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
        return new Checks(BehaviourConfig::from($config + ['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => null]));
    }

    public function test_volume_fires_above_150_not_at_150(): void
    {
        $c = new Checks(BehaviourConfig::from(['timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => null]));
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
        $c = new Checks(new BehaviourConfig(volume: null, timing: ['views' => 1, 'median_gap' => 2.0, 'spread' => 0.10], crawl: null, noScript: null, swarm: null, burst: null));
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

    public function test_no_script_fires_on_one_silent_page_with_the_script(): void
    {
        // 0.106 needed 8 pages; one page sent with the script and nothing back is enough now.
        $c = $this->only(['no_script' => 1]);
        $one = $this->rows('a', 1, ['script' => true]);
        $this->assertSame([$one[0]['id'] => 'no_script'], $c->score($one));
        $this->assertCount(3, $c->score($this->rows('b', 3, ['script' => true])));
        $this->assertSame(1, (new BehaviourConfig())->noScript, 'on by default, from one page');
    }

    public function test_no_script_quiet_when_any_row_reported_or_a_script_event_exists(): void
    {
        $c = $this->only(['no_script' => 1]);
        // `reported` is what DayScoring works out: a leave report, or a script event naming the row.
        $rows = $this->rows('a', 3, ['script' => true]);
        $rows[1]['reported'] = true;
        $this->assertSame([], $c->score($rows));
        $this->assertSame([], $c->score($this->rows('b', 1, ['script' => true, 'reported' => true])));
    }

    public function test_no_script_never_fires_without_the_script(): void
    {
        $this->assertSame([], $this->only(['no_script' => 1])->score($this->rows('a', 20, ['script' => false])));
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
        // Spread over the day: 29 in one hour would be a burst (0.107), which is its own test.
        $spread = array_map(fn (array $row): array => ['hour' => (int) substr($row['visitor'], 1) % 24] + $row, $this->singles(29));
        $this->assertSame([], $all->score($spread));
    }

    public function test_precedence_names_the_first_firing_check(): void
    {
        $c = new Checks(new BehaviourConfig(volume: 5, crawl: 6, noScript: 6, timing: null, swarm: null, burst: null));
        $rows = $this->rows('a', 6, ['sameSite' => false, 'script' => true]);
        $this->assertSame(['volume'], array_values(array_unique($c->score($rows))));
    }

    public function test_null_check_is_off(): void
    {
        $c = new Checks(BehaviourConfig::from(['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => null]));
        $this->assertSame([], $c->score($this->rows('a', 500, ['sameSite' => false, 'script' => true])));
    }

    public function test_behaviour_false_turns_all_off(): void
    {
        $config = BehaviourConfig::from(false);
        $this->assertFalse($config->any());
        $this->assertSame([], (new Checks($config))->score($this->rows('a', 500)));
    }

    /** @return list<array<string, mixed>> $count bare single views, each its own visitor, in $hour */
    private function bare(string $prefix, int $count, int $hour, array $o = []): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = $this->row("{$prefix}{$hour}-{$i}", ['hour' => $hour] + $o);
        }

        return $rows;
    }

    private function burst(?array $limits = null): Checks
    {
        return $this->only(['burst' => $limits ?? ['factor' => 5.0, 'min' => 20]]);
    }

    public function test_burst_moves_bare_single_views_of_a_burst_hour(): void
    {
        $rows = $this->bare('b', 42, 9);
        $quiet = $this->bare('q', 3, 14);
        foreach ([0, 1, 2, 3, 4, 5, 6, 7, 8, 10, 11, 12, 13, 15, 16, 17, 18, 19, 20, 21, 22, 23] as $h) {
            $quiet = array_merge($quiet, $this->bare('o', $h % 3, $h));
        }
        $result = $this->burst()->score(array_merge($rows, $quiet));

        $this->assertCount(42, $result);
        foreach ($rows as $row) {
            $this->assertSame('burst', $result[$row['id']]);
        }
    }

    public function test_burst_ignores_views_with_referrer_campaign_report_or_two_pages(): void
    {
        $crowd = $this->bare('b', 30, 9);
        $others = array_merge(
            $this->bare('r', 5, 9, ['referrer' => 'https://example.org/']),
            $this->bare('s', 5, 9, ['sameSite' => true]),
            $this->bare('c', 5, 9, ['campaign' => true]),
            $this->bare('p', 5, 9, ['reported' => true]),
        );
        $two = [];
        for ($i = 0; $i < 5; $i++) {
            $two[] = $this->row("t{$i}", ['hour' => 9]);
            $two[] = $this->row("t{$i}", ['hour' => 9]);
        }
        $result = $this->burst()->score(array_merge($crowd, $others, $two));

        $this->assertCount(30, $result, 'only the bare single views move');
        foreach (array_merge($others, $two) as $row) {
            $this->assertArrayNotHasKey($row['id'], $result);
        }
    }

    public function test_burst_needs_min_and_factor(): void
    {
        // Median 6 (every other hour has 6): 25 is under 5 x 6 = 30, so it stays.
        $rows = $this->bare('b', 25, 9);
        foreach (array_diff(range(0, 23), [9]) as $h) {
            $rows = array_merge($rows, $this->bare('o', 6, $h));
        }
        $this->assertSame([], $this->burst()->score($rows));

        // Median 0: 19 is at least 5 x 0 but under min 20, so it stays; 20 fires.
        $this->assertSame([], $this->burst()->score($this->bare('b', 19, 9)));
        $this->assertCount(20, $this->burst()->score($this->bare('b', 20, 9)));
    }

    public function test_burst_on_dst_days_and_empty_days(): void
    {
        $burst = $this->burst();
        $this->assertSame([], $burst->score([]), 'a day without rows');
        $this->assertSame([], $burst->score($this->rows('a', 3, ['referrer' => 'https://example.org/'])), 'a day without bare single views');

        // A 25-hour day: the repeated hour 2 adds into its bucket, 24 buckets in all.
        $repeated = array_merge($this->bare('x', 12, 2), $this->bare('y', 12, 2), $this->bare('z', 1, 5));
        $this->assertCount(24, $burst->score($repeated), 'the repeated hour counts both passes together');
        // A 23-hour day: the skipped hour has no rows, counts 0, median stays over 24 buckets.
        $skipped = array_merge($this->bare('x', 25, 4), $this->bare('y', 1, 2));
        $this->assertCount(25, $burst->score($skipped));

        $rows = array_merge($this->bare('x', 30, 9), $this->bare('y', 2, 1));
        $this->assertSame($burst->score($rows), $burst->score($rows), 'scoring twice gives the same answer');
    }

    public function test_burst_leaves_visitor_days_that_another_check_moved(): void
    {
        $c = new Checks(BehaviourConfig::from(['volume' => 1, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => []]));
        $heavy = $this->rows('h', 2, ['hour' => 9]);
        $result = $c->score(array_merge($heavy, $this->bare('b', 25, 9)));
        $this->assertSame('volume', $result[$heavy[0]['id']]);
        $this->assertCount(27, $result);
        $this->assertSame(['volume', 'burst'], array_values(array_unique(array_values($result))));
    }
}
