<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * Splits address ranges that overlap (a list's big prefixes with smaller ones inside, repeated
 * entries) into disjoint segments, so a lookup reads one row per source. Each segment carries
 * what the ranges covering it say: the narrowest range's name and width, the ASN of the
 * narrowest range that has one, and datacenter when any of them is one. Neighbouring segments
 * that say the same are joined.
 *
 * Bounds are 32 lowercase hex characters (the 16-byte address); they compare with strcmp(),
 * never as numbers.
 *
 * @internal SqlAnalyticsStore::replaceNetworks() imports through it.
 * @since 0.98.0
 */
final class DisjointRanges
{
    /**
     * @param iterable<array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}> $sorted ordered by start_hex
     * @return \Generator<int, array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string}>
     */
    public static function split(iterable $sorted): \Generator
    {
        /** @var list<array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string}> $active */
        $active = [];
        $pos = null;
        $pending = null;
        $lastStart = '';
        foreach ($sorted as $range) {
            $start = $range['start_hex'];
            if (strcmp($start, $lastStart) < 0) {
                throw new \InvalidArgumentException('DisjointRanges::split() takes ranges ordered by start_hex.');
            }
            $lastStart = $start;
            $range['width_hex'] = self::width($start, $range['end_hex']);
            // Close the segments that end before this range starts.
            while ($active !== [] && $pos !== null) {
                $minEnd = self::minEnd($active);
                if (strcmp($minEnd, $start) >= 0) {
                    break;
                }
                $done = self::push($pending, self::segment($pos, $minEnd, $active));
                if ($done !== null) {
                    yield $done;
                }
                $active = array_values(array_filter($active, static fn (array $r): bool => strcmp($r['end_hex'], $minEnd) > 0));
                $pos = self::step($minEnd, 1);
            }
            if ($active !== [] && $pos !== null && strcmp($pos, $start) < 0) {
                $done = self::push($pending, self::segment($pos, self::step($start, -1) ?? $start, $active));
                if ($done !== null) {
                    yield $done;
                }
            }
            $pos = $start;
            $active[] = $range;
        }
        while ($active !== [] && $pos !== null) {
            $minEnd = self::minEnd($active);
            $done = self::push($pending, self::segment($pos, $minEnd, $active));
            if ($done !== null) {
                yield $done;
            }
            $active = array_values(array_filter($active, static fn (array $r): bool => strcmp($r['end_hex'], $minEnd) > 0));
            $pos = self::step($minEnd, 1);
        }
        if ($pending !== null) {
            yield $pending;
        }
    }

    /**
     * Keeps $segment pending, joined to the pending one when it continues it with the same
     * attributes; returns the pending segment it replaces, to be stored.
     *
     * @param array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string}|null $pending
     * @param-out array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string} $pending
     * @param array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string} $segment
     * @return array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string}|null
     */
    private static function push(?array &$pending, array $segment): ?array
    {
        if ($pending !== null
            && self::step($pending['end_hex'], 1) === $segment['start_hex']
            && [$pending['name'], $pending['asn'], $pending['datacenter'], $pending['width_hex']] === [$segment['name'], $segment['asn'], $segment['datacenter'], $segment['width_hex']]) {
            $pending['end_hex'] = $segment['end_hex'];

            return null;
        }
        $done = $pending;
        $pending = $segment;

        return $done;
    }

    /**
     * @param non-empty-list<array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string}> $covering
     * @return array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool, width_hex: string}
     */
    private static function segment(string $start, string $end, array $covering): array
    {
        usort($covering, static fn (array $a, array $b): int => strcmp($a['width_hex'], $b['width_hex']));
        $asn = null;
        $datacenter = false;
        foreach ($covering as $range) {
            $asn ??= $range['asn'];
            $datacenter = $datacenter || $range['datacenter'];
        }

        return ['start_hex' => $start, 'end_hex' => $end, 'asn' => $asn, 'name' => $covering[0]['name'], 'datacenter' => $datacenter, 'width_hex' => $covering[0]['width_hex']];
    }

    /** @param non-empty-list<array{end_hex: string}> $active */
    private static function minEnd(array $active): string
    {
        $min = $active[0]['end_hex'];
        foreach ($active as $range) {
            if (strcmp($range['end_hex'], $min) < 0) {
                $min = $range['end_hex'];
            }
        }

        return $min;
    }

    /** $end - $start, as 32 hex characters. */
    public static function width(string $start, string $end): string
    {
        $a = (string) hex2bin($end);
        $b = (string) hex2bin($start);
        $out = '';
        $borrow = 0;
        for ($i = 15; $i >= 0; $i--) {
            $d = ord($a[$i]) - ord($b[$i]) - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $out = chr(($d + 256) % 256) . $out;
        }

        return bin2hex($out);
    }

    /** The address one after ($by 1) or before ($by -1) $hex; null past either end. */
    public static function step(string $hex, int $by): ?string
    {
        $bytes = (string) hex2bin($hex);
        for ($i = 15; $i >= 0; $i--) {
            $v = ord($bytes[$i]) + $by;
            if ($v >= 0 && $v <= 255) {
                $bytes[$i] = chr($v);

                return bin2hex($bytes);
            }
            $bytes[$i] = chr($by > 0 ? 0 : 255);
        }

        return null;
    }
}
