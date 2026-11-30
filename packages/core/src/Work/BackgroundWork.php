<?php

declare(strict_types=1);

namespace Preflow\Core\Work;

/**
 * Work a package or site does in the background, outside every request: pruning old rows,
 * finishing a day's totals. preflow pages:work (the cron, every minute) runs each work added to
 * BackgroundWorks after the page cache's queue, with the time that is left of its budget.
 *
 * @since 0.98.0
 */
interface BackgroundWork
{
    /** A short name for the output and the log ("analytics"). */
    public function name(): string;

    /**
     * Does what is due, stopping once $budgetSeconds have passed (what is left waits for the next
     * run). The budget may be 0 when the queue used it all. Throw to report a failure: it is
     * printed and logged, and the other works still run.
     */
    public function run(float $budgetSeconds): void;
}
