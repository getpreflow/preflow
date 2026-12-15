<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

use Preflow\Analytics\Behaviour\SignalGroups;
use Preflow\Analytics\Hit;

/**
 * Keeps nothing and reads nothing: the store while analytics is off. salt() gives a fresh random
 * salt on every call, as nothing is ever counted with it.
 *
 * @since 0.98.0
 */
final class NullAnalyticsStore implements AnalyticsStore, VisitStats, RawRows, Beacons, Engagement
{
    public function ready(): bool
    {
        return false;
    }

    public function salt(string $day): string
    {
        return random_bytes(32);
    }

    public function record(Hit $hit): int
    {
        return 1;
    }

    public function openDays(string $finalBefore): array
    {
        return [];
    }

    public function finalise(string $day): void
    {
    }

    public function forgetSaltsBefore(string $before): int
    {
        return 0;
    }

    public function rebuild(string $day, ?\Closure $reclassify = null): void
    {
    }

    public function hasRawRows(string $day): bool
    {
        return false;
    }

    public function pruneRawRows(string $before): int
    {
        return 0;
    }

    public function replaceNetworks(string $source, iterable $ranges): int
    {
        return 0;
    }

    public function network(string $ipHex): ?array
    {
        return null;
    }

    public function days(string $from, string $to): array
    {
        return [];
    }

    public function pages(string $from, string $to, string $class, ?string $family, int $limit, int $offset): array
    {
        return [];
    }

    public function agents(string $from, string $to): array
    {
        return [];
    }

    public function bots(string $from, string $to, int $limit): array
    {
        return [];
    }

    public function notFound(string $from, string $to, int $limit): array
    {
        return [];
    }

    public function visitPages(string $from, string $to, string $role, int $limit, int $offset): array
    {
        return [];
    }

    public function devices(string $from, string $to, string $dimension, int $limit): array
    {
        return [];
    }

    public function rawRows(string $day): \Generator
    {
        yield from [];
    }

    public function beacon(string $id, int $leftMs, bool $engaged): bool
    {
        return false;
    }

    public function engagement(string $from, string $to): array
    {
        return ['measured_visits' => 0, 'bounces' => 0, 'duration_ms' => 0];
    }

    public function signalGroups(string $from, string $to): array
    {
        return array_map(static fn (): int => 0, SignalGroups::GROUPS);
    }
}
