<?php

declare(strict_types=1);

namespace Preflow\Analytics\Behaviour;

/**
 * The behaviour checks, pure: rows in, row ids with the name of the check that moves them out. No
 * store, no database, no clock, so every boundary can be tested with a handful of arrays.
 *
 * A "visitor-day" is all rows of one visitor in the rows given (one day's). When one fires, every
 * row of it moves, whatever its kind, named by the first check that fires in the order volume,
 * timing, crawl, no_script, swarm, burst. Only html rows count as page views. A single page view is never
 * evidence on its own: only `swarm` and `burst` look at single-page visitor-days, and only as a crowd
 * (`swarm` of one user agent, `burst` of one hour). `no_script` is the exception: one page sent with the
 * script that nothing reported back from is evidence, since a browser that ran the script reports.
 *
 * A row has what DayScoring gives it: reported (a leave report arrived, or a script event names the
 * row), hour (0-23 in the analytics timezone) and campaign (the stored query has a non-empty utm_* or ref).
 *
 * @since 0.106.0 (burst and the one-page no_script since 0.107.0)
 */
final class Checks
{
    /** The checks by name, in the order they are tried; a row moved by one carries beh:<name>. */
    public const array NAMES = ['volume', 'timing', 'crawl', 'no_script', 'swarm', 'burst'];

    public function __construct(private readonly BehaviourConfig $config)
    {
    }

    /**
     * @param list<array{id: string, visitor: string, visit: int, at: int, kind: string, path: string, userAgent: string, referrer: ?string, sameSite: ?bool, script: bool, leftMs: ?int, reported: bool, hour: int, campaign: bool}> $rows the day's rows of class visitor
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
            foreach ($this->swarm($rest, $this->config->swarm) as $visitor => $ids) {
                foreach ($ids as $id) {
                    $moved[$id] = 'swarm';
                }
                unset($rest[$visitor]);
            }
        }
        if ($this->config->burst !== null) {
            foreach ($this->burst($rest, $this->config->burst) as $id) {
                $moved[$id] = 'burst';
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
            if ($row['reported']) {
                return false;
            }
        }
        $withScript = array_filter($html, static fn (array $r): bool => $r['script'] === true);

        return count($withScript) >= $limit;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $days visitor-days that no other check named
     * @param array{visitor_days: int, share: float} $limits the swarm check's values (it is on)
     * @return array<string, list<string>> row ids by visitor, of the single visitor-days of swarming user agents
     */
    private function swarm(array $days, array $limits): array
    {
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
                $perAgent[$agent]['singles'][$rows[0]['visitor']] = array_column($rows, 'id');
            }
        }

        $ids = [];
        foreach ($perAgent as $agent) {
            $singles = $agent['singles'] ?? [];
            if (count($singles) >= $limits['visitor_days'] && count($singles) / $agent['days'] >= $limits['share']) {
                $ids += $singles;
            }
        }

        return $ids;
    }

    /**
     * Counts the bare single views per hour and names every one of an hour that stands out. A bare
     * single view is a visitor-day of exactly one html row without referrer, same-site referrer or
     * campaign, and with nothing reported back from any of its rows. The hours are the 24 local
     * hours: a repeated hour on a 25-hour day adds to its bucket, a skipped one stays 0, so the
     * median is always over 24 numbers and a day without bare views has no burst.
     *
     * @param array<string, list<array<string, mixed>>> $days visitor-days that no other check named
     * @param array{factor: float, min: int} $limits the burst check's values (it is on)
     * @return list<string> ids of the rows of the bare single views in the burst hours
     */
    private function burst(array $days, array $limits): array
    {
        $perHour = array_fill(0, 24, []);
        $counts = array_fill(0, 24, 0);
        foreach ($days as $rows) {
            $html = array_values(array_filter($rows, static fn (array $r): bool => $r['kind'] === 'html'));
            if (count($html) !== 1) {
                continue;
            }
            $view = $html[0];
            if ($view['referrer'] !== null || $view['sameSite'] === true || $view['campaign']) {
                continue;
            }
            foreach ($rows as $row) {
                if ($row['reported']) {
                    continue 2;
                }
            }
            array_push($perHour[$view['hour']], ...array_column($rows, 'id'));
            $counts[$view['hour']]++;
        }

        $sorted = $counts;
        sort($sorted);
        $median = ($sorted[11] + $sorted[12]) / 2;

        $ids = [];
        foreach ($counts as $hour => $count) {
            if ($count >= $limits['min'] && $count >= $limits['factor'] * $median) {
                array_push($ids, ...$perHour[$hour]);
            }
        }

        return $ids;
    }
}
