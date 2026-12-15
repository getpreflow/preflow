<?php

declare(strict_types=1);

namespace Preflow\Analytics\Counting;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Core\Http\Api\ApiConfig;
use Preflow\Core\Http\NonPublicPaths;

/**
 * The paths that are never counted: those of NonPublicPaths (admin, the component endpoint,
 * /--analytics, …), the API prefixes and exclude_paths. A prefix covers whole path segments:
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
        if ($this->nonPublic->matches($path)) {
            return true;
        }
        foreach ([...$this->api->prefixes, ...$this->config->excludePaths] as $prefix) {
            // ' intern/' and 'intern' mean /intern, as a site writes them in its config.
            $prefix = '/' . trim(trim($prefix), '/');
            if ($prefix !== '/' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
                return true;
            }
        }

        return false;
    }
}
