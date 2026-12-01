<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * Thrown by AnalyticsStore::record() and salt() for a day that is final: its totals never change
 * again (except through analytics:rescore) and its salt is gone for good. The Recorder skips
 * such a request quietly.
 *
 * @since 0.98.0
 */
final class DayIsFinal extends \RuntimeException
{
    public function __construct(public readonly string $day)
    {
        parent::__construct("Analytics day {$day} is final; it takes no more requests.");
    }
}
