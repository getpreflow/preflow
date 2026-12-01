<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Work;

use Preflow\Analytics\Hit;
use Preflow\Analytics\Store\AnalyticsStore;

/** Another store, except that finalising the day $broken throws (and pruning, with $pruneFails). */
final class FlakyStore implements AnalyticsStore
{
    public function __construct(private readonly AnalyticsStore $inner, private readonly string $broken, private readonly bool $pruneFails = false)
    {
    }

    public function finalise(string $day): void
    {
        if ($day === $this->broken) {
            throw new \RuntimeException('database is locked');
        }
        $this->inner->finalise($day);
    }

    public function ready(): bool
    {
        return $this->inner->ready();
    }

    public function salt(string $day): string
    {
        return $this->inner->salt($day);
    }

    public function record(Hit $hit): int
    {
        return $this->inner->record($hit);
    }

    public function openDays(string $finalBefore): array
    {
        return $this->inner->openDays($finalBefore);
    }

    public function forgetSaltsBefore(string $before): int
    {
        return $this->inner->forgetSaltsBefore($before);
    }

    public function rebuild(string $day, ?\Closure $reclassify = null): void
    {
        $this->inner->rebuild($day, $reclassify);
    }

    public function hasRawRows(string $day): bool
    {
        return $this->inner->hasRawRows($day);
    }

    public function pruneRawRows(string $before): int
    {
        if ($this->pruneFails) {
            throw new \RuntimeException('disk I/O error');
        }
        return $this->inner->pruneRawRows($before);
    }

    public function replaceNetworks(string $source, iterable $ranges): int
    {
        return $this->inner->replaceNetworks($source, $ranges);
    }

    public function network(string $ipHex): ?array
    {
        return $this->inner->network($ipHex);
    }

    public function days(string $from, string $to): array
    {
        return $this->inner->days($from, $to);
    }

    public function pages(string $from, string $to, string $class, ?string $family, int $limit, int $offset): array
    {
        return $this->inner->pages($from, $to, $class, $family, $limit, $offset);
    }

    public function agents(string $from, string $to): array
    {
        return $this->inner->agents($from, $to);
    }

    public function bots(string $from, string $to, int $limit): array
    {
        return $this->inner->bots($from, $to, $limit);
    }

    public function notFound(string $from, string $to, int $limit): array
    {
        return $this->inner->notFound($from, $to, $limit);
    }
}
