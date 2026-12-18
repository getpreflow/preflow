<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use Preflow\Analytics\AnalyticsReader;
use Preflow\Analytics\Behaviour\SignalGroups;
use Preflow\Analytics\Events\EventHit;
use Preflow\Analytics\Hit;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\Beacons;
use Preflow\Analytics\Store\SqlAnalyticsStore;

/** The stats a site reads: period totals, the comparison period, the timeline and the lists. */
final class AnalyticsReaderTest extends AnalyticsAppTestCase
{
    private const string A = '198.51.100.7';
    private const string B = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich']);
    }

    private function reader(): AnalyticsReader
    {
        return $this->app()->container()->get(AnalyticsReader::class);
    }

    /** @return array{visitors: int, visits: int, page_views: int} */
    private static function zero(): array
    {
        return ['visitors' => 0, 'visits' => 0, 'page_views' => 0];
    }

    /** Records one counted row straight in the store; $leftMs null means the page never reported. */
    private function row(string $visitor, int $at, ?int $leftMs = null, bool $engaged = false, string $class = 'visitor', array $signals = [], string $path = '/'): void
    {
        $store = $this->app()->container()->get(AnalyticsStore::class);
        $id = bin2hex(random_bytes(16));
        $store->record(new Hit(
            day: '2026-11-10',
            at: $at,
            host: 'example.test',
            path: $path,
            query: '',
            kind: 'html',
            visitor: md5($visitor),
            class: $class,
            family: null,
            agentKind: null,
            botName: null,
            signals: $signals,
            userAgent: self::BROWSER,
            referrer: null,
            network: null,
            asn: null,
            browser: 'Chrome',
            os: 'Mac',
            device: 'desktop',
            id: $id,
            script: $leftMs !== null,
        ));
        if ($leftMs !== null) {
            $this->assertInstanceOf(Beacons::class, $store);
            $this->assertTrue($store->beacon($id, $leftMs, $engaged));
        }
    }

    public function test_engagement_is_null_without_measured_visits(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-10 10:00', self::A);

        $summary = $this->atTime('2026-11-20 12:00', fn () => $this->reader()->summary('2026-11-10', '2026-11-10'));

        $this->assertArrayHasKey('engagement', $summary);
        $this->assertNull($summary['engagement']);
        $this->assertNull($summary['previous_engagement']);
    }

    public function test_engagement_shares_and_rates(): void
    {
        $this->migrate();
        $t = self::zurich('2026-11-10 10:00')->getTimestamp();
        // 10 visits: 4 measured (one bounce), 60 000 ms in all.
        $this->row('a', $t, 20000, true);
        $this->row('a', $t + 10, 10000, true);
        $this->row('b', $t, 5000, false); // the bounce
        $this->row('c', $t, 15000, true);
        $this->row('d', $t, 10000, true);
        foreach (['e', 'f', 'g', 'h', 'i', 'j'] as $visitor) {
            $this->row($visitor, $t);
        }

        $engagement = $this->atTime('2026-11-20 12:00', fn () => $this->reader()->summary('2026-11-10', '2026-11-10'))['engagement'];

        $this->assertSame(['measured_visits' => 4, 'visits' => 10, 'measured_share' => 0.4, 'duration_seconds' => 15.0, 'bounce_rate' => 0.25], $engagement);
        $this->assertNull($this->atTime('2026-11-20 12:00', fn () => $this->reader()->overview('2026-11-10', '2026-11-10'))['summary']['previous_engagement']);
    }

    public function test_suspected_reasons_lists_every_group(): void
    {
        $this->migrate();
        $t = self::zurich('2026-11-10 10:00')->getTimestamp();
        $this->row('a', $t, null, false, 'suspected', ['ua:short', 'beh:volume']);
        $this->row('b', $t, null, false, 'suspected', ['net:dc:Cloud']);

        $reasons = $this->atTime('2026-11-20 12:00', fn () => $this->reader()->suspectedReasons('2026-11-10', '2026-11-10'));

        $this->assertSame(array_keys(SignalGroups::GROUPS), array_keys($reasons));
        $this->assertSame(1, $reasons['user_agent']);
        $this->assertSame(1, $reasons['volume']);
        $this->assertSame(1, $reasons['datacenter']);
        $this->assertSame(0, $reasons['swarm']);
    }

    public function test_summary_sums_daily_visitors_and_says_so(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-10 10:00', self::A);
        $this->hitAt('2026-11-10 10:10', self::A); // the same visit, a second page view
        $this->hitAt('2026-11-10 11:00', self::B);
        $this->hitAt('2026-11-11 10:00', self::A); // A comes back the next day: counted again

        $summary = $this->atTime('2026-11-20 12:00', fn () => $this->reader()->summary('2026-11-10', '2026-11-11'));

        $this->assertSame(['from' => '2026-11-10', 'to' => '2026-11-11'], $summary['period']);
        $this->assertSame(['visitors' => 3, 'visits' => 3, 'page_views' => 4], $summary['totals']['visitor']);
        foreach (['ai', 'bot', 'suspected'] as $class) {
            $this->assertSame(self::zero(), $summary['totals'][$class]);
        }
        $this->assertSame(0, $summary['totals']['not_found']);
        $this->assertSame(['visitor', 'ai', 'bot', 'suspected', 'not_found'], array_keys($summary['totals']));
        $this->assertTrue($summary['visitors_counted_per_day']);
        $this->assertSame('A person who comes back on another day counts again.', $summary['note']);
        $this->assertSame(AnalyticsReader::NOTE, $summary['note']);
    }

    public function test_previous_period_is_the_same_length_directly_before(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-02 10:00', self::A); // before the previous period
        $this->hitAt('2026-11-03 10:00', self::A); // first day of the previous period
        $this->hitAt('2026-11-09 10:00', self::B); // last day of the previous period
        $this->hitAt('2026-11-10 10:00', self::A); // the period

        $summary = $this->atTime('2026-11-20 12:00', fn () => $this->reader()->summary('2026-11-10', '2026-11-16'));

        $this->assertSame(['from' => '2026-11-03', 'to' => '2026-11-09'], $summary['previous']);
        $this->assertSame(['visitors' => 2, 'visits' => 2, 'page_views' => 2], $summary['previous_totals']['visitor']);
        $this->assertSame(['visitors' => 1, 'visits' => 1, 'page_views' => 1], $summary['totals']['visitor']);

        $oneDay = $this->atTime('2026-11-20 12:00', fn () => $this->reader()->summary('2024-03-01', '2024-03-01'));
        $this->assertSame(['from' => '2024-02-29', 'to' => '2024-02-29'], $oneDay['previous'], 'across a leap month end');
    }

    public function test_overview_is_the_summary_and_both_timelines_from_one_read(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-03 10:00', self::A); // first day of the previous period
        $this->hitAt('2026-11-09 10:00', self::B); // last day of the previous period
        $this->hitAt('2026-11-10 10:00', self::A); // first day of the period
        $this->hitAt('2026-11-16 10:00', self::B); // last day of the period

        [$overview, $timeline, $previous] = $this->atTime('2026-11-20 12:00', fn () => [
            $this->reader()->overview('2026-11-10', '2026-11-16'),
            $this->reader()->timeline('2026-11-10', '2026-11-16'),
            $this->reader()->timeline('2026-11-03', '2026-11-09'),
        ]);

        $this->assertSame(['summary', 'timeline', 'previous_timeline'], array_keys($overview));
        $summary = $overview['summary'];
        $this->assertSame(['from' => '2026-11-03', 'to' => '2026-11-09'], $summary['previous']);
        $this->assertSame(['visitors' => 2, 'visits' => 2, 'page_views' => 2], $summary['totals']['visitor']);
        $this->assertSame(['visitors' => 2, 'visits' => 2, 'page_views' => 2], $summary['previous_totals']['visitor']);
        $this->assertSame(['2026-11-03', '2026-11-09', '2026-11-10', '2026-11-16'], $summary['provisional_days'], 'the days with hits, not finalised yet');
        $this->assertSame($timeline, $overview['timeline']);
        $this->assertSame($previous, $overview['previous_timeline']);
        $this->assertSame(1, $overview['timeline'][0]['visitors']['visitor']);
        $this->assertSame(1, $overview['previous_timeline'][6]['visitors']['visitor']);

        // One store read covers both periods.
        $store = $this->createMock(AnalyticsStore::class);
        $store->expects($this->once())->method('days')->with('2026-11-03', '2026-11-16')->willReturn([]);
        $reader = new AnalyticsReader($store, new \DateTimeZone('UTC'));
        $empty = $this->atTime('2026-11-20 12:00', fn () => $reader->overview('2026-11-10', '2026-11-16'));
        $this->assertCount(7, $empty['timeline']);
        $this->assertCount(7, $empty['previous_timeline']);
    }

    public function test_provisional_days_are_listed(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-10 10:00', self::A);
        $this->hitAt('2026-11-11 10:00', self::A);
        $this->app()->container()->get(AnalyticsStore::class)->finalise('2026-11-10');

        // 01:00 on the 12th: the 11th ended less than two hours ago, the 12th is today.
        [$summary, $timeline] = $this->atTime('2026-11-12 01:00', fn () => [
            $this->reader()->summary('2026-11-08', '2026-11-12'),
            $this->reader()->timeline('2026-11-08', '2026-11-12'),
        ]);

        $this->assertSame(['2026-11-11', '2026-11-12'], $summary['provisional_days']);
        $this->assertSame(
            ['2026-11-08' => true, '2026-11-09' => true, '2026-11-10' => true, '2026-11-11' => false, '2026-11-12' => false],
            array_column($timeline, 'final', 'day'),
        );
    }

    public function test_timeline_fills_empty_days(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-10 10:00', self::A);
        $this->hitAt('2026-11-12 10:00', self::A);
        $this->hitAt('2026-11-12 10:05', self::A);

        $timeline = $this->atTime('2026-11-20 12:00', fn () => $this->reader()->timeline('2026-11-09', '2026-11-12'));

        $this->assertSame(['2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12'], array_column($timeline, 'day'));
        $zeros = ['visitor' => 0, 'ai' => 0, 'bot' => 0, 'suspected' => 0];
        $this->assertSame(
            ['day' => '2026-11-11', 'final' => true, 'visitors' => $zeros, 'visits' => $zeros, 'page_views' => $zeros, 'not_found' => 0],
            $timeline[2],
        );
        $this->assertSame($zeros, $timeline[0]['page_views']);
        $this->assertSame(1, $timeline[1]['visitors']['visitor']);
        $this->assertSame(2, $timeline[3]['page_views']['visitor']);
        $this->assertSame(1, $timeline[3]['visits']['visitor']);
    }

    public function test_bad_ranges_throw_with_the_reason(): void
    {
        $this->migrate();
        $reader = $this->reader();
        $cases = [
            'not a date' => [fn () => $reader->summary('2026-13-01', '2026-12-01'), '"from" is not a date (Y-m-d): "2026-13-01".'],
            'no such day' => [fn () => $reader->timeline('2026-11-01', '2026-11-31'), '"to" is not a date (Y-m-d): "2026-11-31".'],
            'short year' => [fn () => $reader->aiAgents('26-11-01', '2026-11-02'), '"from" is not a date (Y-m-d): "26-11-01".'],
            'reversed' => [fn () => $reader->bots('2026-11-12', '2026-11-10'), '"from" (2026-11-12) is after "to" (2026-11-10).'],
            'too long' => [fn () => $reader->notFound('2025-01-01', '2026-01-02'), 'The range is 367 days; at most 366 are read at once.'],
            'class' => [fn () => $reader->topPages('2026-11-01', '2026-11-02', 'human'), 'class must be one of visitor, ai, bot, suspected; "human" is not.'],
            'limit' => [fn () => $reader->topPages('2026-11-01', '2026-11-02', limit: 0), 'limit must be 1 to 100; 0 is not.'],
            'offset' => [fn () => $reader->topPages('2026-11-01', '2026-11-02', offset: -1), 'offset must be 0 or more; -1 is not.'],
            'bots limit' => [fn () => $reader->bots('2026-11-01', '2026-11-02', 101), 'limit must be 1 to 100; 101 is not.'],
        ];
        foreach ($cases as $name => [$call, $reason]) {
            try {
                $call();
                $this->fail("{$name}: no exception");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($reason, $e->getMessage(), $name);
            }
        }

        // 366 days is allowed (a leap year).
        $this->assertCount(366, $this->atTime('2026-11-20 12:00', fn () => $reader->timeline('2024-01-01', '2024-12-31')));
    }

    public function test_lists_answer_the_store_rows_and_the_range_defaults_to_the_last_30_days(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-10 10:00', self::A);

        [$pages, $range, $partial] = $this->atTime('2026-11-20 12:00', fn () => [
            $this->reader()->topPages('2026-11-10', '2026-11-10'),
            $this->reader()->range(null, null),
            $this->reader()->range(null, '2026-11-15'),
        ]);

        $this->assertSame([['host' => 'example.test', 'path' => '/', 'views' => 1, 'visitors' => 1]], $pages);
        $this->assertSame(['2026-10-22', '2026-11-20'], $range, 'thirty days ending today');
        $this->assertSame(['2026-10-17', '2026-11-15'], $partial, 'thirty days ending at "to"');
        $this->assertSame([], $this->reader()->aiAgents('2026-11-10', '2026-11-10'));
        $this->assertSame([], $this->reader()->bots('2026-11-10', '2026-11-10'));
        $this->assertSame([], $this->reader()->notFound('2026-11-10', '2026-11-10'));
    }

    public function test_entry_and_exit_pages(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-10 10:00', self::A);
        $this->hitAt('2026-11-10 10:05', self::A);
        $this->hitAt('2026-11-10 11:00', self::B);

        [$entry, $exit, $paged] = $this->atTime('2026-11-20 12:00', fn () => [
            $this->reader()->entryPages('2026-11-10', '2026-11-10'),
            $this->reader()->exitPages('2026-11-10', '2026-11-10'),
            $this->reader()->entryPages('2026-11-10', '2026-11-10', 1, 1),
        ]);

        $this->assertSame([['host' => 'example.test', 'path' => '/', 'visits' => 2]], $entry);
        $this->assertSame($entry, $exit);
        $this->assertSame([], $paged);
        foreach ([
            'limit' => [fn () => $this->reader()->entryPages('2026-11-10', '2026-11-10', 0), 'limit must be 1 to 100; 0 is not.'],
            'offset' => [fn () => $this->reader()->exitPages('2026-11-10', '2026-11-10', 10, -1), 'offset must be 0 or more; -1 is not.'],
            'range' => [fn () => $this->reader()->exitPages('2026-11-12', '2026-11-10'), '"from" (2026-11-12) is after "to" (2026-11-10).'],
        ] as $name => [$call, $reason]) {
            try {
                $call();
                $this->fail("{$name}: no exception");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($reason, $e->getMessage(), $name);
            }
        }
    }

    public function test_devices_by_dimension(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-10 10:00', self::A);
        $this->hitAt('2026-11-10 11:00', self::B);

        $reader = $this->reader();
        $devices = $reader->devices('2026-11-10', '2026-11-10');
        $this->assertSame($devices, $reader->devices('2026-11-10', '2026-11-10', 'device', 10));
        $this->assertSame(2, array_sum(array_column($devices, 'visitors')));
        $this->assertSame(['name', 'visitors'], array_keys($devices[0]));
        foreach (['browser', 'os'] as $dimension) {
            $rows = $reader->devices('2026-11-10', '2026-11-10', $dimension);
            $this->assertSame(2, array_sum(array_column($rows, 'visitors')), $dimension);
        }
        $this->assertCount(1, $reader->devices('2026-11-10', '2026-11-10', 'browser', 1));
    }

    public function test_an_unknown_dimension_is_refused(): void
    {
        $this->migrate();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('dimension must be one of device, browser, os; "screen" is not.');
        $this->reader()->devices('2026-11-10', '2026-11-10', 'screen');
    }

    public function test_a_store_without_visit_stats_answers_empty(): void
    {
        $reader = new AnalyticsReader($this->createStub(AnalyticsStore::class), new \DateTimeZone('UTC'));

        $this->assertSame([], $reader->entryPages('2026-11-10', '2026-11-10'));
        $this->assertSame([], $reader->exitPages('2026-11-10', '2026-11-10'));
        $this->assertSame([], $reader->devices('2026-11-10', '2026-11-10', 'os'));
    }

    /** One counted page view straight in the store, with the 0.107 dimensions. */
    private function view(string $visitor, int $at, array $with = []): void
    {
        $this->app()->container()->get(AnalyticsStore::class)->record(new Hit(
            day: $with['day'] ?? '2026-11-10',
            at: $at,
            host: 'example.test',
            path: '/',
            query: '',
            kind: 'html',
            visitor: md5($visitor),
            class: 'visitor',
            family: null,
            agentKind: null,
            botName: null,
            signals: [],
            userAgent: self::BROWSER,
            referrer: $with['referrer'] ?? null,
            network: null,
            asn: null,
            browser: 'Chrome',
            os: 'Mac',
            device: 'desktop',
            sameSiteReferrer: isset($with['referrer']) ? false : null,
            source: $with['source'] ?? '(direct)',
            utmMedium: $with['utmMedium'] ?? null,
            utmCampaign: $with['utmCampaign'] ?? null,
            utmContent: $with['utmContent'] ?? null,
            utmTerm: $with['utmTerm'] ?? null,
            country: $with['country'] ?? null,
        ));
    }

    private function event(string $visitor, int $at, string $name, array $properties = [], string $day = '2026-11-10'): void
    {
        $this->app()->container()->get(AnalyticsStore::class)->recordEvent(new EventHit($day, $at, md5($visitor), 'visitor', [], 'app', $name, $properties));
    }

    public function test_sources_referrers_campaigns_and_countries(): void
    {
        $this->migrate();
        $t = self::zurich('2026-11-10 10:00')->getTimestamp();
        $this->view('a', $t, ['source' => 'Google', 'referrer' => 'www.google.ch/', 'utmMedium' => 'cpc', 'utmCampaign' => 'spring', 'utmContent' => 'ad1', 'utmTerm' => 'games', 'country' => 'CH']);
        $this->view('b', $t, ['source' => 'Google', 'referrer' => 'www.google.ch/', 'country' => 'DE']);
        $this->view('c', $t);

        $reader = $this->reader();
        $this->assertSame([['name' => 'Google', 'visitors' => 2, 'visits' => 2], ['name' => '(direct)', 'visitors' => 1, 'visits' => 1]], $reader->sources('2026-11-10', '2026-11-10'));
        $this->assertSame([['name' => '(direct)', 'visitors' => 1, 'visits' => 1]], $reader->sources('2026-11-10', '2026-11-10', 1, 1), 'offset');
        $this->assertSame([['name' => 'www.google.ch/', 'visitors' => 2, 'visits' => 2]], $reader->referrers('2026-11-10', '2026-11-10'));
        $this->assertSame([['name' => 'spring', 'visitors' => 1, 'visits' => 1]], $reader->campaigns('2026-11-10', '2026-11-10'));
        foreach (['utm_medium' => 'cpc', 'utm_campaign' => 'spring', 'utm_content' => 'ad1', 'utm_term' => 'games'] as $dimension => $value) {
            $this->assertSame([['name' => $value, 'visitors' => 1, 'visits' => 1]], $reader->campaigns('2026-11-10', '2026-11-10', $dimension), $dimension);
        }
        $this->assertSame(
            [['name' => 'CH', 'visitors' => 1, 'visits' => 1], ['name' => 'DE', 'visitors' => 1, 'visits' => 1], ['name' => 'unknown', 'visitors' => 1, 'visits' => 1]],
            $reader->countries('2026-11-10', '2026-11-10'),
            'unknown stays data: the page words it',
        );
        $this->assertCount(1, $reader->countries('2026-11-10', '2026-11-10', 1));
    }

    public function test_the_new_lists_validate_as_the_others(): void
    {
        $this->migrate();
        $reader = $this->reader();
        foreach ([
            'dimension' => [fn () => $reader->campaigns('2026-11-10', '2026-11-10', 'source'), 'dimension must be one of utm_medium, utm_campaign, utm_content, utm_term; "source" is not.'],
            'limit' => [fn () => $reader->sources('2026-11-10', '2026-11-10', 101), 'limit must be 1 to 100; 101 is not.'],
            'offset' => [fn () => $reader->referrers('2026-11-10', '2026-11-10', 10, -1), 'offset must be 0 or more; -1 is not.'],
            'range' => [fn () => $reader->countries('2026-11-12', '2026-11-10'), '"from" (2026-11-12) is after "to" (2026-11-10).'],
            'event limit' => [fn () => $reader->events('2026-11-10', '2026-11-10', 0), 'limit must be 1 to 100; 0 is not.'],
            'event name' => [fn () => $reader->eventProperties('2026-11-10', '2026-11-10', ''), 'name must not be empty.'],
            'export table' => [fn () => $reader->export('users', '2026-11-10', '2026-11-10'), 'table must be one of ' . implode(', ', array_keys(AnalyticsReader::EXPORT_COLUMNS)) . '; "users" is not.'],
            'export range' => [fn () => $reader->export('days', '2026-11-12', '2026-11-10'), '"from" (2026-11-12) is after "to" (2026-11-10).'],
        ] as $name => [$call, $reason]) {
            try {
                $call();
                $this->fail("{$name}: no exception");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($reason, $e->getMessage(), $name);
            }
        }
    }

    public function test_events_and_their_properties(): void
    {
        $this->migrate();
        $t = self::zurich('2026-11-10 10:00')->getTimestamp();
        $this->event('a', $t, 'signup', ['plan' => 'pro']);
        $this->event('b', $t, 'signup', ['plan' => 'free']);
        $this->event('a', $t + 5, 'newsletter');

        $reader = $this->reader();
        $this->assertSame([['name' => 'signup', 'count' => 2, 'visitors' => 2], ['name' => 'newsletter', 'count' => 1, 'visitors' => 1]], $reader->events('2026-11-10', '2026-11-10'));
        $this->assertSame([['name' => 'newsletter', 'count' => 1, 'visitors' => 1]], $reader->events('2026-11-10', '2026-11-10', 1, 1));
        $this->assertSame(
            [['property' => 'plan', 'value' => 'free', 'count' => 1, 'visitors' => 1], ['property' => 'plan', 'value' => 'pro', 'count' => 1, 'visitors' => 1]],
            $reader->eventProperties('2026-11-10', '2026-11-10', 'signup'),
        );
        $this->assertSame([], $reader->eventProperties('2026-11-10', '2026-11-10', 'newsletter'));
    }

    public function test_availability_says_what_the_data_can_show(): void
    {
        $this->migrate();
        $reader = $this->reader();
        $this->assertSame(['countries' => false, 'countries_since' => null, 'events_since' => null], $reader->availability());

        $store = $this->app()->container()->get(SqlAnalyticsStore::class);
        $t = self::zurich('2026-11-10 10:00')->getTimestamp();
        $this->view('a', $t, ['country' => 'CH']);
        $this->event('a', $t, 'signup', [], '2026-11-12');
        $this->assertSame(['countries' => false, 'countries_since' => '2026-11-10', 'events_since' => '2026-11-12'], $reader->availability(), 'no country range stored: the country panel stays hidden');

        $store->replaceCountries([['start_hex' => str_repeat('0', 32), 'end_hex' => str_repeat('f', 32), 'code' => 'CH']]);
        $this->assertTrue($reader->availability()['countries']);
        $off = new AnalyticsReader($store, new \DateTimeZone('UTC'), geo: false);
        $this->assertFalse($off->availability()['countries'], 'geo off');
    }

    public function test_a_store_without_the_new_abilities_answers_empty(): void
    {
        $reader = new AnalyticsReader($this->createStub(AnalyticsStore::class), new \DateTimeZone('UTC'));

        $this->assertSame([], $reader->sources('2026-11-10', '2026-11-10'));
        $this->assertSame([], $reader->referrers('2026-11-10', '2026-11-10'));
        $this->assertSame([], $reader->campaigns('2026-11-10', '2026-11-10'));
        $this->assertSame([], $reader->countries('2026-11-10', '2026-11-10'));
        $this->assertSame([], $reader->events('2026-11-10', '2026-11-10'));
        $this->assertSame([], $reader->eventProperties('2026-11-10', '2026-11-10', 'signup'));
        $this->assertSame(['countries' => false, 'countries_since' => null, 'events_since' => null], $reader->availability());
        $this->assertSame([], iterator_to_array($reader->export('pages', '2026-11-10', '2026-11-10'), false));
    }

    public function test_export_is_the_whole_table_with_the_documented_columns(): void
    {
        $this->migrate();
        $t = self::zurich('2026-11-10 10:00')->getTimestamp();
        for ($i = 0; $i < 150; $i++) {
            $this->row('v' . $i, $t + $i, path: "/p{$i}");
        }

        $rows = iterator_to_array($this->reader()->export('pages', '2026-11-10', '2026-11-10'), false);

        $this->assertCount(150, $rows);
        $this->assertSame(AnalyticsReader::EXPORT_COLUMNS['pages'], array_keys($rows[0]));
        $this->assertSame(['days' => ['day', 'class', 'visitors', 'visits', 'page_views', 'provisional'], 'pages' => ['host', 'path', 'views', 'visitors']], array_intersect_key(AnalyticsReader::EXPORT_COLUMNS, ['days' => 1, 'pages' => 1]));
        $this->assertSame(
            ['days', 'pages', 'entry_pages', 'exit_pages', 'sources', 'referrers', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'countries', 'devices', 'browsers', 'os', 'events', 'event_properties', 'ai', 'bots'],
            array_keys(AnalyticsReader::EXPORT_COLUMNS),
        );
    }

    public function test_change(): void
    {
        $this->assertSame(10.0, AnalyticsReader::change(110, 100));
        $this->assertSame(-50.0, AnalyticsReader::change(50, 100));
        $this->assertSame(0.0, AnalyticsReader::change(100, 100));
        $this->assertSame(33.3, AnalyticsReader::change(4, 3));
        $this->assertNull(AnalyticsReader::change(0, 0));
        $this->assertNull(AnalyticsReader::change(5, 0));
    }
}
