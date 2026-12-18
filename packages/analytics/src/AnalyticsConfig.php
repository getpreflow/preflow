<?php

declare(strict_types=1);

namespace Preflow\Analytics;

use Preflow\Analytics\Behaviour\BehaviourConfig;

/**
 * config/analytics.php over the defaults:
 *
 * - enabled (false): a site turns analytics on; off, nothing is counted and nothing runs.
 * - storage ('analytics'): a storage of config/data.php that runs SQL, or 'analytics' for the
 *   package's own SQLite file, storage/analytics/analytics.sqlite.
 * - retention_days (30): how long raw request rows are kept. Day totals are kept.
 * - exclude_paths ([]): path prefixes that are never counted.
 * - exclude_signed_in (false): leave out everyone signed in, not only staff with analytics.view.
 * - query_allowlist ([]): query parameters kept besides utm_* and ref.
 * - timezone (null): the timezone days are counted in; null takes the app's.
 * - lists_dir ('storage/analytics/lists'): where analytics:lists keeps its downloads, relative
 *   to the app unless absolute.
 * - ai_agents ([]): more AI agent tokens, ['Token' => ['family' => …, 'kind' => 'crawler'|'user']].
 * - datacenter_names ([]): more network names that mark a datacenter.
 * - source_groups ([]): more hosts counted under one source name, ['host' => 'Name'] (exact host
 *   without "www."); merged over the shipped groups such as Google, Bing, LinkedIn (since 0.107.0).
 * - geo (true): look up each visitor's country from the DB-IP country list that analytics:lists
 *   downloads (since 0.107.0). Off, nothing is downloaded or looked up and the country stays empty.
 * - script (false): the optional page script that reports time on page and engagement
 *   (analytics_script() in a layout; since 0.106.0). Off, it prints nothing and has no route.
 * - script_path ('/--p'): the neutral prefix the script and its beacon answer on, `{prefix}/s.js`
 *   and `{prefix}/e` (since 0.107.0). It must match ^/--[a-z0-9][a-z0-9-]*$; only this prefix
 *   answers, and it is a non-public path (never counted).
 * - download_extensions (pdf zip docx xlsx pptx odt ods csv dmg exe pkg mp3 mp4): a click on a
 *   link whose path ends in one of these is a `download` event, when the script is on (since 0.107.0).
 * - behaviour (see BehaviourConfig): thresholds of the behaviour checks that move visitor rows to
 *   suspected: volume, timing, crawl, no_script, swarm, burst. A key set to null is off; false turns all off
 *   (since 0.106.0).
 *
 * @since 0.98.0
 */
