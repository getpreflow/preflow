<?php

declare(strict_types=1);

namespace Preflow\Analytics\Http;

use Preflow\Core\Routing\RouteMode;
use Preflow\Routing\RouteEntry;
use Preflow\Routing\RoutePattern;

/**
 * The stats over REST, GET only, under the site's first API prefix (config/api.php, default
 * /api): {prefix}/analytics/summary, overview (since 0.99.3), timeline, pages, entry-pages, exit-pages, devices, ai, bots, not-found and suspected (since 0.106.0). Each answers what
 * AnalyticsReader answers (AnalyticsController).
 *
 * @since 0.98.0
 */
final class AnalyticsRoutes
{
    /** path below {prefix}/analytics => controller action */
    private const array ROUTES = [
        '/summary' => 'summary',
        '/overview' => 'overview',
        '/timeline' => 'timeline',
        '/pages' => 'pages',
        '/entry-pages' => 'entryPages',
        '/exit-pages' => 'exitPages',
        '/devices' => 'devices',
        '/ai' => 'ai',
        '/bots' => 'bots',
        '/not-found' => 'notFound',
        '/suspected' => 'suspected',
    ];

    /** @return list<RouteEntry> */
    public static function entries(string $prefix): array
    {
        $entries = [];
        foreach (self::ROUTES as $below => $action) {
            $pattern = rtrim($prefix, '/') . '/analytics' . $below;
            $compiled = RoutePattern::compile($pattern);
            $entries[] = new RouteEntry(
                pattern: $pattern,
                handler: AnalyticsController::class . '@' . $action,
                method: 'GET',
                mode: RouteMode::Action,
                paramNames: $compiled['paramNames'],
                regex: $compiled['regex'],
                isCatchAll: $compiled['isCatchAll'],
            );
        }

        return $entries;
    }
}
