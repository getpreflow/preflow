<?php

declare(strict_types=1);

namespace Preflow\Folio\Analytics;

/**
 * The panels' rows for the screen: only how they are shown (the meter width, whether a host is
 * worth showing, the tab links). Every number in a row is the reader's.
 *
 * @since 0.99.0
 */
final class Panels
{
    /** The rows each panel shows. */
    public const int ROWS = 10;

    public const array PAGES = ['top', 'entry', 'exit'];

    public const array DEVICES = ['device', 'browser', 'os'];

    /**
     * Each row with "width", its share of the panel's largest row in percent ("12.5"), for the
     * meter's SVG rect (never a style attribute).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function meter(array $rows, string $key): array
    {
        $max = 0;
        foreach ($rows as $row) {
            $max = max($max, (int) $row[$key]);
        }

        return array_map(static fn (array $row): array => $row + ['width' => $max > 0 ? sprintf('%.1f', (int) $row[$key] / $max * 100) : '0.0'], $rows);
    }

    /**
     * True when the rows are of more than one host (only then is a host worth showing).
     *
     * @param list<array<string, mixed>> ...$lists
     */
    public static function severalHosts(array ...$lists): bool
    {
        $hosts = [];
        foreach ($lists as $rows) {
            foreach ($rows as $row) {
                $hosts[(string) ($row['host'] ?? '')] = true;
            }
        }

        return count($hosts) > 1;
    }

    /**
     * A tab's value from the query: one of $allowed, else the first (silently).
     *
     * @param list<string> $allowed
     */
    public static function tab(mixed $value, array $allowed): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $allowed[0];
    }

    public const array SOURCES = ['sources', 'referrers', 'campaigns'];

    public const array EVENTS = ['events', 'outbound', 'download'];

    /** The panels with tabs, in the order their parameters go into a link; each one's tabs (the first is the default). */
    public const array TABS = ['pages' => self::PAGES, 'devices' => self::DEVICES, 'sources' => self::SOURCES, 'events' => self::EVENTS];

    /**
     * The export table of a panel's current tab (AnalyticsReader::EXPORT_COLUMNS): the pages
     * and devices tabs, the sources tabs, the countries, and the events (the outbound and
     * download tabs are the events' properties).
     */
    public const array EXPORT = [
        'pages' => ['top' => 'pages', 'entry' => 'entry_pages', 'exit' => 'exit_pages'],
        'devices' => ['device' => 'devices', 'browser' => 'browsers', 'os' => 'os'],
        'sources' => ['sources' => 'sources', 'referrers' => 'referrers', 'campaigns' => 'utm_campaign'],
        'events' => ['events' => 'events', 'outbound' => 'event_properties', 'download' => 'event_properties'],
    ];

    /**
     * The links of one panel's tabs: they keep every other query parameter; the other panels'
     * tabs only when they are not their default.
     *
     * @param array<string, mixed> $query the request's query
     * @param array<string, string> $current each panel's current tab (TABS' keys)
     * @return list<array{key: string, href: string, active: bool}>
     */
    public static function links(array $query, array $current, string $param): array
    {
        $base = [];
        foreach ($query as $name => $value) {
            if (is_string($value) && !isset(self::TABS[$name])) {
                $base[$name] = $value;
            }
        }
        $links = [];
        foreach (self::TABS[$param] as $key) {
            $params = $base;
            // Fixed order: the panels' order in TABS.
            foreach (self::TABS as $name => $allowed) {
                if ($name === $param) {
                    $params[$name] = $key;
                } elseif (($current[$name] ?? $allowed[0]) !== $allowed[0]) {
                    $params[$name] = $current[$name];
                }
            }
            $links[] = ['key' => $key, 'href' => '?' . http_build_query($params), 'active' => $key === $current[$param]];
        }

        return $links;
    }
}
