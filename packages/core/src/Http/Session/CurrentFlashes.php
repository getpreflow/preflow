<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Session;

/**
 * A session that can tell the flashes set during this request from the previous request's.
 * getFlash() reads the previous request's first (the notice the page shows now), so it cannot say
 * whether code in this request already left a message; currentFlash() reads only this request's.
 * Optional: the core's sessions implement it; ask with instanceof.
 *
 * @since 0.102.0
 */
interface CurrentFlashes
{
    /** The flash $key set during this request, or $default. */
    public function currentFlash(string $key, mixed $default = null): mixed;
}
