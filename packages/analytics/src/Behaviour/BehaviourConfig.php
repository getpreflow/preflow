<?php

declare(strict_types=1);

namespace Preflow\Analytics\Behaviour;

/**
 * The thresholds of the behaviour checks (config/analytics.php `behaviour`). A check set to null is
 * off, `behaviour => false` turns all of them off. An array is merged over the defaults, so a site
 * names only what it changes.
 *
 * - volume (150): more html page views than this in one visitor-day.
 * - timing (views 10, median_gap 2.0 s, spread 0.10): in one visit, at least `views` page views
 *   whose gaps have a median under `median_gap` seconds or whose spread (stddev / mean) is under `spread`.
 * - crawl (40): this many distinct html paths, none twice, none reached from the site itself.
 * - no_script (1): this many pages sent with the page script, and nothing came back from any page of the
 *   visitor-day (no leave report, no script event). One page is enough: a browser that ran the script
 *   reports back, one that did not is not a person's browser. Pages sent without the script never count.
 * - swarm (visitor_days 30, share 0.9): one user agent with this many single-page visitor-days
 *   without referrer, making up at least `share` of that user agent's visitor-days.
 * - burst (off; starting values factor 5.0, min 20): for sites without the script. Among the
 *   visitor-days nothing else moved, those with one page view, no referrer, no campaign and no report
 *   back are counted per hour of the analytics timezone; an hour with at least `factor` times the day's
 *   median hourly count (over all 24 hours) and at least `min` of them moves them all. Off by default:
 *   on a real site's copy it moved 23 % of the visitor page views, mostly one crawler storm, but a
 *   shared link without a campaign brings the same one-page visits in one hour, so a site turns it on
 *   knowingly, with `'burst' => []` (the starting values) or its own values, after a dry run.
 *
 * @since 0.106.0 burst and the one-page no_script since 0.107.0
 */
