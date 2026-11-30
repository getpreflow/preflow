<?php

declare(strict_types=1);

namespace Preflow\Analytics\Work;

use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Work\BackgroundWork;

/**
 * The background work analytics adds to pages:work (only while analytics is on):
 *
 * 1. finalises each open day whose end plus two hours (GRACE) has passed in the analytics
 *    timezone, oldest first: its totals are rebuilt from the raw rows, it is marked final and its
 *    salt is deleted. It stops once the budget is spent; the rest waits for the next run. A day
 *    that fails is passed over (the next run tries it again), the later days still finalise, and
 *    run() throws at the end naming each failed day, so pages:work prints and logs it;
 * 2. prunes the raw rows older than retention_days (prune()), which analytics:prune also runs.
 *
 * The time is Contexts::clock()'s; the budget is measured with the process's own timer.
 *
 * @since 0.98.0
 */
final class FinaliseDays implements BackgroundWork
{
    /** Seconds after a day's end before it is finalised, so a late request still counts on it. */
    public const int GRACE = 7200;

    public function __construct(
        private readonly AnalyticsStore $store,
        private readonly \DateTimeZone $timezone,
        private readonly int $retentionDays,
    ) {
    }

    public function name(): string
    {
        return 'analytics.finalise';
    }

    public function run(float $budgetSeconds): void
    {
        $deadline = hrtime(true) + (int) ($budgetSeconds * 1e9);
        $now = Contexts::clock()->now();
        // A day has ended GRACE seconds ago when it lies before the date GRACE seconds ago.
        $finalBefore = $now->modify('-' . self::GRACE . ' seconds')->setTimezone($this->timezone)->format('Y-m-d');
        $failed = [];
        foreach ($this->store->openDays($finalBefore) as $day) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            try {
                $this->store->finalise($day);
            } catch (\Throwable $e) {
                $failed[] = sprintf('%s (%s: %s)', $day, $e::class, $e->getMessage());
            }
        }
        $this->prune($now);
        if ($failed !== []) {
            throw new \RuntimeException('Analytics could not finalise ' . implode(', ', $failed) . '; the next run tries again.');
        }
    }

    /**
     * Deletes the raw rows of the days more than retention_days before $now's date (in the
     * analytics timezone), but never those of a day still open: it is finalised from them first.
     * Returns the rows deleted.
     */
    public function prune(\DateTimeImmutable $now): int
    {
        $before = $now->setTimezone($this->timezone)->modify('-' . $this->retentionDays . ' days')->format('Y-m-d');
        $open = $this->store->openDays($before);
        if ($open !== []) {
            $before = $open[0];
        }

        return $this->store->pruneRawRows($before);
    }
}
