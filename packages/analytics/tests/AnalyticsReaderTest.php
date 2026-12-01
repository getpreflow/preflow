<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests;

use Preflow\Analytics\AnalyticsReader;
use Preflow\Analytics\Store\AnalyticsStore;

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
}
