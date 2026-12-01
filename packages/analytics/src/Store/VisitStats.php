<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * What a store can also tell about the visitor class's visits: where they start and end, and what
 * they come on. Optional, so AnalyticsStore stays as it was: a reader answers [] for a store
 * that does not implement it. Counts only visitor-class page views (not-found answers left out).
 *
 * A visit is one visitor's run of page views with gaps of at most 30 minutes. Its entry page is
 * its first page view, its exit page its last; a one-page visit is both. Final days read their
 * stored totals, open days (not final, or not yet in analytics_days) are counted from the raw
 * rows, and a period adds both.
 *
 * @since 0.99.0
 */
interface VisitStats
{
    /**
     * The pages visits entered or left by, most visits first, then by path.
     *
     * @param 'entry'|'exit' $role
     * @return list<array{host: string, path: string, visits: int}>
     */
    public function visitPages(string $from, string $to, string $role, int $limit, int $offset): array;

    /**
     * Distinct visitors per device type, browser or operating system ('unknown' where the
     * client was not recognised), most visitors first, then by name. A visitor who used two
     * devices on a day counts for both; across days a returning visitor counts once per day.
     *
     * @param 'device'|'browser'|'os' $dimension
     * @return list<array{name: string, visitors: int}>
     */
    public function devices(string $from, string $to, string $dimension, int $limit): array;
}
