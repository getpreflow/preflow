<?php

declare(strict_types=1);

namespace Preflow\Analytics\Script;

use Preflow\Core\Routing\RouteMode;
use Preflow\Routing\RouteEntry;
use Preflow\Routing\RoutePattern;

/**
 * The page script's two routes, registered only while analytics and its `script` setting are on:
 * GET {prefix}/s.js (the script) and POST {prefix}/e (its beacon). The prefix is the `script_path`
 * setting (default /--p), a non-public path, so neither route is ever counted or treated as a
 * page. Only that one prefix answers.
 *
 * Since 0.107.0 the prefix is a parameter; the constants PREFIX, SCRIPT and EVENT (the fixed
 * /--analytics paths of 0.106) are gone.
 *
 * @since 0.106.0
 */
final class ScriptRoutes
{
    /** @return list<RouteEntry> */
    public static function entries(string $prefix): array
    {
        $entries = [];
        foreach ([[$prefix . '/s.js', 'GET', 'script'], [$prefix . '/e', 'POST', 'event']] as [$pattern, $method, $action]) {
            $compiled = RoutePattern::compile($pattern);
            $entries[] = new RouteEntry(
                pattern: $pattern,
                handler: ScriptController::class . '@' . $action,
                method: $method,
                mode: RouteMode::Action,
                paramNames: $compiled['paramNames'],
                regex: $compiled['regex'],
                isCatchAll: $compiled['isCatchAll'],
                // As #[CsrfExempt] on ScriptController says; the event route is the one it matters for.
                csrfExempt: true,
            );
        }

        return $entries;
    }
}
