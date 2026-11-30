<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Work;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Console\PruneCommand;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Analytics\Work\FinaliseDays;
use Preflow\Core\Application;
use Preflow\Core\Work\BackgroundWork;
use Preflow\Core\Work\BackgroundWorks;
use Preflow\DevTools\Command\PagesWorkCommand;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/** pages:work finalises the days whose end plus two hours has passed, then prunes old raw rows. */
final class FinaliseDaysTest extends AnalyticsAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3]);
        // The page cache stays off, so pages:work goes straight to the background work.
        $this->write('config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");
    }

    public function test_days_split_at_local_midnight_and_finalise_after_the_grace(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-27 23:59:59');
        $this->hitAt('2026-11-28 00:00:00');

        $days = $this->days('2026-11-27', '2026-11-28');
        $this->assertSame(['2026-11-27', '2026-11-28'], array_keys($days), 'one hit each side of local midnight');
        $this->assertSame(1, $days['2026-11-27']->pageViews['visitor']);
        $this->assertSame(1, $days['2026-11-28']->pageViews['visitor']);
        $this->assertSame(['2026-11-27', '2026-11-28'], $this->salts());

        $this->atTime('2026-11-28 01:59:59', fn () => $this->work()->run(10.0));
        $this->assertFalse($this->days('2026-11-27', '2026-11-27')['2026-11-27']->final, 'not before 02:00 local');
        $this->assertSame(['2026-11-27', '2026-11-28'], $this->salts());

        $this->atTime('2026-11-28 02:00:00', fn () => $this->work()->run(10.0));
        $days = $this->days('2026-11-27', '2026-11-28');
        $this->assertTrue($days['2026-11-27']->final, 'final at 02:00 local');
        $this->assertSame(1, $days['2026-11-27']->visitors['visitor']);
        $this->assertFalse($days['2026-11-28']->final, 'today stays open');
        $this->assertSame(['2026-11-28'], $this->salts(), 'the finalised day\'s salt is gone');
        $this->assertSame('analytics.finalise', $this->work()->name());
    }

    public function test_one_failing_day_does_not_block_the_others(): void
    {
        $this->migrate();
        foreach (['2026-11-25', '2026-11-26', '2026-11-27'] as $day) {
            $this->hitAt($day . ' 12:00:00');
        }
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        $app = $this->app();
        $work = new FinaliseDays(new FlakyStore($app->container()->get(AnalyticsStore::class), '2026-11-26'), new \DateTimeZone('Europe/Zurich'), 3);
        $command = new PagesWorkCommand(static function () use ($app, $logger, $work): Application {
            $app->container()->instance(LoggerInterface::class, $logger);
            $works = new BackgroundWorks();
            $works->add($work);
            $app->container()->instance(BackgroundWorks::class, $works);

            return $app;
        });

        [$code, $out] = $this->atTime('2026-11-28 12:00:00', fn (): array => self::exec(static fn (): int => $command->execute([])));

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('2026-11-26', $out);
        $days = $this->days('2026-11-25', '2026-11-27');
        $this->assertTrue($days['2026-11-25']->final);
        $this->assertFalse($days['2026-11-26']->final);
        $this->assertTrue($days['2026-11-27']->final, 'the day after the failing one still finalises');
        $errors = array_values(array_filter($logger->records, static fn (array $r): bool => $r[0] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('2026-11-26', $errors[0][1]);
        $this->assertStringContainsString('database is locked', $errors[0][1]);

        // The next run, with the store working again, finalises it.
        $this->atTime('2026-11-28 12:01:00', fn () => $this->work()->run(10.0));
        $this->assertTrue($this->days('2026-11-26', '2026-11-26')['2026-11-26']->final);
    }

    public function test_raw_rows_older_than_retention_are_pruned(): void
    {
        $this->migrate();
        foreach (['2026-11-20', '2026-11-25', '2026-11-27'] as $day) {
            $this->hitAt($day . ' 12:00:00');
        }

        // No budget left: nothing finalised, and an open day keeps its raw rows however old.
        $this->atTime('2026-11-28 12:00:00', fn () => $this->work()->run(0.0));
        $this->assertFalse($this->days('2026-11-20', '2026-11-20')['2026-11-20']->final);
        $this->assertSame(['2026-11-20', '2026-11-25', '2026-11-27'], $this->rawDays());

        // Finalised, then the raw rows before 2026-11-25 (three days before today) go; totals stay.
        $this->atTime('2026-11-28 12:00:00', fn () => $this->work()->run(10.0));
        $this->assertSame(['2026-11-25', '2026-11-27'], $this->rawDays());
        $kept = $this->days('2026-11-20', '2026-11-20')['2026-11-20'];
        $this->assertTrue($kept->final);
        $this->assertSame(1, $kept->pageViews['visitor'], 'day totals are never pruned');

        // analytics:prune applies the same rule now.
        [$code, $out] = $this->atTime('2026-11-29 12:00:00', fn (): array => self::exec(fn (): int => (new PruneCommand(fn (): Application => $this->app()))->execute([])));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1', $out);
        $this->assertSame(['2026-11-27'], $this->rawDays());
    }

    public function test_finalise_is_registered_only_when_enabled(): void
    {
        $names = static fn (Application $app): array => array_map(static fn (BackgroundWork $w): string => $w->name(), $app->container()->get(BackgroundWorks::class)->all());

        $this->assertContains('analytics.finalise', $names($this->app()));

        $this->analytics(['enabled' => false]);
        $off = Application::create($this->dir);
        $off->boot();
        $this->assertFalse($off->container()->get(AnalyticsConfig::class)->enabled);
        $this->assertNotContains('analytics.finalise', $names($off));
    }

    private function work(): FinaliseDays
    {
        return $this->app()->container()->get(FinaliseDays::class);
    }

    /** @return array<string, DayTotals> */
    private function days(string $from, string $to): array
    {
        $out = [];
        foreach ($this->app()->container()->get(AnalyticsStore::class)->days($from, $to) as $day) {
            $out[$day->day] = $day;
        }

        return $out;
    }

    /** @return list<string> */
    private function salts(): array
    {
        return array_column($this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery('SELECT day FROM analytics_salts ORDER BY day'), 'day');
    }

    /** @return list<string> */
    private function rawDays(): array
    {
        return array_column($this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery('SELECT DISTINCT day FROM analytics_hits ORDER BY day'), 'day');
    }

    /**
     * @param \Closure(): int $run
     * @return array{int, string}
     */
    private static function exec(\Closure $run): array
    {
        ob_start();
        try {
            $code = $run();
        } finally {
            $out = (string) ob_get_clean();
        }

        return [$code, $out];
    }
}
