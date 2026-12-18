<?php

declare(strict_types=1);

namespace Preflow\Analytics\Behaviour;

use Preflow\Analytics\Classify\StoredRowClassifier;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\ClassColumns;
use Preflow\Analytics\Store\RawRows;

/**
 * Scores a stored day with the behaviour checks: at finalisation (FinaliseDays) and in
 * analytics:rescore. plan() works out what would change and writes nothing; apply() writes it.
 *
 * Scoring must give the same result however often it runs, and must be undone by itself when a
 * threshold goes up or a check goes off. So it never builds on its own earlier result: each row
 * starts again from its request-time values, the class the request itself earned.
 *
 * - With a StoredRowClassifier ($reclassify) those are the row classed again with the current
 *   lists and rules (so a rule changed since the request applies too).
 * - Without one they are the stored values with every beh:* signal removed, and class visitor
 *   when the row carried one: scoring only ever moves visitor rows, so a beh:* row was a visitor.
 *
 * Only rows whose request-time class is visitor go to Checks::score(); a row it names becomes
 * suspected with its signals plus beh:<check>. Rows of ai, bot or suspected (at request time) keep
 * their request-time values, never a beh:* signal.
 *
 * Values are compared as the store writes them (ClassColumns), so a name longer than its column
 * is no change the next time. Besides the check moves, plan() counts the rows the rules class
 * differently now (DayScore::$reclassed).
 *
 * Besides what the stored row says, each row given to the checks has `reported` (a leave report came
 * back, or a script event names it: RawRows' `scriptEvent`; an app event never counts), `hour` (the local
 * hour in the analytics timezone, which a DayScoring is given) and `campaign` (the query has a
 * non-empty utm_* or ref).
 *
 * A day is read once, row by row (RawRows::rawRows()); per visitor row it holds only what the
 * checks read and what is needed to compare, so a busy day of a few thousand rows stays small.
 * A store without RawRows gets an empty score: nothing is scored, nothing changes.
 *
 * With a StoredRowClassifier, apply() also hands rebuild() each row's source and campaign worked
 * out again (StoredRowClassifier::derived()), so scoring a day fills them on rows recorded before
 * 0.107. They play no part in the checks.
 *
 * @since 0.106.0
 */
final class DayScoring
{
    /** The analytics timezone: the hours `burst` counts in. */
    private readonly \DateTimeZone $timezone;

    public function __construct(
        private readonly AnalyticsStore $store,
        private readonly Checks $checks,
        private readonly ?StoredRowClassifier $reclassify,
        ?\DateTimeZone $timezone = null,
    ) {
        $this->timezone = $timezone ?? new \DateTimeZone('UTC');
    }

