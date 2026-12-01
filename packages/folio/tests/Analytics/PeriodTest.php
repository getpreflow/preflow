<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Analytics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Analytics\AnalyticsReader;
use Preflow\Analytics\Store\NullAnalyticsStore;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\FrozenClock;
use Preflow\Folio\Analytics\Period;
use Preflow\Testing\ContextFactory;

/** The period the analytics screen shows (?period=, ?from=&to=, ?metric=), with today fixed at 2026-12-15 in Zurich. */
final class PeriodTest extends TestCase
{
    /** @param array<string, string> $query */
    private function period(array $query): Period
    {
        $reader = new AnalyticsReader(new NullAnalyticsStore(), new \DateTimeZone('Europe/Zurich'));

        return Contexts::run(
            ContextFactory::forTest()->withClock(new FrozenClock(new \DateTimeImmutable('2026-12-15 10:00', new \DateTimeZone('Europe/Zurich')))),
            static fn (): Period => Period::fromQuery($query, $reader),
        );
    }

    /** @return iterable<string, array{array<string, string>, string, string, string}> */
    public static function presets(): iterable
    {
        yield 'default is 30d' => [[], '2026-11-16', '2026-12-15', '30d'];
        yield 'today' => [['period' => 'today'], '2026-12-15', '2026-12-15', 'today'];
        yield '7d' => [['period' => '7d'], '2026-12-09', '2026-12-15', '7d'];
        yield '30d' => [['period' => '30d'], '2026-11-16', '2026-12-15', '30d'];
        yield 'month' => [['period' => 'month'], '2026-12-01', '2026-12-15', 'month'];
        yield 'last month' => [['period' => 'last-month'], '2026-11-01', '2026-11-30', 'last-month'];
        yield '12m' => [['period' => '12m'], '2025-12-16', '2026-12-15', '12m'];
        yield 'custom' => [['period' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-10'], '2026-12-01', '2026-12-10', 'custom'];
        yield 'unknown preset' => [['period' => 'nope'], '2026-11-16', '2026-12-15', '30d'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('presets')]
    public function test_each_preset(array $query, string $from, string $to, string $preset): void
    {
        $period = $this->period($query);

        $this->assertSame([$from, $to, $preset, null], [$period->from, $period->to, $period->preset, $period->problem]);
    }

    public function test_last_month_in_january_is_december(): void
    {
        $reader = new AnalyticsReader(new NullAnalyticsStore(), new \DateTimeZone('Europe/Zurich'));
        $period = Contexts::run(
            ContextFactory::forTest()->withClock(new FrozenClock(new \DateTimeImmutable('2027-01-05 10:00', new \DateTimeZone('Europe/Zurich')))),
            static fn (): Period => Period::fromQuery(['period' => 'last-month'], $reader),
        );

        $this->assertSame(['2026-12-01', '2026-12-31'], [$period->from, $period->to]);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function problems(): iterable
    {
        yield 'from after to' => [['from' => '2026-12-10', 'to' => '2026-12-01'], 'analytics-admin.period.problem.order'];
        yield 'over 366 days' => [['from' => '2025-01-01', 'to' => '2026-12-01'], 'analytics-admin.period.problem.length'];
        yield 'not a date' => [['from' => 'yesterday', 'to' => '2026-12-01'], 'analytics-admin.period.problem.date'];
        yield 'impossible date' => [['from' => '2026-02-30', 'to' => '2026-12-01'], 'analytics-admin.period.problem.date'];
        yield 'missing to' => [['from' => '2026-12-01'], 'analytics-admin.period.problem.date'];
        yield 'to in the future' => [['from' => '2026-12-01', 'to' => '2026-12-16'], 'analytics-admin.period.problem.future'];
    }

    /** @param array<string, string> $dates */
    #[DataProvider('problems')]
    public function test_a_wrong_custom_period_falls_back_to_30_days_with_a_problem(array $dates, string $problem): void
    {
        $period = $this->period(['period' => 'custom'] + $dates);

        $this->assertSame($problem, $period->problem);
        $this->assertSame(['2026-11-16', '2026-12-15', '30d'], [$period->from, $period->to, $period->preset]);
    }

    public function test_exactly_366_days_is_allowed(): void
    {
        $period = $this->period(['period' => 'custom', 'from' => '2025-12-15', 'to' => '2026-12-15']);

        $this->assertNull($period->problem);
        $this->assertSame('2025-12-15', $period->from);
    }

    public function test_the_metric_defaults_to_visitors_and_ignores_unknown_values(): void
    {
        $this->assertSame('visitors', $this->period([])->metric);
        $this->assertSame('visits', $this->period(['metric' => 'visits'])->metric);
        $this->assertSame('page_views', $this->period(['metric' => 'page_views'])->metric);
        $unknown = $this->period(['metric' => 'revenue']);
        $this->assertSame('visitors', $unknown->metric);
        $this->assertNull($unknown->problem);
    }
}
