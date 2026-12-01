<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Counting;

use Preflow\Analytics\Hit;
use Preflow\Analytics\Store\AnalyticsStore;

/** A store whose database is locked: it has its tables, but every write throws, naming what it was given. */
final class FailingStore implements AnalyticsStore
{
    public function ready(): bool
    {
        return true;
    }

    public function salt(string $day): string
    {
        return str_repeat('ab', 32);
    }

    public function record(Hit $hit): int
    {
        throw new \RuntimeException('database is locked while writing ' . $hit->visitor);
    }

    public function forgetSaltsBefore(string $before): int
    {
        return 0;
    }

    public function openDays(string $finalBefore): array
    {
        return [];
    }

    public function finalise(string $day): void
    {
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
        // The worst case: a driver error that quotes the query's bindings.
        throw new \RuntimeException('SQLSTATE[HY000]: database is locked (bindings: ' . $ipHex . ')');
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
}
