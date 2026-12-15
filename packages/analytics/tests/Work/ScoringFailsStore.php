<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Work;

use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\RawRows;

/** Another store that can give raw rows, except that reading those of the day $broken throws. */
final class ScoringFailsStore extends FlakyStore implements RawRows
{
    public function __construct(private readonly AnalyticsStore&RawRows $rows, private readonly string $scoringBroken)
    {
        parent::__construct($rows, '');
    }

    public function rawRows(string $day): \Generator
    {
        if ($day === $this->scoringBroken) {
            throw new \RuntimeException('disk I/O error while reading raw rows');
        }

        yield from $this->rows->rawRows($day);
    }
}
