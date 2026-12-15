<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Work;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Behaviour\BehaviourConfig;
use Preflow\Analytics\Behaviour\Checks;
use Preflow\Analytics\Behaviour\DayScoring;
use Preflow\Analytics\Console\PruneCommand;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Analytics\Work\FinaliseDays;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\FrozenClock;
use Preflow\Core\Work\BackgroundWork;
use Preflow\Core\Work\BackgroundWorks;
use Preflow\DevTools\Command\PagesWorkCommand;
use Preflow\Testing\ContextFactory;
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

    public function test_a_hit_on_a_final_day_changes_nothing_and_stays_quiet(): void
    {
        $this->migrate();
        $this->hitAt('2026-11-27 12:00:00');
        $this->atTime('2026-11-28 03:00:00', fn () => $this->work()->run(10.0));
        $before = $this->days('2026-11-27', '2026-11-27')['2026-11-27'];
        $this->assertTrue($before->final);

        // A request whose time falls on the final day (a slow request, a clock step back).
        $this->hitAt('2026-11-27 23:00:00', '198.51.100.99');

        $after = $this->days('2026-11-27', '2026-11-27')['2026-11-27'];
        $this->assertEquals($before, $after, 'final totals never change');
        $this->assertSame([], $this->salts(), 'no salt for a final day comes back');
        $this->assertSame([], $this->warnings(), 'skipped quietly, not as a failure');
    }

    public function test_each_run_deletes_salts_left_before_its_cut_off(): void
    {
        $this->migrate();
        // A salt made for a request that then failed before it was stored: no day row, never finalised.
        $this->app()->container()->get(AnalyticsStore::class)->salt('2026-11-26');
        $this->hitAt('2026-11-28 12:00:00');

        $this->atTime('2026-11-28 12:00:00', fn () => $this->work()->run(10.0));

        $this->assertSame(['2026-11-28'], $this->salts(), 'the orphaned salt before the cut-off is gone; today\'s stays');
    }

    public function test_the_grace_is_two_real_hours_across_a_dst_change(): void
    {
        // Santiago jumps from 2026-09-06 00:00 (-04) to 01:00 (-03): 2026-09-05 ends at 04:00 UTC,
        // so it is final two real hours later, at 03:00 -03, not at 02:00 -03 on the wall clock.
        $this->analytics(['enabled' => true, 'timezone' => 'America/Santiago', 'retention_days' => 3]);
        $this->migrate();
        $this->hitAt('2026-09-05 18:00:00'); // 12:00 in Santiago
        $santiago = new \DateTimeZone('America/Santiago');
        $at = static fn (string $local, \Closure $fn): mixed => Contexts::run(
            ContextFactory::forTest()->withClock(new FrozenClock(new \DateTimeImmutable($local, $santiago))),
            $fn,
        );

        $at('2026-09-06 02:59:59', fn () => $this->work()->run(10.0));
        $this->assertFalse($this->days('2026-09-05', '2026-09-05')['2026-09-05']->final, 'only 1 h 59 min 59 s after the day ended');

        $at('2026-09-06 03:00:00', fn () => $this->work()->run(10.0));
        $this->assertTrue($this->days('2026-09-05', '2026-09-05')['2026-09-05']->final, 'two real hours after the day ended');
    }

    public function test_a_failing_prune_keeps_the_failed_days_in_the_message(): void
    {
        $this->migrate();
        foreach (['2026-11-25', '2026-11-26'] as $day) {
            $this->hitAt($day . ' 12:00:00');
        }
        $work = new FinaliseDays(new FlakyStore($this->app()->container()->get(AnalyticsStore::class), '2026-11-26', pruneFails: true), new \DateTimeZone('Europe/Zurich'), 3);

        try {
            $this->atTime('2026-11-28 12:00:00', fn () => $work->run(10.0));
            $this->fail('run() throws once at the end');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('2026-11-26', $e->getMessage(), 'the failed day is still named');
            $this->assertStringContainsString('disk I/O error', $e->getMessage(), 'and so is the failed prune');
        }
        $this->assertTrue($this->days('2026-11-25', '2026-11-25')['2026-11-25']->final);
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
        $this->assertStringContainsString('analytics:prune deleted 1 raw row', $out);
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

    public function test_finalise_scores_before_marking_final(): void
    {
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'retention_days' => 3, 'behaviour' => [
            'volume' => 2, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null,
        ]]);
        $this->migrate();
        foreach (['10:00:00', '10:01:00', '10:02:00'] as $time) {
            $this->hitAt('2026-11-27 ' . $time);
        }
        $this->hitAt('2026-11-27 11:00:00', '203.0.113.5');
        $open = $this->days('2026-11-27', '2026-11-27')['2026-11-27'];
        $this->assertSame(2, $open->visitors['visitor'], 'nothing is scored while the day is open');

        $this->atTime('2026-11-28 03:00:00', fn () => $this->work()->run(10.0));

        $day = $this->days('2026-11-27', '2026-11-27')['2026-11-27'];
        $this->assertTrue($day->final);
        $this->assertSame(['visitor' => 1, 'ai' => 0, 'bot' => 0, 'suspected' => 1], $day->visitors);
        $this->assertSame(3, $day->pageViews['suspected']);
        $signals = array_column($this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery("SELECT signals FROM analytics_hits WHERE class = 'suspected'"), 'signals');
        $this->assertSame(array_fill(0, 3, '["beh:volume"]'), $signals);
    }

    public function test_scoring_failure_leaves_the_day_open(): void
    {
        $this->migrate();
        foreach (['2026-11-25', '2026-11-26', '2026-11-27'] as $day) {
            $this->hitAt($day . ' 12:00:00');
        }
        $store = new ScoringFailsStore($this->app()->container()->get(SqlAnalyticsStore::class), '2026-11-26');
        $scoring = new DayScoring($store, new Checks(new BehaviourConfig()), null);
        $work = new FinaliseDays($store, new \DateTimeZone('Europe/Zurich'), 3, $scoring);

        try {
            $this->atTime('2026-11-28 12:00:00', fn () => $work->run(10.0));
            $this->fail('run() throws once at the end');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('2026-11-26', $e->getMessage());
            $this->assertStringContainsString('disk I/O error while reading raw rows', $e->getMessage());
        }
        $days = $this->days('2026-11-25', '2026-11-27');
        $this->assertTrue($days['2026-11-25']->final);
        $this->assertFalse($days['2026-11-26']->final, 'a day that could not be scored is not finalised');
        $this->assertTrue($days['2026-11-27']->final, 'the later days still finalise');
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

    private ?AbstractLogger $logger = null;

    protected function beforeBoot(Application $app): void
    {
        $this->logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (in_array($level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $app->registerProvider(new class ($this->logger) extends ServiceProvider {
            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function register(Container $container): void
            {
                $container->instance(LoggerInterface::class, $this->logger);
            }
        });
    }

    /** @return list<string> */
    private function warnings(): array
    {
        /** @phpstan-ignore property.notFound */
        return $this->logger?->warnings ?? [];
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
