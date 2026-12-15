<?php

declare(strict_types=1);

namespace Preflow\Analytics\Work;

use Preflow\Analytics\Behaviour\DayScoring;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Work\BackgroundWork;

/**
 * The background work analytics adds to pages:work (only while analytics is on):
 *
 * 1. finalises each open day whose end plus two hours (GRACE, real seconds, whatever DST does)
 *    has passed in the analytics timezone, oldest first: with $scoring (given while a behaviour
 *    check is on) the day is scored first (DayScoring, its rows classed again with the current
 *    rules), then its totals are rebuilt from the raw rows, it is marked final and its salt is
 *    deleted. It stops once the budget is spent; the rest waits for the next run. A day that
 *    fails, in its scoring or its finalising, is passed over and stays open (the next run tries
 *    it again), and the later days still finalise;
 * 2. deletes every salt of the days before that cut-off, also one left by a request that failed
 *    before it was stored;
 * 3. prunes the raw rows older than retention_days (prune()), which analytics:prune also runs.
 *
 * Each step runs even when an earlier one failed; run() then throws once at the end, naming each
 * failed day and step, so pages:work prints and logs it.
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
        private readonly ?DayScoring $scoring = null,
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
        // A day has ended GRACE seconds ago when it lies before the date GRACE seconds ago. Real
        // seconds, not the wall clock: a DST change in between must not shorten or stretch it.
        $graceAgo = (new \DateTimeImmutable('@' . ($now->getTimestamp() - self::GRACE)))->setTimezone($this->timezone);
        $finalBefore = $graceAgo->format('Y-m-d');
        $failed = [];
        foreach ($this->store->openDays($finalBefore) as $day) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            try {
                // Scored before it is final: a final day's totals never change on their own again.
                if ($this->scoring !== null) {
                    $score = $this->scoring->plan($day);
                    // Without changes there is nothing to write: finalise() rebuilds the totals anyway.
                    if ($score->changes !== []) {
                        $this->scoring->apply($day, $score);
                    }
                }
            } catch (\Throwable $e) {
                $failed[] = sprintf('%s (behaviour scoring, %s: %s)', $day, $e::class, $e->getMessage());
                continue;
            }
            try {
                $this->store->finalise($day);
            } catch (\Throwable $e) {
                $failed[] = sprintf('%s (%s: %s)', $day, $e::class, $e->getMessage());
            }
        }
        // Salts before the cut-off go too, also those of days never finalised (a salt made for a
        // request that then failed before it was stored has no day row).
        try {
            $this->store->forgetSaltsBefore($finalBefore);
        } catch (\Throwable $e) {
            $failed[] = sprintf('the salts before %s (%s: %s)', $finalBefore, $e::class, $e->getMessage());
        }
        try {
            $this->prune($now);
        } catch (\Throwable $e) {
            $failed[] = sprintf('the raw-row prune (%s: %s)', $e::class, $e->getMessage());
        }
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