    public function plan(string $day): DayScore
    {
        if (!$this->store instanceof RawRows) {
            return DayScore::none();
        }

        $changes = [];
        // Rows the rules class differently: stored class => new class => visitors, and => page views.
        /** @var array<string, array<string, array<string, true>>> $reclassedDays */
        $reclassedDays = [];
        /** @var array<string, array<string, int>> $reclassedViews */
        $reclassedViews = [];
        $visitorRows = [];
        // Per visitor row: its request-time values, its stored values (serialised, to compare)
        // and whether a check had moved it.
        $held = [];
        foreach ($this->store->rawRows($day) as $row) {
            $stored = self::values($row);
            $moved = self::hasBehaviour($stored['signals']);
            $request = $this->reclassify !== null
                ? ClassColumns::asStored($this->reclassify->classify($row)->toArray())
                : self::withoutBehaviour($stored, $moved);
            // A row a check had moved was a visitor: it is classed again only when it is no longer one.
            if ($moved ? $request['class'] !== 'visitor' : $request['class'] !== $stored['class']) {
                [$from, $to] = [$stored['class'], $request['class']];
                $reclassedDays[$from][$to][(string) $row['visitor']] = true;
                $reclassedViews[$from][$to] = ($reclassedViews[$from][$to] ?? 0) + ($row['kind'] !== 'not_found' ? 1 : 0);
            }
            if ($request['class'] !== 'visitor') {
                if ($request !== $stored) {
                    $changes[$row['id']] = $request;
                }
                continue;
            }
            $visitorRows[] = [
                'id' => (string) $row['id'],
                'visitor' => (string) $row['visitor'],
                'visit' => (int) $row['visit'],
                'at' => (int) $row['at'],
                'kind' => (string) $row['kind'],
                'path' => (string) $row['path'],
                'userAgent' => (string) $row['userAgent'],
                'referrer' => $row['referrer'],
                'sameSite' => $row['sameSite'] ?? null,
                'script' => (bool) ($row['script'] ?? false),
                'leftMs' => $row['leftMs'] ?? null,
                // Reported back: the page's leave report arrived, or a script event names the page view.
                'reported' => ($row['leftMs'] ?? null) !== null || ($row['scriptEvent'] ?? false) === true,
                'hour' => (int) (new \DateTimeImmutable('@' . $row['at']))->setTimezone($this->timezone)->format('G'),
                'campaign' => self::campaign((string) ($row['query'] ?? '')),
            ];
            $held[$row['id']] = [$request, serialize($stored), $moved];
        }

        $scored = $this->checks->score($visitorRows);

        $suspectedViews = array_fill_keys(Checks::NAMES, 0);
        $suspectedDays = array_fill_keys(Checks::NAMES, []);
        $visitorViews = 0;
        $visitorDays = [];
        foreach ($visitorRows as $row) {
            [$request, $stored, $moved] = $held[$row['id']];
            $check = $scored[$row['id']] ?? null;
            $new = $check === null ? $request : [
                'class' => 'suspected',
                'family' => $request['family'],
                'agentKind' => $request['agentKind'],
                'botName' => $request['botName'],
                'signals' => [...$request['signals'], 'beh:' . $check],
            ];
            if (serialize($new) !== $stored) {
                $changes[$row['id']] = $new;
            }
            $pageView = $row['kind'] !== 'not_found' ? 1 : 0;
            if ($check !== null && !$moved) {
                $suspectedDays[$check][$row['visitor']] = true;
                $suspectedViews[$check] += $pageView;
            } elseif ($check === null && $moved) {
                $visitorDays[$row['visitor']] = true;
                $visitorViews += $pageView;
            }
        }
        $toSuspected = [];
        foreach (Checks::NAMES as $check) {
            $toSuspected[$check] = ['visitor_days' => count($suspectedDays[$check]), 'page_views' => $suspectedViews[$check]];
        }

        $pairs = [];
        foreach (AnalyticsStore::CLASSES as $from) {
            foreach (AnalyticsStore::CLASSES as $to) {
                if (isset($reclassedDays[$from][$to])) {
                    $pairs[$from][$to] = ['visitor_days' => count($reclassedDays[$from][$to]), 'page_views' => $reclassedViews[$from][$to] ?? 0];
                }
            }
        }

        return new DayScore($changes, $toSuspected, ['visitor_days' => count($visitorDays), 'page_views' => $visitorViews], $pairs);
    }

    /**
     * Writes the score: the changed rows get their new values, every other row keeps what it
     * has (a row recorded since plan() too), then the day's totals are rebuilt.
     */
    public function apply(string $day, DayScore $score): void
    {
        $changes = $score->changes;
        $reclassify = $this->reclassify;
        $this->store->rebuild($day, static function (array $row) use ($changes, $reclassify): array {
            $values = $changes[$row['id']] ?? self::values($row);

            return $reclassify === null ? $values : [...$values, 'derived' => $reclassify->derived($row)];
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>}
     */
    private static function values(array $row): array
    {
        return [
            'class' => (string) $row['class'],
            'family' => $row['family'],
            'agentKind' => $row['agentKind'],
            'botName' => $row['botName'],
            'signals' => array_values($row['signals']),
        ];
    }

    /** Whether the stored query names a campaign: any utm_* or ref with a value. */
    private static function campaign(string $query): bool
    {
        if ($query === '') {
            return false;
        }
        parse_str(ltrim($query, '?'), $params);
        foreach ($params as $key => $value) {
            $key = strtolower((string) $key);
            if (($key === 'ref' || str_starts_with($key, 'utm_')) && $value !== '' && $value !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $signals */
    private static function hasBehaviour(array $signals): bool
    {
        foreach ($signals as $signal) {
            if (str_starts_with($signal, 'beh:')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored values as the request left them: no beh:* signal, and class visitor when a check
     * had moved the row.
     *
     * @param array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>} $stored
     * @return array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>}
     */
    private static function withoutBehaviour(array $stored, bool $moved): array
    {
        if (!$moved) {
            return $stored;
        }

        // Same keys in the same order as values(), so the two compare as equal when nothing changed.
        return [
            'class' => 'visitor',
            'family' => $stored['family'],
            'agentKind' => $stored['agentKind'],
            'botName' => $stored['botName'],
            'signals' => array_values(array_filter($stored['signals'], static fn (string $s): bool => !str_starts_with($s, 'beh:'))),
        ];
    }
}