final readonly class AnalyticsConfig
{
    public const string DEFAULT_SCRIPT_PATH = '/--p';

    /** @var list<string> */
    public const array DEFAULT_DOWNLOADS = ['pdf', 'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'csv', 'dmg', 'exe', 'pkg', 'mp3', 'mp4'];

    /**
     * @param list<string> $excludePaths
     * @param list<string> $queryAllowlist
     * @param array<string, array{family: string, kind: string}> $aiAgents
     * @param list<string> $datacenterNames
     * @param array<string, string> $sourceGroups
     * @param list<string> $downloadExtensions lower case, without the dot
     */
    public function __construct(
        public bool $enabled = false,
        public string $storage = 'analytics',
        public int $retentionDays = 30,
        public array $excludePaths = [],
        public bool $excludeSignedIn = false,
        public array $queryAllowlist = [],
        public ?string $timezone = null,
        public string $listsDir = 'storage/analytics/lists',
        public array $aiAgents = [],
        public array $datacenterNames = [],
        public bool $script = false,
        public array $sourceGroups = [],
        public BehaviourConfig $behaviour = new BehaviourConfig(),
        public bool $geo = true,
        public string $scriptPath = self::DEFAULT_SCRIPT_PATH,
        public array $downloadExtensions = self::DEFAULT_DOWNLOADS,
    ) {
    }

    /**
     * @param array<string, mixed> $config config/analytics.php
     * @throws \InvalidArgumentException naming the key whose value has the wrong type
     */
    public static function from(array $config, string $basePath): self
    {
        $listsDir = self::string($config, 'lists_dir', 'storage/analytics/lists');
        if (!self::isAbsolute($listsDir)) {
            $listsDir = rtrim($basePath, '/') . '/' . $listsDir;
        }
        $aiAgents = [];
        foreach (self::array($config, 'ai_agents') as $token => $agent) {
            if (!is_string($token) || !is_array($agent) || !is_string($agent['family'] ?? null) || !in_array($agent['kind'] ?? null, ['crawler', 'user'], true)) {
                throw new \InvalidArgumentException("config/analytics.php ai_agents: each entry is 'Token' => ['family' => …, 'kind' => 'crawler' or 'user'].");
            }
            $aiAgents[$token] = ['family' => $agent['family'], 'kind' => $agent['kind']];
        }
        $sourceGroups = [];
        foreach (self::array($config, 'source_groups') as $host => $name) {
            if (!is_string($host) || $host === '' || !is_string($name) || $name === '') {
                throw new \InvalidArgumentException("config/analytics.php source_groups: each entry is 'host' => 'Name'.");
            }
            $sourceGroups[$host] = $name;
        }
        $scriptPath = self::string($config, 'script_path', self::DEFAULT_SCRIPT_PATH);
        if (preg_match('#^/--[a-z0-9][a-z0-9-]*\z#', $scriptPath) !== 1) {
            throw new \InvalidArgumentException('config/analytics.php script_path must look like /--p: "/--", then lower-case letters, digits or dashes.');
        }
        $downloads = [];
        foreach (array_key_exists('download_extensions', $config) ? self::strings($config, 'download_extensions') : self::DEFAULT_DOWNLOADS as $extension) {
            $extension = strtolower(ltrim($extension, '.'));
            if (preg_match('/^[a-z0-9]{1,10}\z/', $extension) !== 1) {
                throw new \InvalidArgumentException('config/analytics.php download_extensions must be file extensions such as "pdf" (letters and digits).');
            }
            $downloads[] = $extension;
        }
        $timezone = $config['timezone'] ?? null;
        if ($timezone !== null && !is_string($timezone)) {
            throw new \InvalidArgumentException('config/analytics.php timezone must be a timezone name or null.');
        }
        $retention = $config['retention_days'] ?? 30;
        if (!is_int($retention) || $retention < 1) {
            throw new \InvalidArgumentException('config/analytics.php retention_days must be a whole number of days, 1 or more.');
        }

        return new self(
            enabled: self::bool($config, 'enabled', false),
            storage: self::string($config, 'storage', 'analytics'),
            retentionDays: $retention,
            excludePaths: self::strings($config, 'exclude_paths'),
            excludeSignedIn: self::bool($config, 'exclude_signed_in', false),
            queryAllowlist: self::strings($config, 'query_allowlist'),
            timezone: $timezone,
            listsDir: $listsDir,
            aiAgents: $aiAgents,
            datacenterNames: self::strings($config, 'datacenter_names'),
            script: self::bool($config, 'script', false),
            sourceGroups: $sourceGroups,
            behaviour: BehaviourConfig::from($config['behaviour'] ?? null),
            geo: self::bool($config, 'geo', true),
            scriptPath: $scriptPath,
            downloadExtensions: array_values(array_unique($downloads)),
        );
    }

    /** An absolute path: /… , C:\… or C:/…, or a UNC path (\\server\share). */
    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\\\') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    }

    /** @param array<string, mixed> $config */
    private static function bool(array $config, string $key, bool $default): bool
    {
        $value = $config[$key] ?? $default;
        if (!is_bool($value)) {
            throw new \InvalidArgumentException("config/analytics.php {$key} must be true or false.");
        }

        return $value;
    }

    /** @param array<string, mixed> $config */
    private static function string(array $config, string $key, string $default): string
    {
        $value = $config[$key] ?? $default;
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException("config/analytics.php {$key} must be a non-empty string.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<mixed>
     */
    private static function array(array $config, string $key): array
    {
        $value = $config[$key] ?? [];
        if (!is_array($value)) {
            throw new \InvalidArgumentException("config/analytics.php {$key} must be an array.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private static function strings(array $config, string $key): array
    {
        $out = [];
        foreach (self::array($config, $key) as $value) {
            if (!is_string($value) || $value === '') {
                throw new \InvalidArgumentException("config/analytics.php {$key} must be a list of non-empty strings.");
            }
            $out[] = $value;
        }

        return $out;
    }
}
