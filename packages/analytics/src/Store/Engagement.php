<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * What a store can also tell about time on page and why clients were suspected. Optional, so
 * AnalyticsStore and VisitStats stay as they are: a caller checks with instanceof.
 *
 * @since 0.106.0
 */
interface Engagement
{
    /**
     * Over the visitor-class visits of the period (a visit has at least one page view). A visit
     * is measured when one of its rows has a beacon; its duration is the sum of the rows' time on
     * page. A bounce is a measured visit with exactly one page view that the visitor did not
     * engage with. Visits without a beacon (no script, or it never reported) are in none of the
     * three numbers, so the caller can say how many visits are measured.
     *
     * @return array{measured_visits: int, bounces: int, duration_ms: int}
     */
    public function engagement(string $from, string $to): array;

    /**
     * Page views (not-found answers left out) of class suspected per group of SignalGroups::GROUPS;
     * every group is a key, 0 when none. A row counts in each group it has a signal of.
     *
     * @return array<string, int>
     */
    public function signalGroups(string $from, string $to): array;
}
