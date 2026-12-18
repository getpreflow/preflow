<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Console;

use Preflow\Analytics\Console\RescoreCommand;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Hit;
use Preflow\Analytics\Lists\NetworkLists;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Analytics\Work\FinaliseDays;
use Preflow\Core\Application;

/** analytics:rescore classes the raw rows of past days again and rebuilds their totals. */
final class RescoreCommandTest extends AnalyticsAppTestCase
{
    private const string AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 NewAgent/1.0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3]);
    }

    public function test_rescore_moves_a_row_after_a_list_change_and_keeps_final(): void
    {
        $this->migrate();
        $store = $this->app()->container()->get(AnalyticsStore::class);
        // A hosting network no list marks as a datacenter (yet).
        $store->replaceNetworks('test', [[
            'start_hex' => NetworkLists::hex('192.0.2.0'),
            'end_hex' => NetworkLists::hex('192.0.2.255'),
            'asn' => 64500,
            'name' => 'Example Hosting',
            'datacenter' => false,
        ]]);
        $this->hitAt('2026-11-27 10:00:00', '192.0.2.4');
        $this->hitAt('2026-11-27 11:00:00', '198.51.100.7', self::AGENT);
        $this->atTime('2026-11-28 12:00:00', fn () => $this->app()->container()->get(FinaliseDays::class)->run(10.0));
        $before = $this->day('2026-11-27');
        $this->assertTrue($before->final);
        $this->assertSame(['visitor' => 2, 'ai' => 0, 'bot' => 0, 'suspected' => 0], $before->visitors);

        // The site adds the network's name to its datacenter names and the agent to its AI agents.
        $this->analytics([
            'enabled' => true,
            'timezone' => 'Europe/Zurich',
            'retention_days' => 3,
            'datacenter_names' => ['Example Hosting'],
            'ai_agents' => ['NewAgent' => ['family' => 'New', 'kind' => 'user']],
        ]);
        [$code, $out] = $this->rescore(['2026-11-27']);

        $this->assertSame(0, $code, $out);
        $after = $this->day('2026-11-27');
        $this->assertTrue($after->final, 'a final day stays final');
        $this->assertSame(['visitor' => 0, 'ai' => 1, 'bot' => 0, 'suspected' => 1], $after->visitors);
        $this->assertStringContainsString('2026-11-27', $out);
        $this->assertMatchesRegularExpression('/visitor 2 → 0/', $out);
        $this->assertMatchesRegularExpression('/suspected 0 → 1/', $out);
        $this->assertMatchesRegularExpression('/ai 0 → 1/', $out);
        $signals = array_column($this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery("SELECT signals FROM analytics_hits WHERE class = 'suspected'"), 'signals');
        $this->assertSame(['["net:dc:Example Hosting"]'], $signals, 'the headers came back from the stored signals: none missing');
    }

    public function test_rescore_refuses_a_pruned_day(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-20 12:00:00');
        $this->hitAt('2026-11-27 12:00:00');
        // Finalised, and the raw rows of 2026-11-20 are pruned (kept three days).
        $this->atTime('2026-11-28 12:00:00', fn () => $this->app()->container()->get(FinaliseDays::class)->run(10.0));
        $this->assertFalse($this->app()->container()->get(AnalyticsStore::class)->hasRawRows('2026-11-20'));

        [$code, $out] = $this->rescore(['2026-11-20', '2026-11-27']);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('2026-11-20', $out);
        $this->assertStringContainsString('no raw rows', $out);
        $this->assertSame(1, $this->day('2026-11-20')->visitors['visitor'], 'its totals stay as they are');
        $this->assertTrue($this->day('2026-11-20')->final);

        [$code, $out] = $this->rescore(['27.11.2026']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('analytics:rescore <from> [<to>]', $out);
    }

    public function test_dry_run_prints_moves_and_changes_nothing(): void
    {
        $this->finalisedWithoutBehaviour();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => self::VOLUME_2]);

        [$code, $out] = $this->rescore(['2026-11-27', '--dry-run']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2026-11-27', $out);
        $this->assertStringContainsString('to suspected: volume 1 visitor-days, 3 page views', $out);
        $this->assertStringContainsString('to suspected: timing 0 visitor-days, 0 page views', $out);
        $this->assertStringContainsString('back to visitor: 0 visitor-days, 0 page views', $out);
        $this->assertStringContainsString('nothing was changed', $out);
        $this->assertSame(['visitor' => 2, 'ai' => 0, 'bot' => 0, 'suspected' => 0], $this->day('2026-11-27')->visitors);
        $this->assertSame([], $this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery("SELECT id FROM analytics_hits WHERE class <> 'visitor'"));

        [$code, $out] = $this->rescore(['2026-11-27', '2026-11-28', '2026-11-29', '--dry-run']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('analytics:rescore <from> [<to>] [--dry-run]', $out);
    }

    public function test_rescore_applies_behaviour(): void
    {
        $this->finalisedWithoutBehaviour();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => self::VOLUME_2]);

        [$code, $out] = $this->rescore(['2026-11-27']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('to suspected: volume 1 visitor-days, 3 page views', $out);
        $this->assertMatchesRegularExpression('/visitor 2 → 1/', $out);
        $after = $this->day('2026-11-27');
        $this->assertTrue($after->final, 'a final day stays final');
        $this->assertSame(['visitor' => 1, 'ai' => 0, 'bot' => 0, 'suspected' => 1], $after->visitors);

        // Behaviour off: a re-score takes the moves back.
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => false]);
        [$code, $out] = $this->rescore(['2026-11-27']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('back to visitor: 1 visitor-days, 3 page views', $out);
        $this->assertSame(['visitor' => 2, 'ai' => 0, 'bot' => 0, 'suspected' => 0], $this->day('2026-11-27')->visitors);
        $signals = array_column($this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery('SELECT signals FROM analytics_hits'), 'signals');
        $this->assertSame(array_fill(0, 4, '[]'), $signals, 'no beh:* left');
    }

    public function test_visitor_page_views_line_is_the_same_in_a_dry_run_and_what_the_real_run_leaves(): void
    {
        $this->finalisedWithoutBehaviour();
        $this->assertSame(4, $this->day('2026-11-27')->pageViews['visitor']);
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => self::VOLUME_2]);

        [$code, $dry] = $this->rescore(['2026-11-27', '--dry-run']);
        $this->assertSame(0, $code, $dry);
        $this->assertStringContainsString("  visitor page views: 4 → 1\n", $dry);
        $this->assertSame(4, $this->day('2026-11-27')->pageViews['visitor'], 'the dry run changed nothing');

        [$code, $real] = $this->rescore(['2026-11-27']);
        $this->assertSame(0, $code, $real);
        $this->assertStringContainsString("  visitor page views: 4 → 1\n", $real);
        $this->assertSame(1, $this->day('2026-11-27')->pageViews['visitor']);

        // Back the other way: behaviour off moves the three page views back.
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => false]);
        [, $dry] = $this->rescore(['2026-11-27', '--dry-run']);
        $this->assertStringContainsString("  visitor page views: 1 → 4\n", $dry);
        [, $real] = $this->rescore(['2026-11-27']);
        $this->assertStringContainsString("  visitor page views: 1 → 4\n", $real);
        $this->assertSame(4, $this->day('2026-11-27')->pageViews['visitor']);
    }

    public function test_dry_run_shows_rows_classed_again_and_changes_nothing(): void
    {
        // A library's request stored as suspected, as a release before ua:lib stored it.
        $this->finalisedWithoutBehaviour(fn () => $this->app()->container()->get(AnalyticsStore::class)->record(new Hit(
            day: '2026-11-27', at: self::zurich('2026-11-27 13:00:00')->getTimestamp(), host: 'example.test', path: '/', query: '',
            kind: 'html', visitor: str_repeat('c', 32), class: 'suspected', family: null, agentKind: null, botName: null,
            signals: ['ua:short'], userAgent: 'curl/8.4.0', referrer: null, network: null, asn: null, browser: null, os: null, device: null,
        )));
        $before = $this->day('2026-11-27');

        [$code, $out] = $this->rescore(['2026-11-27', '--dry-run']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('classed again: suspected → bot  1 visitor-days, 1 page views', $out);
        $this->assertEquals($before, $this->day('2026-11-27'), 'nothing changed');
        $this->assertSame(['suspected'], array_column($this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery("SELECT class FROM analytics_hits WHERE user_agent = 'curl/8.4.0'"), 'class'));
    }

    public function test_dry_run_prints_burst_line(): void
    {
        $this->finalisedWithBurst();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => self::ONLY_BURST]);

        [$code, $out] = $this->rescore(['2026-11-27', '--dry-run']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('to suspected: burst 25 visitor-days, 25 page views', $out);
        $this->assertStringContainsString("  visitor page views: 28 → 3\n", $out);
        $this->assertSame(28, $this->day('2026-11-27')->pageViews['visitor'], 'the dry run changed nothing');
    }

    public function test_a_burst_day_rescores_to_the_same_rows_and_back(): void
    {
        $this->finalisedWithBurst();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => self::ONLY_BURST]);

        [$code, $first] = $this->rescore(['2026-11-27']);
        $this->assertSame(0, $code, $first);
        $this->assertStringContainsString('to suspected: burst 25 visitor-days, 25 page views', $first);
        $rows = $this->signals();
        $this->assertSame(25, count(array_keys($rows, '["beh:burst"]', true)));
        $this->assertSame(['visitor' => 1, 'ai' => 0, 'bot' => 0, 'suspected' => 25], $this->day('2026-11-27')->visitors);

        [, $again] = $this->rescore(['2026-11-27']);
        $this->assertStringContainsString('to suspected: burst 0 visitor-days, 0 page views', $again, 'nothing new the second time');
        $this->assertSame($rows, $this->signals(), 'scoring twice leaves the same rows');

        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => false]);
        [, $back] = $this->rescore(['2026-11-27']);
        $this->assertStringContainsString('back to visitor: 25 visitor-days, 25 page views', $back);
        $this->assertSame(['visitor' => 26, 'ai' => 0, 'bot' => 0, 'suspected' => 0], $this->day('2026-11-27')->visitors);
    }

    /** @return list<string> the stored signals of every row, in id order */
    private function signals(): array
    {
        return array_column($this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery('SELECT signals FROM analytics_hits ORDER BY id'), 'signals');
    }

    /** burst is off by default: these tests turn it on with its starting values ('burst' => []). */
    private const array ONLY_BURST = ['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => []];

    /** Three visitors with several or no bare views, and 25 bare single views in one hour, finalised with behaviour off. */
    private function finalisedWithBurst(): void
    {
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => false]);
        $this->migrate();
        foreach (['10:00:00', '10:01:00', '10:02:00'] as $time) {
            $this->hitAt('2026-11-27 ' . $time);
        }
        for ($i = 1; $i <= 25; $i++) {
            $this->hitAt('2026-11-27 12:' . sprintf('%02d', $i) . ':00', '203.0.113.' . $i);
        }
        $this->atTime('2026-11-28 12:00:00', fn () => $this->app()->container()->get(FinaliseDays::class)->run(10.0));
        $this->assertSame(26, $this->day('2026-11-27')->visitors['visitor']);
    }

    private const array VOLUME_2 = ['volume' => 2, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => null];

    /**
     * Three page views of one browser, one of another, on 2026-11-27, finalised with behaviour off.
     *
     * @param (\Closure(): mixed)|null $more records more rows of the day before it is finalised
     */
    private function finalisedWithoutBehaviour(?\Closure $more = null): void
    {
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => false]);
        $this->migrate();
        foreach (['10:00:00', '10:01:00', '10:02:00'] as $time) {
            $this->hitAt('2026-11-27 ' . $time);
        }
        $this->hitAt('2026-11-27 11:00:00', '203.0.113.5');
        if ($more !== null) {
            $more();
        }
        $this->atTime('2026-11-28 12:00:00', fn () => $this->app()->container()->get(FinaliseDays::class)->run(10.0));
        $this->assertSame($more === null ? 0 : 1, $this->day('2026-11-27')->visitors['suspected']);
        $this->assertSame(2, $this->day('2026-11-27')->visitors['visitor']);
    }

    private function day(string $day): DayTotals
    {
        $days = $this->app()->container()->get(AnalyticsStore::class)->days($day, $day);
        $this->assertCount(1, $days);

        return $days[0];
    }

    /**
     * Runs the command on a fresh app (the current config/analytics.php).
     *
     * @param list<string> $args
     * @return array{int, string}
     */
    private function rescore(array $args): array
    {
        $dir = $this->dir;
        $command = new RescoreCommand(static function () use ($dir): Application {
            $app = Application::create($dir);
            $app->boot();

            return $app;
        });
        ob_start();
        try {
            $code = $command->execute($args);
        } finally {
            $out = (string) ob_get_clean();
        }

        return [$code, $out];
    }
}
