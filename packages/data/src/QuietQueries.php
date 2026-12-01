<?php

declare(strict_types=1);

namespace Preflow\Data;

/**
 * A storage that can run work without logging its queries: the debug collector (the debug
 * toolbar) records no statement and no binding of the queries run inside quietly(). For values
 * that must never be shown, such as a visitor's address while its network is looked up. Logging
 * resumes when the closure returns or throws; nested calls stay quiet until the outermost ends.
 * The PDO drivers implement it. A storage that logs its queries must implement it too, or a
 * caller that looks up such a value (preflow/analytics' network lookup) has its bindings logged.
 *
 * @since 0.98.0
 */
interface QuietQueries
{
    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function quietly(\Closure $work): mixed;
}
