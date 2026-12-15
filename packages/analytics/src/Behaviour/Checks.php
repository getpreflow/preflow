<?php

declare(strict_types=1);

namespace Preflow\Analytics\Behaviour;

/**
 * The behaviour checks, pure: rows in, row ids with the name of the check that moves them out. No
 * store, no database, no clock, so every boundary can be tested with a handful of arrays.
 *
 * A "visitor-day" is all rows of one visitor in the rows given (one day's). When one fires, every
 * row of it moves, whatever its kind, named by the first check that fires in the order volume,
 * timing, crawl, no_script, swarm. Only html rows count as page views. A single page view is never
 * evidence on its own: only `swarm` looks at single-page visitor-days, and only as a crowd.
 *
 * @since 0.106.0
 */
final class Checks
{
    /** The checks by name, in the order they are tried; a row moved by one carries beh:<name>. */
    public const array NAMES = ['volume', 'timing', 'crawl', 'no_script', 'swarm'];

    public function __construct(private readonly BehaviourConfig $config)
    {
    }

    /**
     * @param list<array{id: string, visitor: string, visit: int, at: int, kind: string, path: string, userAgent: string, referrer: ?string, sameSite: ?bool, script: bool, leftMs: ?int}> $rows the day's rows of class visitor
     * @return array<string, string> row id => check name
     */
    public function score(array $rows): array
    {
        if (!$this->config->any()) {
            return [];
        }
        $days = [];
        foreach ($rows as $row) {
            $days[$row['visitor']][] = $row;
        }

        $moved = [];
        $rest = [];
        foreach ($days as $visitor => $dayRows) {
            $check = $this->firstFiring($dayRows);
            if ($check === null) {
                $rest[$visitor] = $dayRows;
                continue;
            }
            foreach ($dayRows as $row) {
                $moved[$row['id']] = $check;
            }
        }

        if ($this->config->swarm !== null) {
            foreach ($this->swarm($rest) as $id) {
                $moved[$id] = 'swarm';
            }
        }

        return $moved;
    }

    /** @param list<array<string, mixed>> $rows one visitor-day */
    private function firstFiring(array $rows): ?string
    {
        $html = array_values(array_filter($rows, static fn (array $r): bool => $r['kind'] === 'html'));
        $c = $this->config;

        if ($c->volume !== null && count($html) > $c->volume) {
            return 'volume';
        }
        if ($c->timing !== null && $this->timing($html, $c->timing)) {
            return 'timing';
        }
        if ($c->crawl !== null && $this->crawl($rows, $html, $c->crawl)) {
            return 'crawl';
        }
        if ($c->noScript !== null && $this->noScript($rows, $html, $c->noScript)) {
            return 'no_script';
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $html
     * @param array{views: int, median_gap: float, spread: float} $limits
     */
    private function timing(array $html, array $limits): bool
    {
        $visits = [];
        foreach ($html as $row) {
            $visits[$row['visit']][] = $row['at'];
        }
        foreach ($visits as $times) {
            // Two page views are the least that leave a gap to measure, whatever the config says.
            if (count($times) < max(2, $limits['views'])) {
                continue;
            }
            sort($times);
            $gaps = [];
            for ($i = 1, $n = count($times); $i < $n; $i++) {
                $gaps[] = $times[$i] - $times[$i - 1];
            }
            sort($gaps);
            $count = count($gaps);
            $mid = intdiv($count, 2);
            $median = $count % 2 === 1 ? $gaps[$mid] : ($gaps[$mid - 1] + $gaps[$mid]) / 2;
            if ($median < $limits['median_gap']) {
                return true;
            }
            $mean = array_sum($gaps) / $count;
            if ($mean > 0) {
                $variance = array_sum(array_map(static fn (int $g): float => ($g - $mean) ** 2, $gaps)) / $count;
                if (sqrt($variance) / $mean < $limits['spread']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $html
     */
    private function crawl(array $rows, array $html, int $limit): bool
    {
        foreach ($rows as $row) {
            if ($row['sameSite'] === null || $row['sameSite'] === true) {
                // null: a row from before sameSite was recorded, so the day cannot be judged.
                return false;
            }
        }
        $paths = array_column($html, 'path');

        return count($paths) >= $limit && count(array_unique($paths)) === count($paths);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $html
     */
    private function noScript(array $rows, array $html, int $limit): bool
    {
        foreach ($rows as $row) {
            if ($row['leftMs'] !== null) {
                return false;
            }
        }
        $withScript = array_filter($html, static fn (array $r): bool => $r['script'] === true);

        return count($withScript) >= $limit;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $days visitor-days that no other check named
     * @return list<string> ids of the single visitor-days of swarming user agents
     */
    private function swarm(array $days): array
    {
        $limits = $this->config->swarm;
        $perAgent = [];
        foreach ($days as $rows) {
            $html = array_filter($rows, static fn (array $r): bool => $r['kind'] === 'html');
            $single = count($html) === 1;
            foreach ($rows as $row) {
                if ($row['referrer'] !== null || $row['sameSite'] === true) {
                    $single = false;
                }
            }
            $agent = (string) $rows[0]['userAgent'];
            $perAgent[$agent]['days'] = ($perAgent[$agent]['days'] ?? 0) + 1;
            if ($single) {
                $perAgent[$agent]['singles'][] = array_column($rows, 'id');
            }
        }

        $ids = [];
        foreach ($perAgent as $agent) {
            $singles = $agent['singles'] ?? [];
            if (count($singles) >= $limits['visitor_days'] && count($singles) / $agent['days'] >= $limits['share']) {
                foreach ($singles as $dayIds) {
                    array_push($ids, ...$dayIds);
                }
            }
        }

        return $ids;
    }
}
