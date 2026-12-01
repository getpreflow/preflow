<?php

declare(strict_types=1);

namespace Preflow\Analytics;

/**
 * A known bot over a period, by the name it was recognised by ('' when it has none, such as a
 * request without a user agent), with its requests.
 *
 * @since 0.98.0
 */
final readonly class BotRow
{
    public function __construct(
        public string $name,
        public int $requests,
    ) {
    }

    /** @return array{name: string, requests: int} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'requests' => $this->requests];
    }
}
