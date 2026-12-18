<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * What a store can also give: a whole table of the stats as rows, for an export. Optional, so
 * AnalyticsStore stays as it was: a reader answers no rows for a store that does not implement it.
 *
 * A panel shows the top of a list; an export is the whole list, so exportRows() has no limit. It
 * reads in batches and yields row by row: no table is ever held in memory whole, and a year of
 * pages is as long as it is. Every table counts as its panel does (visitor class only, except
 * ai and bots, which are those classes' own).
 *
 * @since 0.107.0
 */
interface Exports
{
    /** table => the columns of its rows, in order. */
    public const array COLUMNS = [
        'days' => ['day', 'class', 'visitors', 'visits', 'page_views', 'provisional'],
        'pages' => ['host', 'path', 'views', 'visitors'],
        'entry_pages' => ['host', 'path', 'visits'],
        'exit_pages' => ['host', 'path', 'visits'],
        'sources' => ['name', 'visitors', 'visits'],
        'referrers' => ['name', 'visitors', 'visits'],
        'utm_medium' => ['name', 'visitors', 'visits'],
        'utm_campaign' => ['name', 'visitors', 'visits'],
        'utm_content' => ['name', 'visitors', 'visits'],
        'utm_term' => ['name', 'visitors', 'visits'],
        'countries' => ['name', 'visitors', 'visits'],
        'devices' => ['name', 'visitors'],
        'browsers' => ['name', 'visitors'],
        'os' => ['name', 'visitors'],
        'events' => ['name', 'count', 'visitors'],
        'event_properties' => ['name', 'property', 'value', 'count', 'visitors'],
        'ai' => ['family', 'kind', 'requests'],
        'bots' => ['name', 'requests'],
    ];

    /**
     * The rows of $table over the period (days Y-m-d, both included), each keyed by the table's
     * COLUMNS in that order; "provisional" is 1 for a day whose numbers may still change, else 0.
     * Most first, as the panel lists them, then by name; event_properties is by event (most first), then property, then value. Stored names such as "(direct)" and
     * "unknown" stay as they are.
     *
     * @return \Generator<int, array<string, string|int|null>>
     * @throws \InvalidArgumentException for a table not in COLUMNS (when the first row is read)
     */
    public function exportRows(string $table, string $from, string $to): \Generator;
}
