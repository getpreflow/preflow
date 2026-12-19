<?php

declare(strict_types=1);

namespace Preflow\Analytics;

use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\Availability;
use Preflow\Analytics\Store\Dimensions;
use Preflow\Analytics\Store\Engagement;
use Preflow\Analytics\Store\EventStore;
use Preflow\Analytics\Store\Exports;
use Preflow\Analytics\Store\VisitStats;
use Preflow\Analytics\Work\FinaliseDays;
use Preflow\Core\Context\Contexts;

/**
 * The stats a site reads, over a period of days (Y-m-d, both included, at most MAX_DAYS) in the
 * analytics timezone. The REST routes answer with it; a site's own code can use it directly.
 *
 * A period's visitors are the sum of its days' visitors: one person who comes back on another
 * day counts once per day. Every answer with a period's visitors says so
 * (visitors_counted_per_day, note).
 *
 * A day is provisional (final false) while its numbers may still change: it has not been
 * finalised yet, or, without any hits, it has not ended at least two hours ago
 * (FinaliseDays::GRACE). An invalid date, a range that ends before it starts, a range over
 * MAX_DAYS, an unknown class or a limit or offset out of bounds throw \InvalidArgumentException
 * with the reason.
 *
 * @since 0.98.0
 */
final class AnalyticsReader
{
    /** The longest range read at once, in days. */
    public const int MAX_DAYS = 366;

    /** The days of the default range, ending today. */
    public const int DEFAULT_DAYS = 30;

    /** The most rows a list returns at once. */
    public const int MAX_LIMIT = 100;

    /** The dimensions devices() groups by. */
    public const array DIMENSIONS = ['device', 'browser', 'os'];

