<?php

declare(strict_types=1);

namespace Preflow\Analytics\Events;

/**
 * One event, as the store keeps it (Store\EventStore::recordEvent()):
 *
 * - $day: the date in the analytics timezone (Y-m-d); $at: the Unix time of its request.
 * - $visitor: the day's visitor hash of its request (32 hex characters), the same as a page view's.
 * - $class and $signals: what its request was classed as (Classifier), until the day is rebuilt:
 *   then the event takes the class of its visitor-day (see EventStore).
 * - $origin: 'app' (AnalyticsEvents::record()) or 'script' (the page script's outbound and
 *   download clicks).
 * - $name and $properties: as EventRules allows them.
 * - $pageViewId: the id of the page view it belongs to (the counted page view of its request, or
 *   the page the script ran on); null for a request that was no page view (a form post).
 * - $id: the row's id (32 hex); null lets the store make one.
 *
 * @since 0.107.0
 */
final readonly class EventHit
{
    /**
     * @param list<string> $signals
     * @param array<string, string> $properties
     */
    public function __construct(
        public string $day,
        public int $at,
        public string $visitor,
        public string $class,
        public array $signals,
        public string $origin,
        public string $name,
        public array $properties,
        public ?string $pageViewId = null,
        public ?string $id = null,
    ) {
    }
}
