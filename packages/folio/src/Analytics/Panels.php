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

    /**
     * The links of one panel's tabs: they keep every other query parameter; the other panel's tab
     * only when it is not its default.
     *
     * @param array<string, mixed> $query the request's query
     * @param array{pages: string, devices: string} $current
     * @param list<string> $allowed
     * @return list<array{key: string, href: string, active: bool}>
     */
    public static function links(array $query, array $current, string $param, array $allowed): array
    {
        $other = $param === 'pages' ? 'devices' : 'pages';
        $base = [];
        foreach ($query as $name => $value) {
            if (is_string($value) && $name !== 'pages' && $name !== 'devices') {
                $base[$name] = $value;
            }
        }
        $links = [];
        foreach ($allowed as $key) {
            $params = $base;
            $slots = [$param => $key];
            if ($current[$other] !== ($other === 'pages' ? self::PAGES[0] : self::DEVICES[0])) {
                $slots[$other] = $current[$other];
            }
            // Fixed order: pages before devices.
            ksort($slots);
            $slots = array_reverse($slots, true);
            foreach ($slots as $name => $value) {
                $params[$name] = $value;
            }
            $links[] = ['key' => $key, 'href' => '?' . http_build_query($params), 'active' => $key === $current[$param]];
        }

        return $links;
    }
}
