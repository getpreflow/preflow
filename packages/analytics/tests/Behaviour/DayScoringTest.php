<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Behaviour;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Behaviour\BehaviourConfig;
use Preflow\Analytics\Behaviour\Checks;
use Preflow\Analytics\Behaviour\DayScoring;
use Preflow\Analytics\Hit;
use Preflow\Analytics\Store\Schema;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\Work\FlakyStore;
use Preflow\Data\Driver\SqliteFile;

/** DayScoring scores a stored day again: repeatable, reversible, only rows that were visitors. */
final class DayScoringTest extends TestCase
{
    private const string DAY = '2026-11-30';

    /** 2026-11-30 10:00:00 UTC */
    private const int T0 = 1796032800;

    private const array ZERO = ['visitor_days' => 0, 'page_views' => 0];

    private string $dir = '';
    private int $n = 0;

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            @rmdir($this->dir);
        }
    }

    public function test_rescore_is_repeatable_and_reversible(): void
    {
        $store = $this->store();
        $this->views($store, 'a', 6);
        $this->views($store, 'b', 2);
        $this->views($store, 'c', 1, ['class' => 'bot', 'botName' => 'Example Bot', 'signals' => ['dd:Example Bot']]);

        $scoring = new DayScoring($store, self::checks(['volume' => 5]), null);
        $score = $scoring->plan(self::DAY);
        $this->assertCount(6, $score->changes);
        $this->assertSame(['visitor_days' => 1, 'page_views' => 6], $score->toSuspected['volume']);
        $this->assertSame(self::ZERO, $score->toVisitor);
        $scoring->apply(self::DAY, $score);

        $this->assertSame(array_fill(0, 6, ['suspected', ['beh:volume']]), $this->stored($store, 'a'));
        $this->assertSame(array_fill(0, 2, ['visitor', []]), $this->stored($store, 'b'));
        $this->assertSame([['bot', ['dd:Example Bot']]], $this->stored($store, 'c'));
        $this->assertSame(1, $store->days(self::DAY, self::DAY)[0]->visitors['suspected']);

        $again = $scoring->plan(self::DAY);
        $this->assertSame([], $again->changes, 'scoring the same day twice changes nothing the second time');
        $this->assertSame(self::ZERO, $again->toSuspected['volume']);

        $higher = new DayScoring($store, self::checks(['volume' => 500]), null);
        $back = $higher->plan(self::DAY);
        $this->assertCount(6, $back->changes);
        $this->assertSame(['visitor_days' => 1, 'page_views' => 6], $back->toVisitor);
        $this->assertSame(self::ZERO, $back->toSuspected['volume']);
        $higher->apply(self::DAY, $back);

        $this->assertSame(array_fill(0, 6, ['visitor', []]), $this->stored($store, 'a'), 'back to visitor, no beh:* left');
        $this->assertSame([['bot', ['dd:Example Bot']]], $this->stored($store, 'c'));
        $this->assertSame(0, $store->days(self::DAY, self::DAY)[0]->visitors['suspected']);
    }

    public function test_only_visitor_rows_are_scored(): void
    {
        $store = $this->store();
        $this->views($store, 'a', 1, ['class' => 'suspected', 'signals' => ['hdr:no-lang']]);
        $this->views($store, 'a', 200);
        $this->views($store, 'a', 1, ['class' => 'bot', 'botName' => 'Example Bot', 'signals' => ['dd:Example Bot']]);
        $this->views($store, 'f', 200, ['class' => 'bot', 'botName' => 'Example Bot', 'signals' => ['dd:Example Bot']]);

        $scoring = new DayScoring($store, new Checks(new BehaviourConfig()), null);
        $score = $scoring->plan(self::DAY);
        $this->assertCount(200, $score->changes);
        $this->assertSame(['visitor_days' => 1, 'page_views' => 200], $score->toSuspected['volume']);
        $scoring->apply(self::DAY, $score);

        $rows = $this->stored($store, 'a');
        $this->assertSame(['suspected', ['hdr:no-lang']], $rows[0], 'a row suspected at request time keeps its signals and gets no beh:');
        $this->assertSame(array_fill(0, 200, ['suspected', ['beh:volume']]), array_slice($rows, 1, 200));
        $this->assertSame(['bot', ['dd:Example Bot']], $rows[201]);
        $this->assertSame(array_fill(0, 200, ['bot', ['dd:Example Bot']]), $this->stored($store, 'f'), 'bot rows are never scored');
    }

    public function test_dry_run_counts_both_directions(): void
    {
        $store = $this->store();
        $this->views($store, 'a', 3, ['script' => true]);
        $this->views($store, 'b', 5);
        $this->views($store, 'b', 1, ['kind' => 'not_found', 'path' => '/missing']);
        $first = new DayScoring($store, self::checks(['no_script' => 3]), null);
        $first->apply(self::DAY, $first->plan(self::DAY));
        $this->assertSame(array_fill(0, 3, ['suspected', ['beh:no_script']]), $this->stored($store, 'a'));

        $score = (new DayScoring($store, self::checks(['volume' => 4]), null))->plan(self::DAY);

        $this->assertSame(['visitor_days' => 1, 'page_views' => 5], $score->toSuspected['volume'], 'a not_found row moves but is no page view');
        $this->assertSame(['visitor_days' => 1, 'page_views' => 3], $score->toVisitor);
        foreach (['timing', 'crawl', 'no_script', 'swarm'] as $check) {
            $this->assertSame(self::ZERO, $score->toSuspected[$check], $check);
        }
        $this->assertCount(9, $score->changes);
        $this->assertSame(array_fill(0, 3, ['suspected', ['beh:no_script']]), $this->stored($store, 'a'), 'planning changes nothing');
        $this->assertSame(array_fill(0, 6, ['visitor', []]), $this->stored($store, 'b'));
    }

    public function test_without_raw_rows_capability_nothing_changes(): void
    {
        $store = $this->store();
        $this->views($store, 'a', 6);
        $scoring = new DayScoring(new FlakyStore($store, 'never'), self::checks(['volume' => 5]), null);

        $score = $scoring->plan(self::DAY);
        $this->assertSame([], $score->changes);
        $this->assertSame(self::ZERO, $score->toSuspected['volume']);
        $this->assertSame(self::ZERO, $score->toVisitor);
        $scoring->apply(self::DAY, $score);

        $this->assertSame(array_fill(0, 6, ['visitor', []]), $this->stored($store, 'a'));
    }

    private function store(): SqlAnalyticsStore
    {
        $this->dir = sys_get_temp_dir() . '/analytics_scoring_' . bin2hex(random_bytes(4));
        $db = SqliteFile::open($this->dir . '/analytics.sqlite');
        Schema::ensure($db);

        return new SqlAnalyticsStore($db);
    }

    /** @param array<string, mixed> $config only these checks on */
    private static function checks(array $config): Checks
    {
        return new Checks(BehaviourConfig::from($config + ['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null]));
    }

    /**
     * Records $count page views of visitor str_repeat($v, 32), a minute apart, each a path of its own.
     *
     * @param array<string, mixed> $with
     */
    private function views(SqlAnalyticsStore $store, string $v, int $count, array $with = []): void
    {
        for ($i = 0; $i < $count; $i++) {
            $n = ++$this->n;
            $class = $with['class'] ?? 'visitor';
            $store->record(new Hit(
                day: self::DAY,
                at: self::T0 + $n * 60,
                host: 'example.test',
                path: $with['path'] ?? '/p' . $n,
                query: '',
                kind: $with['kind'] ?? 'html',
                visitor: str_repeat($v, 32),
                class: $class,
                family: null,
                agentKind: null,
                botName: $with['botName'] ?? null,
                signals: $with['signals'] ?? [],
                userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15',
                referrer: null,
                network: null,
                asn: null,
                browser: $class === 'visitor' ? 'Safari' : null,
                os: $class === 'visitor' ? 'Mac' : null,
                device: $class === 'visitor' ? 'desktop' : null,
                sameSiteReferrer: false,
                script: $with['script'] ?? false,
            ));
        }
    }

    /** @return list<array{string, list<string>}> class and signals of the visitor's rows, in time order */
    private function stored(SqlAnalyticsStore $store, string $v): array
    {
        $out = [];
        foreach ($store->rawRows(self::DAY) as $row) {
            if ($row['visitor'] === str_repeat($v, 32)) {
                $out[] = [$row['class'], $row['signals']];
            }
        }

        return $out;
    }
}
