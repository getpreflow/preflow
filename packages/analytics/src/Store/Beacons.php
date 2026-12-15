<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * What a store can also take: the time on page a page's script reports after the request was
 * counted. Optional, so AnalyticsStore stays as it was: a caller checks with instanceof.
 *
 * @since 0.106.0
 */
interface Beacons
{
    /**
     * Stores how long the page stayed and whether the visitor engaged, on the row with $id. It
     * writes only when the row exists, was sent with the script, has no beacon yet and its day
     * is not final, so a second or forged beacon changes nothing. Nothing else of the row is
     * touched.
     *
     * @return bool whether it wrote
     */
    public function beacon(string $id, int $leftMs, bool $engaged): bool;
}
