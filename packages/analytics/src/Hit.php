<?php

declare(strict_types=1);

namespace Preflow\Analytics;

/**
 * One counted request, as the store keeps it: never the IP, only what was worked out from it
 * while the request ran (the visitor hash, the network's name and ASN).
 *
 * - $day: the date in the site's analytics timezone (Y-m-d); $at: the Unix time of the request.
 * - $path and $query: the path, and the allowlisted query parameters sorted by name ('' for none).
 * - $kind: html, markdown, llms, feed or not_found.
 * - $visitor: the day's visitor hash (32 hex characters).
 * - $class: visitor, ai, bot or suspected; $family and $agentKind (crawler or user) for an AI
 *   agent, $botName for a known bot; $signals: why, as short strings (ai:GPTBot, dd:Googlebot,
 *   ua:empty, hdr:no-lang, net:dc:<name>, …).
 * - $referrer: host and path of another site's page, without the query.
 * - $id: the row's id (32 hex), made before the response so the page can carry it for the beacon;
 *   null lets the store make one. $sameSiteReferrer: whether the referrer is this site (null: no
 *   referrer or not known). $script: whether the page was sent with the script that reports
 *   time on page, so only such a row may take a beacon.
 *
 * @since 0.98.0
 */
final readonly class Hit
{
    /** @param list<string> $signals */
    public function __construct(
        public string $day,
        public int $at,
        public string $host,
        public string $path,
        public string $query,
        public string $kind,
        public string $visitor,
        public string $class,
        public ?string $family,
        public ?string $agentKind,
        public ?string $botName,
        public array $signals,
        public string $userAgent,
        public ?string $referrer,
        public ?string $network,
        public ?int $asn,
        public ?string $browser,
        public ?string $os,
        public ?string $device,
        public ?string $id = null,
        public ?bool $sameSiteReferrer = null,
        public bool $script = false,
    ) {
    }
}
