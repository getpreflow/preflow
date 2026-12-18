<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Behaviour;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Behaviour\BehaviourConfig;
use Preflow\Analytics\Behaviour\Checks;
use Preflow\Analytics\Behaviour\DayScoring;
use Preflow\Analytics\Classify\AiAgents;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Classify\StoredRowClassifier;
use Preflow\Analytics\Hit;
use Preflow\Analytics\Lists\DatacenterNames;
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

    private const string SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';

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

        // A burst day: 25 bare single views in one hour, the multi-page and bot rows around them stay.
        for ($i = 0; $i < 25; $i++) {
            $this->views($store, "q{$i}", 1);
        }
        $burst = new DayScoring($store, self::checks(['burst' => ['factor' => 5.0, 'min' => 20]]), null);
        $plan = $burst->plan(self::DAY);
        $this->assertSame(['visitor_days' => 25, 'page_views' => 25], $plan->toSuspected['burst']);
        $burst->apply(self::DAY, $plan);
        $this->assertSame(array_fill(0, 25, ['suspected', ['beh:burst']]), array_map(fn (int $i): array => $this->stored($store, "q{$i}")[0], range(0, 24)));
        $this->assertSame(array_fill(0, 6, ['visitor', []]), $this->stored($store, 'a'));
        $this->assertSame([], $burst->plan(self::DAY)->changes, 'scoring the burst day twice changes nothing the second time');

        $strict = new DayScoring($store, self::checks(['burst' => ['factor' => 5.0, 'min' => 30]]), null);
        $undo = $strict->plan(self::DAY);
        $this->assertSame(['visitor_days' => 25, 'page_views' => 25], $undo->toVisitor);
        $strict->apply(self::DAY, $undo);
        $this->assertSame(['visitor', []], $this->stored($store, 'q0')[0], 'a raised min moves them back');
    }

    public function test_no_script_counts_a_script_event_but_not_an_app_event(): void
    {
        $store = $this->store();
        $named = str_repeat('1', 32);
        $appOnly = str_repeat('2', 32);
        $this->views($store, 'a', 1, ['script' => true, 'id' => $named]);
        $this->views($store, 'b', 1, ['script' => true, 'id' => $appOnly]);
        $this->views($store, 'c', 1, ['script' => true]);
        $this->views($store, 'd', 1);
        $this->assertTrue($store->scriptEvent($named, 'outbound', ['url' => 'example.org/a'], 5));
        $this->assertTrue($store->recordEvent(new \Preflow\Analytics\Events\EventHit(self::DAY, self::T0 + 5, self::vid('b'), 'visitor', [], 'app', 'signup', [], $appOnly)));

        $scoring = new DayScoring($store, self::checks(['no_script' => 1]), null);
        $scoring->apply(self::DAY, $scoring->plan(self::DAY));

        $this->assertSame([['visitor', []]], $this->stored($store, 'a'), 'a script event reported back');
        $this->assertSame([['suspected', ['beh:no_script']]], $this->stored($store, 'b'), 'an app event never counts');
        $this->assertSame([['suspected', ['beh:no_script']]], $this->stored($store, 'c'));
        $this->assertSame([['visitor', []]], $this->stored($store, 'd'), 'a page sent without the script never counts');
    }

    public function test_burst_counts_hours_in_the_analytics_timezone_and_skips_campaign_views(): void
    {
        $store = $this->store();
        // 25 bare views spread over 10:00-10:58 UTC: one UTC hour, two hours at +05:30.
        for ($i = 0; $i < 25; $i++) {
            $this->views($store, "q{$i}", 1, ['at' => self::T0 + $i * 140]);
        }
        $checks = self::checks(['burst' => ['factor' => 5.0, 'min' => 20]]);

        $this->assertSame(25, (new DayScoring($store, $checks, null, new \DateTimeZone('UTC')))->plan(self::DAY)->toSuspected['burst']['visitor_days']);
        $this->assertSame(0, (new DayScoring($store, $checks, null, new \DateTimeZone('Asia/Kolkata')))->plan(self::DAY)->toSuspected['burst']['visitor_days'], 'two local hours, 12 and 13 views: under min');

        // Campaign views (any utm_* or ref with a value) are not bare; an empty value and other keys are.
        $store = $this->store();
        $queries = ['utm_source=news', 'utm_medium=email', 'utm_campaign=x', 'ref=friend', '', 'utm_source=', 'page=2'];
        foreach ($queries as $i => $query) {
            for ($k = 0; $k < 3; $k++) {
                $this->views($store, "w{$i}{$k}", 1, ['query' => $query]);
            }
        }
        $plan = (new DayScoring($store, self::checks(['burst' => ['factor' => 5.0, 'min' => 9]]), null, new \DateTimeZone('UTC')))->plan(self::DAY);
        $this->assertSame(9, $plan->toSuspected['burst']['visitor_days'], 'the empty, the empty utm_source and page=2 views: 3 x 3');
    }

    public function test_burst_buckets_the_hours_of_real_dst_days(): void
    {
        $zurich = new \DateTimeZone('Europe/Zurich');
        $checks = self::checks(['burst' => ['factor' => 5.0, 'min' => 20]]);
        $at = static fn (string $utc): int => (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();

        // 2026-10-25, a 25-hour day: 00:xx UTC and 01:xx UTC are both local 02:xx. 12 + 12 reach min 20 together.
        $store = $this->store();
        for ($i = 0; $i < 12; $i++) {
            $this->views($store, "x{$i}", 1, ['day' => '2026-10-25', 'at' => $at('2026-10-25 00:00:00') + $i * 60]);
            $this->views($store, "y{$i}", 1, ['day' => '2026-10-25', 'at' => $at('2026-10-25 01:00:00') + $i * 60]);
        }
        $this->assertSame(24, (new DayScoring($store, $checks, null, $zurich))->plan('2026-10-25')->toSuspected['burst']['visitor_days'], 'the repeated hour fills one bucket');
        $this->assertSame(0, (new DayScoring($store, $checks, null, new \DateTimeZone('UTC')))->plan('2026-10-25')->toSuspected['burst']['visitor_days'], 'two UTC hours of 12 stay under min');

        // 2026-03-29, a 23-hour day: 00:xx UTC is local 01:xx, 01:xx UTC is local 03:xx; local 02 never occurs.
        $store = $this->store();
        for ($i = 0; $i < 19; $i++) {
            $this->views($store, "x{$i}", 1, ['day' => '2026-03-29', 'at' => $at('2026-03-29 00:00:00') + $i * 60]);
            $this->views($store, "y{$i}", 1, ['day' => '2026-03-29', 'at' => $at('2026-03-29 01:00:00') + $i * 60]);
        }
        $this->assertSame(0, (new DayScoring($store, $checks, null, $zurich))->plan('2026-03-29')->toSuspected['burst']['visitor_days'], 'local 01 and 03 are two buckets of 19, never one of 38');
        $this->views($store, 'z1', 1, ['day' => '2026-03-29', 'at' => $at('2026-03-29 01:30:00')]);
        $plan = (new DayScoring($store, $checks, null, $zurich))->plan('2026-03-29');
        $this->assertSame(20, $plan->toSuspected['burst']['visitor_days'], 'the 20th view of local 03 makes a burst of that hour only');
        $this->assertSame($plan->changes, (new DayScoring($store, $checks, null, $zurich))->plan('2026-03-29')->changes, 'scoring twice gives the same rows');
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
        foreach (['timing', 'crawl', 'no_script', 'swarm', 'burst'] as $check) {
            $this->assertSame(self::ZERO, $score->toSuspected[$check], $check);
        }
        $this->assertCount(9, $score->changes);
        $this->assertSame(array_fill(0, 3, ['suspected', ['beh:no_script']]), $this->stored($store, 'a'), 'planning changes nothing');
        $this->assertSame(array_fill(0, 6, ['visitor', []]), $this->stored($store, 'b'));
    }

    public function test_rows_classed_again_are_counted_per_class_pair(): void
    {
        $store = $this->store();
        // A library's request stored as suspected (as before ua:lib made it a bot), twice, and one not_found.
        $this->views($store, 'c', 2, ['class' => 'suspected', 'signals' => ['ua:short'], 'userAgent' => 'curl/8.4.0']);
        $this->views($store, 'c', 1, ['class' => 'suspected', 'signals' => ['ua:short'], 'userAgent' => 'curl/8.4.0', 'kind' => 'not_found']);
        $this->views($store, 'a', 2);

        $score = (new DayScoring($store, self::checks([]), $this->classifier()))->plan(self::DAY);

        $this->assertSame(['suspected' => ['bot' => ['visitor_days' => 1, 'page_views' => 2]]], $score->reclassed);
        $this->assertSame(self::ZERO, $score->toVisitor);
        $this->assertSame(array_fill(0, 3, 'suspected'), array_column($this->stored($store, 'c'), 0), 'planning changes nothing');
    }

    public function test_repeatable_on_the_live_path_with_the_classifier(): void
    {
        $store = $this->store();
        $this->views($store, 'a', 6);
        $this->views($store, 'b', 2);
        $this->views($store, 'c', 2, ['class' => 'suspected', 'signals' => ['ua:short'], 'userAgent' => 'curl/8.4.0']);
        $scoring = new DayScoring($store, self::checks(['volume' => 5]), $this->classifier());

        $first = $scoring->plan(self::DAY);
        $this->assertSame(['visitor_days' => 1, 'page_views' => 6], $first->toSuspected['volume']);
        $this->assertSame(['suspected' => ['bot' => ['visitor_days' => 1, 'page_views' => 2]]], $first->reclassed);
        $scoring->apply(self::DAY, $first);
        $this->assertSame(array_fill(0, 6, 'suspected'), array_column($this->stored($store, 'a'), 0));
        $this->assertSame(array_fill(0, 2, 'bot'), array_column($this->stored($store, 'c'), 0));

        $second = $scoring->plan(self::DAY);
        $this->assertSame([], $second->changes, 'the live path scores a day the same way twice');
        $this->assertSame([], $second->reclassed);
        $this->assertSame(self::ZERO, $second->toVisitor);
        foreach (Checks::NAMES as $check) {
            $this->assertSame(self::ZERO, $second->toSuspected[$check], $check);
        }
    }

    public function test_a_value_longer_than_its_column_is_no_change_the_second_time(): void
    {
        $store = $this->store();
        $token = str_repeat('Z', 140);
        $this->views($store, 'a', 1, ['userAgent' => 'Mozilla/5.0 (compatible; ' . $token . '/1.0)']);
        $scoring = new DayScoring($store, self::checks([]), $this->classifier([$token => ['family' => str_repeat('F', 70), 'kind' => 'user']]));

        $first = $scoring->plan(self::DAY);
        $this->assertCount(1, $first->changes);
        $scoring->apply(self::DAY, $first);
        $row = iterator_to_array($store->rawRows(self::DAY))[0];
        $this->assertSame('ai', $row['class']);
        $this->assertSame(128, strlen((string) $row['botName']));
        $this->assertSame(64, strlen((string) $row['family']));

        $this->assertSame([], $scoring->plan(self::DAY)->changes, 'compared as the store writes it, cut to its column');
    }

    /** @param array<string, array{family: string, kind: 'crawler'|'user'}> $agents */
    private function classifier(array $agents = []): StoredRowClassifier
    {
        return new StoredRowClassifier(new Classifier(new AiAgents($agents)), new DatacenterNames());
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
        $this->assertSame([], $score->reclassed);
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
        return new Checks(BehaviourConfig::from($config + ['volume' => null, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null, 'burst' => null]));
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
                day: $with['day'] ?? self::DAY,
                at: $with['at'] ?? self::T0 + $n * 60,
                host: 'example.test',
                path: $with['path'] ?? '/p' . $n,
                query: $with['query'] ?? '',
                kind: $with['kind'] ?? 'html',
                visitor: self::vid($v),
                class: $class,
                family: null,
                agentKind: null,
                botName: $with['botName'] ?? null,
                signals: $with['signals'] ?? [],
                userAgent: $with['userAgent'] ?? self::SAFARI,
                referrer: $with['referrer'] ?? null,
                network: null,
                asn: null,
                browser: $class === 'visitor' ? 'Safari' : null,
                os: $class === 'visitor' ? 'Mac' : null,
                device: $class === 'visitor' ? 'desktop' : null,
                sameSiteReferrer: false,
                id: $with['id'] ?? null,
                script: $with['script'] ?? false,
            ));
        }
    }

    private static function vid(string $v): string
    {
        return strlen($v) === 1 ? str_repeat($v, 32) : md5($v);
    }

    /** @return list<array{string, list<string>}> class and signals of the visitor's rows, in time order */
    private function stored(SqlAnalyticsStore $store, string $v): array
    {
        $out = [];
        foreach ($store->rawRows(self::DAY) as $row) {
            if ($row['visitor'] === self::vid($v)) {
                $out[] = [$row['class'], $row['signals']];
            }
        }

        return $out;
    }
}