final readonly class BehaviourConfig
{
    /** burst's values when a site turns it on without naming them all (`'burst' => []`). */
    public const array BURST_START = ['factor' => 5.0, 'min' => 20];

    /**
     * @param array{views: int, median_gap: float, spread: float}|null $timing
     * @param array{visitor_days: int, share: float}|null $swarm
     * @param array{factor: float, min: int}|null $burst
     */
    public function __construct(
        public ?int $volume = 150,
        public ?array $timing = ['views' => 10, 'median_gap' => 2.0, 'spread' => 0.10],
        public ?int $crawl = 40,
        public ?int $noScript = 1,
        public ?array $swarm = ['visitor_days' => 30, 'share' => 0.9],
        public ?array $burst = null,
    ) {
    }

    /** @throws \InvalidArgumentException naming the key whose value has the wrong type */
    public static function from(mixed $value): self
    {
        if ($value === false) {
            return new self(null, null, null, null, null, null);
        }
        if ($value === null) {
            return new self();
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException('config/analytics.php behaviour must be an array or false.');
        }
        // A misspelt key would otherwise leave its check on at the default while the owner thinks it changed.
        foreach (array_keys($value) as $key) {
            if (!in_array($key, ['volume', 'timing', 'crawl', 'no_script', 'swarm', 'burst'], true)) {
                throw new \InvalidArgumentException("config/analytics.php behaviour has an unknown key {$key} (known: volume, timing, crawl, no_script, swarm, burst).");
            }
        }
        $defaults = new self();

        return new self(
            volume: self::count($value, 'volume', $defaults->volume),
            timing: self::timing(self::group($value, 'timing', $defaults->timing, ['views' => 'int', 'median_gap' => 'number', 'spread' => 'number'])),
            crawl: self::count($value, 'crawl', $defaults->crawl),
            noScript: self::count($value, 'no_script', $defaults->noScript),
            swarm: self::swarm(self::group($value, 'swarm', $defaults->swarm, ['visitor_days' => 'int', 'share' => 'number'])),
            burst: self::burst(self::group($value, 'burst', $defaults->burst, ['factor' => 'number', 'min' => 'int'])),
        );
    }

    /**
     * The checked group in the shape the constructor takes (group() has made sure each value is there with its type).
     *
     * @param array<string, int|float>|null $group
     * @return array{views: int, median_gap: float, spread: float}|null
     */
    private static function timing(?array $group): ?array
    {
        return $group === null ? null : ['views' => self::int($group, 'views'), 'median_gap' => self::number($group, 'median_gap'), 'spread' => self::number($group, 'spread')];
    }

    /**
     * @param array<string, int|float>|null $group
     * @return array{visitor_days: int, share: float}|null
     */
    private static function swarm(?array $group): ?array
    {
        return $group === null ? null : ['visitor_days' => self::int($group, 'visitor_days'), 'share' => self::number($group, 'share')];
    }

    /**
     * @param array<string, int|float>|null $group
     * @return array{factor: float, min: int}|null
     */
    private static function burst(?array $group): ?array
    {
        return $group === null ? null : ['factor' => self::number($group, 'factor'), 'min' => self::int($group, 'min')];
    }

    /** @param array<string, int|float> $group */
    private static function int(array $group, string $name): int
    {
        $value = $group[$name] ?? null;
        if (!is_int($value)) {
            throw new \LogicException("behaviour value {$name} was not checked as a whole number.");
        }

        return $value;
    }

    /** @param array<string, int|float> $group */
    private static function number(array $group, string $name): float
    {
        $value = $group[$name] ?? null;
        if (!is_float($value)) {
            throw new \LogicException("behaviour value {$name} was not checked as a number.");
        }

        return $value;
    }

    /** True while at least one check is on. */
    public function any(): bool
    {
        return $this->volume !== null || $this->timing !== null || $this->crawl !== null
            || $this->noScript !== null || $this->swarm !== null || $this->burst !== null;
    }

    /** @param array<string, mixed> $config */
    private static function count(array $config, string $key, ?int $default): ?int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }
        $value = $config[$key];
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 1) {
            throw new \InvalidArgumentException("config/analytics.php behaviour {$key} must be a whole number, 1 or more, or null.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, int|float>|null $default
     * @param array<string, 'int'|'number'> $fields
     * @return array<string, int|float>|null
     */
    private static function group(array $config, string $key, ?array $default, array $fields): ?array
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }
        $value = $config[$key];
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException("config/analytics.php behaviour {$key} must be an array or null.");
        }
        foreach ($value as $name => $item) {
            if (!array_key_exists($name, $fields)) {
                throw new \InvalidArgumentException("config/analytics.php behaviour {$key} has an unknown key {$name} (known: " . implode(', ', array_keys($fields)) . ').');
            }
            if ($item === null) {
                throw new \InvalidArgumentException("config/analytics.php behaviour {$key} {$name} cannot be null; set {$key} to null to turn the check off.");
            }
        }
        $base = $default ?? self::fresh($key);
        $out = [];
        foreach ($fields as $name => $type) {
            $item = $value[$name] ?? $base[$name];
            // timing views below 2 would leave a visit without a single gap to measure.
            $min = $key === 'timing' && $name === 'views' ? 2 : 1;
            // A burst factor of 1 or less would call the median hour itself a burst.
            $above = $key === 'burst' && $name === 'factor' ? 1 : 0;
            $ok = $type === 'int' ? is_int($item) && $item >= $min : (is_int($item) || is_float($item)) && $item > $above;
            if (!$ok) {
                throw new \InvalidArgumentException("config/analytics.php behaviour {$key} {$name} must be a " . ($type === 'int' ? "whole number, {$min} or more." : ($above > 0 ? "number greater than {$above}." : 'positive number.')));
            }
            $out[$name] = $type === 'int' ? $item : (float) $item;
        }

        return $out;
    }

    /**
     * The values a group starts from when it is on but has no default (burst, off by default) or is
     * set back on after null.
     *
     * @return array<string, int|float>
     */
    private static function fresh(string $key): array
    {
        $defaults = new self();

        return match ($key) {
            'timing' => $defaults->timing,
            'burst' => self::BURST_START,
            default => $defaults->swarm,
        } ?? [];
    }
}
