<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * What a store can also tell about where the visitor class's visits came from and from which
 * country. Optional, so AnalyticsStore stays as it was: a reader answers [] for a store that does
 * not implement it. Counts only visitor-class page views (not-found answers left out).
 *
 * - source, referrer and the utm_* campaign dimensions are a visit's: the first page view of the
 *   visit (earliest, ties by id) decides them all, so a later page view with a referrer never
 *   turns a direct visit into a referred one. referrer is another site's host and path, never
 *   this site's; a campaign dimension lists only visits whose first page view has that value. A
 *   row recorded before 0.107 and not yet rescored counts its source as "(not recorded)".
 * - country is a visitor-day's: the country of the visitor's first page view that day, so a
 *   visitor counts under one country per day; its visits are that visitor-day's. "unknown" when
 *   the row has no country. A day on which no row carries a country (recorded before countries
 *   were looked up, or without the country file) has no country totals at all, so it adds no
 *   "unknown" visitors that were never looked up.
 *
 * Final days read their stored totals, open days are counted from the raw rows, and a period adds
 * both. Visitors are distinct per day and name: across days a returning visitor counts once per day.
 *
 * @since 0.107.0
 */
interface Dimensions
{
    /** The dimensions dimension() answers. */
    public const array NAMES = ['source', 'referrer', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'country'];

    /**
     * The names of a dimension with their visitors and visits, most visits first, then by name.
     *
     * @return list<array{name: string, visitors: int, visits: int}>
     * @throws \InvalidArgumentException for a dimension not in NAMES
     */
    public function dimension(string $from, string $to, string $dimension, int $limit, int $offset): array;
}
