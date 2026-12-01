<?php

declare(strict_types=1);

namespace Preflow\Analytics;

/**
 * One day's totals. Visitors, visits and page views are kept per class (visitor, ai, bot,
 * suspected; every class is present, 0 when it had none), never mixed. $notFound counts the
 * not-found answers given to the visitor class; they are never page views. $final: the day has
 * been finalised and its numbers no longer change (except through a re-score).
 *
 * @since 0.98.0
 */
final readonly class DayTotals
{
    /**
     * @param array<string, int> $visitors by class
     * @param array<string, int> $visits by class
     * @param array<string, int> $pageViews by class
     */
    public function __construct(
        public string $day,
        public bool $final,
        public array $visitors,
        public array $visits,
        public array $pageViews,
        public int $notFound,
    ) {
    }

    /** @return array{day: string, final: bool, visitors: array<string, int>, visits: array<string, int>, page_views: array<string, int>, not_found: int} */
    public function toArray(): array
    {
        return [
            'day' => $this->day,
            'final' => $this->final,
            'visitors' => $this->visitors,
            'visits' => $this->visits,
            'page_views' => $this->pageViews,
            'not_found' => $this->notFound,
        ];
    }
}
