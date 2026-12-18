<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * What a store can also give: a day's raw rows, one by one, for the scoring that looks at a
 * visitor's whole day. Optional, so AnalyticsStore stays as it was: a caller checks with
 * instanceof.
 *
 * @since 0.106.0
 */
interface RawRows
{
    /**
     * The day's raw rows ordered by visitor, then time, read in batches so a big day never sits
     * in memory at once. A row has the keys of the reclassify closure of rebuild() (id, day, at,
     * host, path, query, kind, visitor, visit, class, family, agentKind, botName, signals,
     * userAgent, referrer, network, asn, browser, os, device) plus sameSite (?bool, null for a
     * row from before 0.106), script (bool), leftMs (?int) and engaged (?bool); the last two
     * are null until the page's beacon arrived. Since 0.107 also scriptEvent (bool): whether an
     * event the page script sent names the row (origin script; an event the app recorded never
     * counts). A store without events gives false.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function rawRows(string $day): \Generator;
}
