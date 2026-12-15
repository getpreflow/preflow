<?php

declare(strict_types=1);

namespace Preflow\Analytics\Behaviour;

/**
 * What scoring a day would change (DayScoring::plan()), before anything is written, so
 * analytics:rescore --dry-run can show it and DayScoring::apply() can write exactly it.
 *
 * - $changes: the rows whose stored values change, by row id, with their new values. A row that
 *   stays as stored is not in it, so a day scored twice has no changes the second time.
 * - $toSuspected: per check (Checks::NAMES, each key always there), the visitor-days and page
 *   views that move to suspected through it. A row already suspected before counts nowhere.
 * - $toVisitor: the visitor-days and page views that a check had moved and that go back to visitor.
 * - $reclassed: the rows whose class the current lists and rules change, by stored class and the
 *   class the request now earns (suspected => bot => counts), before any check looks at them. A
 *   row a check had moved counts from suspected; one that is a visitor again counts in $toVisitor.
 *   A row may count in both $reclassed and $toSuspected: suspected → visitor by the rules, then
 *   visitor → suspected by a check. Without these the first re-score after a rule change would
 *   hide most of what it moves.
 *
 * Page views count as the day's totals count them: every row but a not_found one.
 *
 * @since 0.106.0
 */
final readonly class DayScore
{
    /**
     * @param array<string, array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>}> $changes row id => new values, only rows that change
     * @param array<string, array{visitor_days: int, page_views: int}> $toSuspected per check
     * @param array{visitor_days: int, page_views: int} $toVisitor rows going back to visitor
     * @param array<string, array<string, array{visitor_days: int, page_views: int}>> $reclassed stored class => new class => counts
     */
    public function __construct(
        public array $changes,
        public array $toSuspected,
        public array $toVisitor,
        public array $reclassed = [],
    ) {
    }

    /** A score that changes nothing (also what a store without raw rows gets). */
    public static function none(): self
    {
        $zero = ['visitor_days' => 0, 'page_views' => 0];

        return new self([], array_fill_keys(Checks::NAMES, $zero), $zero);
    }
}
