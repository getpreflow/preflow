<?php

declare(strict_types=1);

namespace Preflow\Analytics;

/**
 * A declared AI agent family and kind (crawler, or user: a fetch on a person's behalf) over a
 * period: all its requests, and by what was fetched (html, markdown, llms, feed; other holds the
 * rest, such as not-found answers).
 *
 * @since 0.98.0
 */
final readonly class AgentRow
{
    /** @param array{html: int, markdown: int, llms: int, feed: int, other: int} $byKind */
    public function __construct(
        public string $family,
        public string $kind,
        public int $requests,
        public array $byKind,
    ) {
    }

    /** @return array{family: string, kind: string, requests: int, by_kind: array{html: int, markdown: int, llms: int, feed: int, other: int}} */
    public function toArray(): array
    {
        return ['family' => $this->family, 'kind' => $this->kind, 'requests' => $this->requests, 'by_kind' => $this->byKind];
    }
}
