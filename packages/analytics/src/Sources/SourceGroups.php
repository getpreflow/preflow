<?php

declare(strict_types=1);

namespace Preflow\Analytics\Sources;

/**
 * The name a referrer host is counted under, so google.ch, www.google.co.uk and google.com are one
 * source "Google" and not a dozen. The host is lowercased and loses a leading "www."; then the
 * site's groups (config source_groups, exact host) and the shipped ones are looked up, the site's
 * first so it can rename or split a default. A host in no group is its own name.
 *
 * @since 0.107.0
 */
final class SourceGroups
{
    /** Hosts counted as one source, exact host after the "www." drop. */
    public const array DEFAULTS = [
        'bing.com' => 'Bing',
        'duckduckgo.com' => 'DuckDuckGo',
        'ecosia.org' => 'Ecosia',
        'search.yahoo.com' => 'Yahoo',
        'yahoo.com' => 'Yahoo',
        'startpage.com' => 'Startpage',
        'search.brave.com' => 'Brave Search',
        'linkedin.com' => 'LinkedIn',
        'lnkd.in' => 'LinkedIn',
        't.co' => 'X',
        'x.com' => 'X',
        'twitter.com' => 'X',
        'facebook.com' => 'Facebook',
        'm.facebook.com' => 'Facebook',
        'l.facebook.com' => 'Facebook',
        'reddit.com' => 'Reddit',
        'old.reddit.com' => 'Reddit',
        'news.ycombinator.com' => 'Hacker News',
        'github.com' => 'GitHub',
        'youtube.com' => 'YouTube',
        'm.youtube.com' => 'YouTube',
    ];

    /** @var array<string, string> */
    private readonly array $groups;

    /** @param array<string, string> $site config source_groups: host => name */
    public function __construct(array $site = [])
    {
        $groups = self::DEFAULTS;
        // AnalyticsConfig has checked the entries (non-empty host and name); an empty name still adds nothing.
        foreach ($site as $host => $name) {
            if ($name !== '') {
                // (string): a host of digits only became an int key.
                $groups[self::host((string) $host)] = $name;
            }
        }
        $this->groups = $groups;
    }

    public function name(string $host): string
    {
        $host = self::host($host);
        if (isset($this->groups[$host])) {
            return $this->groups[$host];
        }
        // Google has a domain per country (google.ch, google.co.uk): no list could be complete.
        if (preg_match('/^google\.[a-z]{2,3}(?:\.[a-z]{2})?$/', $host) === 1) {
            return 'Google';
        }

        return $host;
    }

    private static function host(string $host): string
    {
        $host = strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
