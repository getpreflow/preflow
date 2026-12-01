<?php

declare(strict_types=1);

namespace Preflow\Analytics;

/**
 * A page over a period: its views and its visitors, the daily visitors added up (a person who
 * comes back on another day counts again).
 *
 * @since 0.98.0
 */
final readonly class PageRow
{
    public function __construct(
        public string $host,
        public string $path,
        public int $views,
        public int $visitors,
    ) {
    }

    /** @return array{host: string, path: string, views: int, visitors: int} */
    public function toArray(): array
    {
        return ['host' => $this->host, 'path' => $this->path, 'views' => $this->views, 'visitors' => $this->visitors];
    }
}
