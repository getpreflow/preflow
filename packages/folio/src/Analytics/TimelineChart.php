<?php

declare(strict_types=1);

namespace Preflow\Folio\Analytics;

/**
 * The geometry of the chart over time: one bar per day of the period (the visitor class, by the
 * metric), the previous period as a line over it, round ticks and at most seven date labels.
 * Pure arithmetic on what AnalyticsReader::timeline() answered; the template only prints it
 * (SVG attributes, since the CSP refuses style attributes).
 *
 * The scale: the smallest round step (1, 2 or 5 times a power of ten) for which at most four
 * steps reach the highest value of both series; the top is the step times that many steps. With
 * every value 0, step and top are 1 and the bars are flat.
 *
 * @since 0.99.0
 */
final class TimelineChart
{
    public const int WIDTH = 1000;
    public const int HEIGHT = 240;
    private const int MAX_STEPS = 4;
    private const int MAX_LABELS = 7;
    /** The share of a day's slot the bar fills. */
    private const float BAR_SHARE = 0.7;

    /**
     * @param list<array<string, mixed>> $timeline AnalyticsReader::overview()["timeline"]: the period's days
     * @param list<array<string, mixed>> $previous  AnalyticsReader::overview()["previous_timeline"]: the comparison period's days
     * @return array{
     *     width: int, height: int,
     *     bars: list<array{x: float, y: float, width: float, height: float, day: string, value: int, provisional: bool}>,
     *     previous: string,
     *     ticks: list<array{y: float, label: string}>,
     *     labels: list<array{x: float, label: string}>
     * }
     */
    public static function build(array $timeline, array $previous, string $metric): array
    {
        $values = array_map(static fn (array $day): int => self::value($day, $metric), $timeline);
        $before = array_map(static fn (array $day): int => self::value($day, $metric), $previous);

        $max = max([0, ...$values, ...$before]);
        $step = self::step($max);
        $top = $step * max(1, (int) ceil($max / $step));

        $count = count($timeline);
        $slot = $count > 0 ? self::WIDTH / $count : 0.0;
        $barWidth = $slot * self::BAR_SHARE;

        $bars = [];
        foreach ($timeline as $i => $day) {
            $height = self::HEIGHT * $values[$i] / $top;
            $bars[] = [
                'x' => round($i * $slot + ($slot - $barWidth) / 2, 2),
                'y' => round(self::HEIGHT - $height, 2),
                'width' => round($barWidth, 2),
                'height' => round($height, 2),
                'day' => (string) $day['day'],
                'value' => $values[$i],
                'provisional' => !($day['final'] ?? true),
            ];
        }

        $points = [];
        foreach (array_slice($before, 0, $count) as $i => $value) {
            $points[] = self::number(($i + 0.5) * $slot) . ',' . self::number(self::HEIGHT - self::HEIGHT * $value / $top);
        }

        $ticks = [];
        for ($value = 0; $value <= $top; $value += $step) {
            $ticks[] = ['y' => round(self::HEIGHT - self::HEIGHT * $value / $top, 2), 'label' => (string) $value];
        }

        $labels = [];
        $shown = min(self::MAX_LABELS, $count);
        for ($k = 0; $k < $shown; $k++) {
            $i = $shown === 1 ? 0 : (int) round($k * ($count - 1) / ($shown - 1));
            $labels[] = [
                'x' => round(($i + 0.5) * $slot, 2),
                'label' => self::label((string) $timeline[$i]['day']),
            ];
        }

        return [
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'bars' => $bars,
            'previous' => max([0, ...$before]) === 0 ? '' : implode(' ', $points),
            'ticks' => $ticks,
            'labels' => $labels,
        ];
    }

    /** @param array<string, mixed> $day */
    private static function value(array $day, string $metric): int
    {
        $counts = $day[$metric] ?? [];

        return is_array($counts) ? (int) ($counts['visitor'] ?? 0) : 0;
    }

    private static function step(int $max): int
    {
        for ($power = 1; ; $power *= 10) {
            foreach ([1, 2, 5] as $factor) {
                $step = $factor * $power;
                if ((int) ceil($max / $step) <= self::MAX_STEPS) {
                    return $step;
                }
            }
        }
    }

    /** "2026-12-01" as "01.12.": short and the same in every language. */
    private static function label(string $day): string
    {
        return substr($day, 8, 2) . '.' . substr($day, 5, 2) . '.';
    }

    private static function number(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
