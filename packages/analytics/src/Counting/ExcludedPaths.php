<?php

declare(strict_types=1);

namespace Preflow\Analytics\Counting;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Core\Http\Api\ApiConfig;
use Preflow\Core\Http\NonPublicPaths;

/**
 * The paths that are never counted: those of NonPublicPaths (admin, the component endpoint,
 * the script's `script_path`, …), the API prefixes and exclude_paths. A prefix covers whole path segments:
 * /intern covers /intern/x, not /internal; it is trimmed and gets its leading slash, so
 * "intern/" means /intern too. AnalyticsObserver asks it for every response, and the page
 * script asks it while the page renders, so both draw the line in the same place.
 *
 * @since 0.106.0
 */
final readonly class ExcludedPaths
{
    public function __construct(
        private AnalyticsConfig $config,
        private NonPublicPaths $nonPublic,
        private ApiConfig $api,
    ) {
    }

    public function matches(string $path): bool
    {
        return $this->nonPublic->matches($path) || self::under($path, [...$this->api->prefixes, ...$this->config->excludePaths]);
    }

    /**
     * Where the app's own events (AnalyticsEvents) are not recorded: exclude_paths and the
     * page script's prefix only (since 0.107.0). Not NonPublicPaths or the API prefixes: forms
     * usually post to the component endpoint (/--component), and a members area or an API
     * handler records what happened there too. Staff stay left out by LeftOut.
     *
     * @param string $scriptPrefix the page script's path prefix, which never records app events
     */
    public function excludesEvents(string $path, string $scriptPrefix): bool
    {
        return self::under($path, [...$this->config->excludePaths, $scriptPrefix]);
    }

    /** @param list<string> $prefixes */
    private static function under(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            // ' intern/' and 'intern' mean /intern, as a site writes them in its config.
            $prefix = '/' . trim(trim($prefix), '/');
            if ($prefix !== '/' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
                return true;
            }
        }

        return false;
    }
}
