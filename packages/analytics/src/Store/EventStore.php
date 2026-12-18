<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

use Preflow\Analytics\Events\EventHit;

/**
 * What a store can also keep: events, from the app (AnalyticsEvents::record()) and from the page
 * script (outbound and download clicks). Optional, so AnalyticsStore stays as it was: the
 * counting records no event on a store without it, and a reader answers [].
 *
 * An event keeps the class its request was classed as until its day is rebuilt (finalise(),
 * rebuild(), behaviour scoring). Then it takes the class of its visitor-day: of the page view it
 * names, else of the visitor's latest page view at or before it, else of the earliest after it.
 * An event whose visitor has no page view that day keeps its own class, so a form post from a
 * client that never loaded a page counts as what its request looked like.
 *
 * The reads count events of class visitor only. Final days read their stored totals, open days
 * are counted from the raw events, and a period adds both. Visitors are distinct per day: across
 * days a returning visitor counts once per day. Raw events are kept as long as the raw page views
 * (pruneRawRows() prunes both).
 *
 * @since 0.107.0
 */
interface EventStore
{
    /**
     * Stores an app's event.
     *
     * @return bool false when its day is final (nothing is written)
     * @throws \InvalidArgumentException for an event EventRules refuses, or an unknown class or origin
     */
    public function recordEvent(EventHit $event): bool;

    /**
     * Stores a page script's event on the page view $pageViewId: only when that row exists, was
     * sent with the script, its day is open, the event passes EventRules (as the script's) and
     * fewer than $cap script events name that page view. Class, signals, visitor and day come
     * from the page view's row, so the request that reports it can't choose them.
     *
     * @param array<mixed> $properties
     * @return bool whether it wrote
     */
    public function scriptEvent(string $pageViewId, string $name, array $properties, int $cap): bool;

    /**
     * The events of the period by name, most first, then by name.
     *
     * @return list<array{name: string, count: int, visitors: int}>
     */
    public function events(string $from, string $to, int $limit, int $offset): array;

    /**
     * The property values the events named $name carried in the period, most first, then by
     * property and value. An event counts once under each of its properties.
     *
     * @return list<array{property: string, value: string, count: int, visitors: int}>
     */
    public function eventProperties(string $from, string $to, string $name, int $limit, int $offset): array;
}
