<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Analytics;

use PHPUnit\Framework\TestCase;
use Preflow\Folio\Analytics\TimelineChart;

/** The geometry of the chart over time: round top, bars, previous line, ticks and date labels. */
final class TimelineChartTest extends TestCase
{
    /**
     * @param list<int> $values visitors per day, starting 2026-11-01
     * @return list<array<string, mixed>>
     */
    private static function days(array $values, string $start = '2026-11-01', bool $lastFinal = true): array
    {
        $days = [];
        foreach ($values as $i => $value) {
            $days[] = [
                'day' => (new \DateTimeImmutable($start))->modify("+$i days")->format('Y-m-d'),
                'final' => $lastFinal || $i < count($values) - 1,
                'visitors' => ['visitor' => $value, 'ai' => 99],
                'visits' => ['visitor' => $value * 2],
                'page_views' => ['visitor' => $value * 3],
                'not_found' => 0,
            ];
        }

        return $days;
    }

    public function test_bars_scale_to_the_round_top(): void
    {
        $chart = TimelineChart::build(self::days([0, 37, 12]), self::days([0, 0, 0], '2026-10-29'), 'visitors');

        $this->assertSame(1000, $chart['width']);
        $this->assertSame(240, $chart['height']);
        $this->assertEqualsWithDelta(240 * 37 / 40, $chart['bars'][1]['height'], 0.01);
        $this->assertEqualsWithDelta(240 - 240 * 37 / 40, $chart['bars'][1]['y'], 0.01);
        $this->assertSame(0.0, $chart['bars'][0]['height']);
        $this->assertSame(37, $chart['bars'][1]['value']);
        $this->assertSame('2026-11-02', $chart['bars'][1]['day']);
        $this->assertSame(['0', '10', '20', '30', '40'], array_column($chart['ticks'], 'label'));
        $this->assertEqualsWithDelta(240.0, $chart['ticks'][0]['y'], 0.01);
        $this->assertEqualsWithDelta(0.0, $chart['ticks'][4]['y'], 0.01);

        $small = TimelineChart::build(self::days([1, 3, 2]), [], 'visitors');
        $this->assertSame(['0', '1', '2', '3'], array_column($small['ticks'], 'label'));

        $nine = TimelineChart::build(self::days([9, 1]), [], 'visitors');
        $this->assertSame(['0', '5', '10'], array_column($nine['ticks'], 'label'));
        $this->assertEqualsWithDelta(240 * 9 / 10, $nine['bars'][0]['height'], 0.01);
    }

    public function test_the_larger_series_sets_the_top(): void
    {
        $chart = TimelineChart::build(self::days([5, 5]), self::days([40, 1], '2026-10-30'), 'visitors');

        $this->assertSame('0', $chart['ticks'][0]['label']);
        $this->assertSame('40', end($chart['ticks'])['label']);
    }

    public function test_the_metric_picks_the_value_and_only_visitors_count(): void
    {
        $chart = TimelineChart::build(self::days([4]), [], 'page_views');

        $this->assertSame(12, $chart['bars'][0]['value']);
        $this->assertSame(4, TimelineChart::build(self::days([4]), [], 'visitors')['bars'][0]['value'], 'not the ai class');
    }

    public function test_all_zero_draws_flat_bars_and_no_previous_line(): void
    {
        $chart = TimelineChart::build(self::days([0, 0, 0]), self::days([0, 0, 0], '2026-10-29'), 'visitors');

        $this->assertSame('', $chart['previous']);
        $this->assertSame(['0', '1'], array_column($chart['ticks'], 'label'));
        foreach ($chart['bars'] as $bar) {
            $this->assertSame(0.0, $bar['height']);
        }
    }

    public function test_no_previous_line_when_that_period_is_empty(): void
    {
        $chart = TimelineChart::build(self::days([3, 8]), self::days([0, 0], '2026-10-30'), 'visitors');
        $this->assertSame('', $chart['previous']);

        $none = TimelineChart::build(self::days([3, 8]), [], 'visitors');
        $this->assertSame('', $none['previous']);
    }

    public function test_provisional_days_are_marked(): void
    {
        $chart = TimelineChart::build(self::days([1, 2, 3], lastFinal: false), [], 'visitors');

        $this->assertSame([false, false, true], array_column($chart['bars'], 'provisional'));
    }

    public function test_labels_are_at_most_seven_with_first_and_last(): void
    {
        $chart = TimelineChart::build(self::days(array_fill(0, 365, 1), '2026-01-01'), [], 'visitors');

        $this->assertCount(7, $chart['labels']);
        $this->assertSame('01.01.', $chart['labels'][0]['label']);
        $this->assertSame('31.12.', $chart['labels'][6]['label']);
        $this->assertLessThan($chart['labels'][1]['x'], $chart['labels'][0]['x']);

        $short = TimelineChart::build(self::days([1, 2, 3]), [], 'visitors');
        $this->assertSame(['01.11.', '02.11.', '03.11.'], array_column($short['labels'], 'label'));
        $this->assertCount(1, TimelineChart::build(self::days([1]), [], 'visitors')['labels']);
    }

    public function test_previous_points_follow_the_days(): void
    {
        $chart = TimelineChart::build(self::days([10, 10]), self::days([0, 5], '2026-10-30'), 'visitors');

        // two slots of 500: centres 250 and 750; top 10 so 5 sits at y 120 and 0 at 240
        $this->assertSame('250,240 750,120', $chart['previous']);
        $this->assertEqualsWithDelta(250.0, $chart['bars'][0]['x'] + $chart['bars'][0]['width'] / 2, 0.01);
    }

    public function test_an_empty_period_does_not_fail(): void
    {
        $chart = TimelineChart::build([], [], 'visitors');

        $this->assertSame([], $chart['bars']);
        $this->assertSame([], $chart['labels']);
        $this->assertSame('', $chart['previous']);
    }
}