    /** The campaign dimensions campaigns() lists. */
    public const array CAMPAIGN_DIMENSIONS = ['utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    /** The tables export() gives, each with its columns (the header of its CSV). @since 0.107.0 */
    public const array EXPORT_COLUMNS = Exports::COLUMNS;

    public const string NOTE = 'A person who comes back on another day counts again.';

    public function __construct(
        private readonly AnalyticsStore $store,
        private readonly \DateTimeZone $timezone,
        private readonly bool $geo = true,
    ) {
    }

    /**
     * A range from what a request gave: a missing "to" is today, a missing "from" the day
     * DEFAULT_DAYS - 1 days before "to" (so the default is the last 30 days ending today).
     *
     * @return array{0: string, 1: string} from, to
     */
    public function range(?string $from, ?string $to): array
    {
        $end = $to === null ? $this->today() : self::date('to', $to);
        $start = $from === null ? $end->modify('-' . (self::DEFAULT_DAYS - 1) . ' days') : self::date('from', $from);
        $this->length($start->format('Y-m-d'), $end->format('Y-m-d'));

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    /**
     * The period's totals and those of the comparison period (the same number of days directly
     * before), per class (visitors, visits, page_views) plus the visitors' not-found answers, and
     * the days of both periods that are still provisional.
     *
     * @return array{
     *     period: array{from: string, to: string},
     *     previous: array{from: string, to: string},
     *     totals: array<string, array{visitors: int, visits: int, page_views: int}|int>,
     *     previous_totals: array<string, array{visitors: int, visits: int, page_views: int}|int>,
     *     visitors_counted_per_day: true,
     *     note: string,
     *     provisional_days: list<string>,
     *     engagement: array{measured_visits: int, visits: int, measured_share: float, duration_seconds: float, bounce_rate: float}|null,
     *     previous_engagement: array{measured_visits: int, visits: int, measured_share: float, duration_seconds: float, bounce_rate: float}|null
     * }
     */
    public function summary(string $from, string $to): array
    {
        return $this->overview($from, $to)['summary'];
    }

    /**
     * summary() together with the days behind it, read once: the period's days and the
     * comparison period's, as timeline() answers them. For a page that shows the totals and the
     * chart of both periods (Folio's Analytics page) without reading the same days again.
     *
     * @since 0.99.3
     * @return array{
     *     summary: array{
     *         period: array{from: string, to: string},
     *         previous: array{from: string, to: string},
     *         totals: array<string, array{visitors: int, visits: int, page_views: int}|int>,
     *         previous_totals: array<string, array{visitors: int, visits: int, page_views: int}|int>,
     *         visitors_counted_per_day: true,
     *         note: string,
     *         provisional_days: list<string>,
     *         engagement: array{measured_visits: int, visits: int, measured_share: float, duration_seconds: float, bounce_rate: float}|null,
     *         previous_engagement: array{measured_visits: int, visits: int, measured_share: float, duration_seconds: float, bounce_rate: float}|null
     *     },
     *     timeline: list<array{day: string, final: bool, visitors: array<string, int>, visits: array<string, int>, page_views: array<string, int>, not_found: int}>,
     *     previous_timeline: list<array{day: string, final: bool, visitors: array<string, int>, visits: array<string, int>, page_views: array<string, int>, not_found: int}>
     * }
     */
    public function overview(string $from, string $to): array
    {
        $length = $this->length($from, $to);
        $previousEnd = self::date('from', $from)->modify('-1 day');
        $previousFrom = $previousEnd->modify('-' . ($length - 1) . ' days')->format('Y-m-d');
        $previousTo = $previousEnd->format('Y-m-d');

        // Both periods are one run of days: one read, split at the period's first day.
        $current = $before = [];
        foreach ($this->store->days($previousFrom, $to) as $day) {
            if ($day->day < $from) {
                $before[] = $day;
            } else {
                $current[] = $day;
            }
        }
        $timeline = $this->filled($from, $to, $current);
        $previous = $this->filled($previousFrom, $previousTo, $before);

        return [
            'summary' => $this->summarised($from, $to, $previousFrom, $previousTo, $timeline, $previous),
            'timeline' => array_map(static fn (DayTotals $day): array => $day->toArray(), $timeline),
            'previous_timeline' => array_map(static fn (DayTotals $day): array => $day->toArray(), $previous),
        ];
    }

    /**
     * @param list<DayTotals> $timeline
     * @param list<DayTotals> $previous
     * @return array{
     *     period: array{from: string, to: string},
     *     previous: array{from: string, to: string},
     *     totals: array<string, array{visitors: int, visits: int, page_views: int}|int>,
     *     previous_totals: array<string, array{visitors: int, visits: int, page_views: int}|int>,
     *     visitors_counted_per_day: true,
     *     note: string,
     *     provisional_days: list<string>,
     *     engagement: array{measured_visits: int, visits: int, measured_share: float, duration_seconds: float, bounce_rate: float}|null,
     *     previous_engagement: array{measured_visits: int, visits: int, measured_share: float, duration_seconds: float, bounce_rate: float}|null
     * }
     */
    private function summarised(string $from, string $to, string $previousFrom, string $previousTo, array $timeline, array $previous): array
    {
        $provisional = [];
        foreach ([...$previous, ...$timeline] as $day) {
            if (!$day->final) {
                $provisional[] = $day->day;
            }
        }

        return [
            'period' => ['from' => $from, 'to' => $to],
            'previous' => ['from' => $previousFrom, 'to' => $previousTo],
            'totals' => self::totals($timeline),
            'previous_totals' => self::totals($previous),
            'visitors_counted_per_day' => true,
            'note' => self::NOTE,
            'provisional_days' => $provisional,
            'engagement' => $this->engaged($from, $to, $timeline),
            'previous_engagement' => $this->engaged($previousFrom, $previousTo, $previous),
        ];
    }

    /**
     * Time on page and bounces of the period's visitor visits, only from the visits the script
     * measured (a visit without a beacon says nothing about time). null when the store cannot
     * tell or no visit of the period is measured: zero would read as "everyone left at once".
     * measured_share says how much of the period's visits the numbers rest on.
     *
     * @since 0.106.0
     * @param list<DayTotals> $days
     * @return array{measured_visits: int, visits: int, measured_share: float, duration_seconds: float, bounce_rate: float}|null
     */
    private function engaged(string $from, string $to, array $days): ?array
    {
        if (!$this->store instanceof Engagement) {
            return null;
        }
        $engagement = $this->store->engagement($from, $to);
        $measured = $engagement['measured_visits'];
        if ($measured < 1) {
            return null;
        }
        $visits = array_sum(array_map(static fn (DayTotals $day): int => $day->visits['visitor'] ?? 0, $days));

        return [
            'measured_visits' => $measured,
            'visits' => $visits,
            'measured_share' => $visits > 0 ? round(min(1, $measured / $visits), 3) : 0.0,
            'duration_seconds' => round($engagement['duration_ms'] / $measured / 1000, 1),
            'bounce_rate' => round($engagement['bounces'] / $measured, 3),
        ];
    }

    /**
     * Why suspected page views were suspected: their count per group of SignalGroups::GROUPS, in
     * that order, every group present. A page view with signals of two groups counts in both, so
     * the numbers do not add up to the suspected total. A store without Engagement answers [].
     *
     * @since 0.106.0
     * @return array<string, int>
     */
    public function suspectedReasons(string $from, string $to): array
    {
        $this->length($from, $to);

        return $this->store instanceof Engagement ? $this->store->signalGroups($from, $to) : [];
    }

    /**
     * One entry per day of the period, oldest first, as DayTotals::toArray(); a day without hits
     * has zeros.
     *
     * @return list<array{day: string, final: bool, visitors: array<string, int>, visits: array<string, int>, page_views: array<string, int>, not_found: int}>
     */
    public function timeline(string $from, string $to): array
    {
        return array_map(static fn (DayTotals $day): array => $day->toArray(), $this->filled($from, $to, $this->days($from, $to)));
    }

    /**
     * The pages a class (and one AI family, or all) viewed most: host, path, views and visitors
     * (the daily visitors added up).
     *
     * @return list<array{host: string, path: string, views: int, visitors: int}>
     */
    public function topPages(string $from, string $to, string $class = 'visitor', ?string $family = null, int $limit = 10, int $offset = 0): array
    {
        $this->length($from, $to);
        if (!in_array($class, AnalyticsStore::CLASSES, true)) {
            throw new \InvalidArgumentException(sprintf('class must be one of %s; "%s" is not.', implode(', ', AnalyticsStore::CLASSES), $class));
        }
        self::limit($limit);
        self::offset($offset);

        return array_map(static fn (PageRow $row): array => $row->toArray(), $this->store->pages($from, $to, $class, $family === '' ? null : $family, $limit, $offset));
    }

    /**
     * The pages visitors' visits started on, most visits first (the visitor class only). A visit
     * is one visitor's run of page views with gaps of at most 30 minutes. A store without
     * VisitStats answers [].
     *
     * @since 0.99.0
     * @return list<array{host: string, path: string, visits: int}>
     */
    public function entryPages(string $from, string $to, int $limit = 10, int $offset = 0): array
    {
        return $this->visitPages($from, $to, 'entry', $limit, $offset);
    }

    /**
     * The pages visitors' visits ended on, most visits first (the visitor class only); a
     * one-page visit is both entry and exit. A store without VisitStats answers [].
     *
     * @since 0.99.0
     * @return list<array{host: string, path: string, visits: int}>
     */
    public function exitPages(string $from, string $to, int $limit = 10, int $offset = 0): array
    {
        return $this->visitPages($from, $to, 'exit', $limit, $offset);
    }

    /**
     * The visitors' devices by dimension (device type, browser or operating system),
     * most visitors first, 'unknown' where the client was not recognised. The visitor class only.
     * Visitors are counted per day and added up over the period, like every visitor count here
     * (NOTE). A store without VisitStats answers [].
     *
     * @since 0.99.0
     * @return list<array{name: string, visitors: int}>
     */
    public function devices(string $from, string $to, string $dimension = 'device', int $limit = 10): array
    {
        $this->length($from, $to);
        if (!in_array($dimension, self::DIMENSIONS, true)) {
            throw new \InvalidArgumentException(sprintf('dimension must be one of %s; "%s" is not.', implode(', ', self::DIMENSIONS), $dimension));
        }
        self::limit($limit);

        return $this->store instanceof VisitStats ? $this->store->devices($from, $to, $dimension, $limit) : [];
    }

    /**
     * Where visits came from: the first page view of the visit names its source, most visits first
     * ("(direct)" for none, "(not recorded)" for a row from before sources were kept). The visitor
     * class only; visitors are counted per day (NOTE). A store without Dimensions answers [].
     *
     * @since 0.107.0
     * @return list<array{name: string, visitors: int, visits: int}>
     */
    public function sources(string $from, string $to, int $limit = 10, int $offset = 0): array
    {
        return $this->dimension($from, $to, 'source', $limit, $offset);
    }

    /**
     * The other sites' pages visits came from (host and path), most visits first. See sources().
     *
     * @since 0.107.0
     * @return list<array{name: string, visitors: int, visits: int}>
     */
    public function referrers(string $from, string $to, int $limit = 10, int $offset = 0): array
    {
        return $this->dimension($from, $to, 'referrer', $limit, $offset);
    }

    /**
     * The values of one campaign dimension (utm_medium, utm_campaign, utm_content or utm_term) the
     * visits arrived with, most visits first. See sources().
     *
     * @since 0.107.0
     * @return list<array{name: string, visitors: int, visits: int}>
     */
    public function campaigns(string $from, string $to, string $dimension = 'utm_campaign', int $limit = 10, int $offset = 0): array
    {
        if (!in_array($dimension, self::CAMPAIGN_DIMENSIONS, true)) {
            throw new \InvalidArgumentException(sprintf('dimension must be one of %s; "%s" is not.', implode(', ', self::CAMPAIGN_DIMENSIONS), $dimension));
        }

        return $this->dimension($from, $to, $dimension, $limit, $offset);
    }

    /**
     * The visitors' countries (two capital letters; "unknown" where none was found), most visits
     * first. A visitor counts under one country per day. See sources().
     *
     * @since 0.107.0
     * @return list<array{name: string, visitors: int, visits: int}>
     */
    public function countries(string $from, string $to, int $limit = 10): array
    {
        return $this->dimension($from, $to, 'country', $limit, 0);
    }

    /**
     * The events of the period by name, most first (visitor class only; visitors per day, as NOTE
     * says). A store without EventStore answers [].
     *
     * @since 0.107.0
     * @return list<array{name: string, count: int, visitors: int}>
     */
    public function events(string $from, string $to, int $limit = 10, int $offset = 0): array
    {
        $this->listed($from, $to, $limit, $offset);

        return $this->store instanceof EventStore ? $this->store->events($from, $to, $limit, $offset) : [];
    }

    /**
     * The property values the events named $name carried, most first. An event counts once under
     * each of its properties. A store without EventStore answers [].
     *
     * @since 0.107.0
     * @return list<array{property: string, value: string, count: int, visitors: int}>
     */
    public function eventProperties(string $from, string $to, string $name, int $limit = 10, int $offset = 0): array
    {
        $this->listed($from, $to, $limit, $offset);
        if ($name === '') {
            throw new \InvalidArgumentException('name must not be empty.');
        }

        return $this->store instanceof EventStore ? $this->store->eventProperties($from, $to, $name, $limit, $offset) : [];
    }

    /**
     * What the data can show yet: whether the country panel has anything behind it (the setting
     * geo is on and a country list is imported), and from which day countries and events were
     * recorded (null: none yet, or a store that cannot tell). A panel hides or explains itself from this.
     *
     * @since 0.107.0
     * @return array{countries: bool, countries_since: ?string, events_since: ?string}
     */
    public function availability(): array
    {
        if (!$this->store instanceof Availability) {
            return ['countries' => false, 'countries_since' => null, 'events_since' => null];
        }

        return [
            'countries' => $this->geo && $this->store->hasCountryRanges(),
            'countries_since' => $this->store->firstCountryDay(),
            'events_since' => $this->store->firstEventDay(),
        ];
    }

    /**
     * One table of the period as rows, the whole of it (no top-N), read from the database as the
     * generator is read: no table is held in memory whole. Each row is keyed by EXPORT_COLUMNS[$table].
     * A store without Exports gives no rows. The table and the period are checked now, not at the
     * first row.
     *
     * @since 0.107.0
     * @return \Generator<int, array<string, string|int|null>>
     */
    public function export(string $table, string $from, string $to): \Generator
    {
        if (!isset(self::EXPORT_COLUMNS[$table])) {
            throw new \InvalidArgumentException(sprintf('table must be one of %s; "%s" is not.', implode(', ', array_keys(self::EXPORT_COLUMNS)), $table));
        }
        $this->length($from, $to);

        return $this->store instanceof Exports ? $this->store->exportRows($table, $from, $to) : (static fn (): \Generator => yield from [])();
    }

    /** @return list<array{name: string, visitors: int, visits: int}> */
    private function dimension(string $from, string $to, string $dimension, int $limit, int $offset): array
    {
        $this->listed($from, $to, $limit, $offset);

        return $this->store instanceof Dimensions ? $this->store->dimension($from, $to, $dimension, $limit, $offset) : [];
    }

    /** A valid period, limit and offset of a paged list. */
    private function listed(string $from, string $to, int $limit, int $offset): void
    {
        $this->length($from, $to);
        self::limit($limit);
        self::offset($offset);
    }

    /**
     * The change from $before to $now in percent, rounded to one decimal; null when $before is 0
     * (there is nothing to compare with, "new" rather than a percentage).
     *
     * @since 0.99.0
     */
    public static function change(int $now, int $before): ?float
    {
        if ($before === 0) {
            return null;
        }

        return round(($now - $before) / $before * 100, 1);
    }

    /**
     * The declared AI agents by family and kind, most requests first.
     *
     * @return list<array{family: string, kind: string, requests: int, by_kind: array{html: int, markdown: int, llms: int, feed: int, other: int}}>
     */
    public function aiAgents(string $from, string $to): array
    {
        $this->length($from, $to);

        return array_map(static fn (AgentRow $row): array => $row->toArray(), $this->store->agents($from, $to));
    }

    /**
     * The known bots, most requests first.
     *
     * @return list<array{name: string, requests: int}>
     */
    public function bots(string $from, string $to, int $limit = 20): array
    {
        $this->length($from, $to);
        self::limit($limit);

        return array_map(static fn (BotRow $row): array => $row->toArray(), $this->store->bots($from, $to, $limit));
    }

    /**
     * The pages that answered not found to visitors, most first.
     *
     * @return list<array{host: string, path: string, views: int, visitors: int}>
     */
    public function notFound(string $from, string $to, int $limit = 20): array
    {
        $this->length($from, $to);
        self::limit($limit);

        return array_map(static fn (PageRow $row): array => $row->toArray(), $this->store->notFound($from, $to, $limit));
    }

    /**
     * @param 'entry'|'exit' $role
     * @return list<array{host: string, path: string, visits: int}>
     */
    private function visitPages(string $from, string $to, string $role, int $limit, int $offset): array
    {
        $this->length($from, $to);
        self::limit($limit);
        self::offset($offset);

        return $this->store instanceof VisitStats ? $this->store->visitPages($from, $to, $role, $limit, $offset) : [];
    }

    /**
     * The stored days of a valid range.
     *
     * @return list<DayTotals>
     */
    private function days(string $from, string $to): array
    {
        $this->length($from, $to);

        return $this->store->days($from, $to);
    }

    /** The days of a valid range, both ends included. */
    private function length(string $from, string $to): int
    {
        $start = self::date('from', $from);
        $end = self::date('to', $to);
        if ($start > $end) {
            throw new \InvalidArgumentException(sprintf('"from" (%s) is after "to" (%s).', $from, $to));
        }
        $length = (int) $start->diff($end)->days + 1;
        if ($length > self::MAX_DAYS) {
            throw new \InvalidArgumentException(sprintf('The range is %d days; at most %d are read at once.', $length, self::MAX_DAYS));
        }

        return $length;
    }

    /**
     * Every day of the range, the stored ones as they are and the others as zeros.
     *
     * @param list<DayTotals> $stored
     * @return list<DayTotals>
     */
    private function filled(string $from, string $to, array $stored): array
    {
        $byDay = [];
        foreach ($stored as $day) {
            $byDay[$day->day] = $day;
        }
        // A day without hits is final once it has ended GRACE seconds ago, as FinaliseDays finalises.
        $finalBefore = Contexts::clock()->now()->modify('-' . FinaliseDays::GRACE . ' seconds')->setTimezone($this->timezone)->format('Y-m-d');
        $zero = array_fill_keys(AnalyticsStore::CLASSES, 0);
        $days = [];
        for ($day = self::date('from', $from), $end = self::date('to', $to); $day <= $end; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $days[] = $byDay[$date] ?? new DayTotals($date, $date < $finalBefore, $zero, $zero, $zero, 0);
        }

        return $days;
    }

    /**
     * @param list<DayTotals> $days
     * @return array<string, array{visitors: int, visits: int, page_views: int}|int>
     */
    private static function totals(array $days): array
    {
        $totals = [];
        foreach (AnalyticsStore::CLASSES as $class) {
            $sum = ['visitors' => 0, 'visits' => 0, 'page_views' => 0];
            foreach ($days as $day) {
                $sum['visitors'] += $day->visitors[$class] ?? 0;
                $sum['visits'] += $day->visits[$class] ?? 0;
                $sum['page_views'] += $day->pageViews[$class] ?? 0;
            }
            $totals[$class] = $sum;
        }
        $totals['not_found'] = array_sum(array_map(static fn (DayTotals $day): int => $day->notFound, $days));

        return $totals;
    }

    private function today(): \DateTimeImmutable
    {
        return self::date('to', Contexts::clock()->now()->setTimezone($this->timezone)->format('Y-m-d'));
    }

    private static function date(string $name, string $value): \DateTimeImmutable
    {
        // Dates only: counted in UTC, so a day is always 24 hours long.
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a date (Y-m-d): "%s".', $name, $value));
        }

        return $date;
    }

    private static function limit(int $limit): void
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException(sprintf('limit must be 1 to %d; %d is not.', self::MAX_LIMIT, $limit));
        }
    }

    private static function offset(int $offset): void
    {
        if ($offset < 0) {
            throw new \InvalidArgumentException(sprintf('offset must be 0 or more; %d is not.', $offset));
        }
    }
}
