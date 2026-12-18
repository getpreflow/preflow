<?php

declare(strict_types=1);

namespace Preflow\Analytics\Sources;

/**
 * Where a visit came from, read from what the row stored: its allowlisted query (utm_*, ref) and
 * its referrer (host and path of another site's page). The first that applies wins:
 *
 * 1. utm_source, when not empty: the owner tagged the link, so that is what they want to see;
 * 2. ref, when not empty: the shorter tag many sites and directories add on their own;
 * 3. the referrer's host, named by SourceGroups, unless the referrer is this site (a page of the
 *    site itself says nothing about where the visit came from);
 * 4. "(direct)".
 *
 * The source is never empty. Every value is trimmed and cut to 128 characters, since it comes from
 * a URL anyone can write.
 *
 * @since 0.107.0
 */
final class Sources
{
    /** The longest value kept. */
    private const int MAX = 128;

    public function __construct(private readonly SourceGroups $groups = new SourceGroups())
    {
    }

    /**
     * @param string $query the stored, allowlisted query string
     * @param string|null $referrer host and path as stored
     * @param bool|null $sameSite whether the referrer is this site (null: no referrer or not known)
     * @return array{source: string, utm_medium: ?string, utm_campaign: ?string, utm_content: ?string, utm_term: ?string}
     */
    public function of(string $query, ?string $referrer, ?bool $sameSite): array
    {
        $params = [];
        parse_str($query, $params);

        $source = self::value($params['utm_source'] ?? null) ?? self::value($params['ref'] ?? null);
        if ($source === null && $referrer !== null && $sameSite !== true) {
            $host = strtolower(explode('/', trim($referrer), 2)[0]);
            // The host alone: a stored referrer has no scheme, but could carry a port.
            $host = preg_replace('/:\d+$/', '', $host) ?? $host;
            if ($host !== '') {
                $source = self::value($this->groups->name($host));
            }
        }

        return [
            'source' => $source ?? '(direct)',
            'utm_medium' => self::value($params['utm_medium'] ?? null),
            'utm_campaign' => self::value($params['utm_campaign'] ?? null),
            'utm_content' => self::value($params['utm_content'] ?? null),
            'utm_term' => self::value($params['utm_term'] ?? null),
        ];
    }

    /** The trimmed value cut to MAX characters, or null for nothing, an empty value or an array. */
    private static function value(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : trim(mb_substr($value, 0, self::MAX));
    }
}
