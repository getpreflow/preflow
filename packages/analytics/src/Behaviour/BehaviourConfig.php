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
 * - no_script (8): this many pages that carried the page script, and not one beacon came back.
 * - swarm (visitor_days 30, share 0.9): one user agent with this many single-page visitor-days
 *   without referrer, making up at least `share` of that user agent's visitor-days.
 *
 * @since 0.106.0
 */
final readonly class BehaviourConfig
{
    /**
     * @param array{views: int, median_gap: float, spread: float}|null $timing
     * @param array{visitor_days: int, share: float}|null $swarm
     */
    public function __construct(
        public ?int $volume = 150,
        public ?array $timing = ['views' => 10, 'median_gap' => 2.0, 'spread' => 0.10],
        public ?int $crawl = 40,
        public ?int $noScript = 8,
        public ?array $swarm = ['visitor_days' => 30, 'share' => 0.9],
    ) {
    }

    /** @throws \InvalidArgumentException naming the key whose value has the wrong type */
    public static function from(mixed $value): self
    {
        if ($value === false) {
            return new self(null, null, null, null, null);
        }
        if ($value === null) {
            return new self();
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException('config/analytics.php behaviour must be an array or false.');
        }
        // A misspelt key would otherwise leave its check on at the default while the owner thinks it changed.
        foreach (array_keys($value) as $key) {
            if (!in_array($key, ['volume', 'timing', 'crawl', 'no_script', 'swarm'], true)) {
                throw new \InvalidArgumentException("config/analytics.php behaviour has an unknown key {$key} (known: volume, timing, crawl, no_script, swarm).");
            }
        }
        $defaults = new self();

        return new self(
            volume: self::count($value, 'volume', $defaults->volume),
            timing: self::group($value, 'timing', $defaults->timing, ['views' => 'int', 'median_gap' => 'number', 'spread' => 'number']),
            crawl: self::count($value, 'crawl', $defaults->crawl),
            noScript: self::count($value, 'no_script', $defaults->noScript),
            swarm: self::group($value, 'swarm', $defaults->swarm, ['visitor_days' => 'int', 'share' => 'number']),
        );
    }

    /** True while at least one check is on. */
    public function any(): bool
    {
        return $this->volume !== null || $this->timing !== null || $this->crawl !== null
            || $this->noScript !== null || $this->swarm !== null;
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
            $ok = $type === 'int' ? is_int($item) && $item >= $min : (is_int($item) || is_float($item)) && $item > 0;
            if (!$ok) {
                throw new \InvalidArgumentException("config/analytics.php behaviour {$key} {$name} must be a " . ($type === 'int' ? "whole number, {$min} or more." : 'positive number.'));
            }
            $out[$name] = $type === 'int' ? $item : (float) $item;
        }

        return $out;
    }

    /** @return array<string, int|float> the default of a group, for a group set back on after null */
    private static function fresh(string $key): array
    {
        $defaults = new self();

        return ($key === 'timing' ? $defaults->timing : $defaults->swarm) ?? [];
    }
}
