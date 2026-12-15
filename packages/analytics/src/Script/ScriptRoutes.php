<?php

declare(strict_types=1);

namespace Preflow\Analytics\Script;

use Preflow\Core\Routing\RouteMode;
use Preflow\Routing\RouteEntry;
use Preflow\Routing\RoutePattern;

/**
 * The page script's two routes, registered only while analytics and its `script` setting are on:
 * GET /--analytics/script.js (the script) and POST /--analytics/event (its beacon). /--analytics
 * is a non-public path, so neither is ever counted or treated as a page.
 *
 * @since 0.106.0
 */
final class ScriptRoutes
{
    public const string PREFIX = '/--analytics';
    public const string SCRIPT = self::PREFIX . '/script.js';
    public const string EVENT = self::PREFIX . '/event';

    /** @return list<RouteEntry> */
    public static function entries(): array
    {
        $entries = [];
        foreach ([[self::SCRIPT, 'GET', 'script'], [self::EVENT, 'POST', 'event']] as [$pattern, $method, $action]) {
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
