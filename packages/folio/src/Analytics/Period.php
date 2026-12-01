<?php

declare(strict_types=1);

namespace Preflow\Folio\Analytics;

use Preflow\Analytics\AnalyticsReader;

/**
 * The period and metric the Analytics screen shows, from its query (?period=, ?from=&to=, ?metric=).
 * Today and every range come from the reader (its timezone, the clock of the context); a custom
 * period that is wrong falls back to the last 30 days and says why in $problem, a translation key.
 *
 * Presets: today, 7d, 30d (the default), month (this month, to today), last-month, 12m (365 days
 * ending today) and custom (?from=&to=, at most 366 days, not after today).
 *
 * @since 0.99.0
 */
final readonly class Period
{
    public const array PRESETS = ['today', '7d', '30d', 'month', 'last-month', '12m', 'custom'];
    public const array METRICS = ['visitors', 'visits', 'page_views'];
    public const string DEFAULT_PRESET = '30d';
    public const string DEFAULT_METRIC = 'visitors';

    /**
     * @param string  $from    Y-m-d
     * @param string  $to      Y-m-d
     * @param ?string $problem translation key of what was wrong with a custom period, else null
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $preset,
        public ?string $problem,
        public string $metric,
    ) {}

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query, AnalyticsReader $reader): self
    {
        $metric = is_string($query['metric'] ?? null) && in_array($query['metric'], self::METRICS, true) ? $query['metric'] : self::DEFAULT_METRIC;
        $preset = is_string($query['period'] ?? null) && in_array($query['period'], self::PRESETS, true) ? $query['period'] : self::DEFAULT_PRESET;
        $today = $reader->range(null, null)[1];

        if ($preset === 'custom') {
            $problem = self::problem($query['from'] ?? null, $query['to'] ?? null, $today);
            if ($problem === null) {
                [$from, $to] = $reader->range((string) $query['from'], (string) $query['to']);

                return new self($from, $to, 'custom', null, $metric);
            }
            [$from, $to] = $reader->range(null, null);

            return new self($from, $to, self::DEFAULT_PRESET, 'analytics-admin.period.problem.' . $problem, $metric);
        }

        [$from, $to] = match ($preset) {
            'today' => [$today, $today],
            '7d' => [self::shift($today, '-6 days'), $today],
            'month' => [substr($today, 0, 8) . '01', $today],
            'last-month' => [self::shift($today, 'first day of last month'), self::shift($today, 'last day of last month')],
            '12m' => [self::shift($today, '-364 days'), $today],
            default => $reader->range(null, null),
        };

        return new self($from, $to, $preset, null, $metric);
    }

    /** The name of what is wrong (order, length, date, future) with a custom period, or null. */
    private static function problem(mixed $from, mixed $to, string $today): ?string
    {
        $start = self::parse($from);
        $end = self::parse($to);
        if ($start === null || $end === null) {
            return 'date';
        }
        if ($start > $end) {
            return 'order';
        }
        if ($end > $today) {
            return 'future';
        }
        $days = (int) self::day($start)->diff(self::day($end))->days + 1;

        return $days > AnalyticsReader::MAX_DAYS ? 'length' : null;
    }

    /** The Y-m-d a value spells, or null when it is not a real date. */
    private static function parse(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private static function shift(string $day, string $modifier): string
    {
        return self::day($day)->modify($modifier)->format('Y-m-d');
    }

    /** A given Y-m-d as a date at midnight UTC (parsing only; "now" comes from the reader). */
    private static function day(string $day): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) ?: throw new \LogicException('Not a day: ' . $day);
    }
}
