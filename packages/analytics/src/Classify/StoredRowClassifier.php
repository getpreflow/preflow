<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

use Preflow\Analytics\Lists\DatacenterNames;
use Preflow\Analytics\Sources\Sources;

/**
 * Classes a stored raw row again with the current lists and rules, from what the row kept of its
 * request (analytics:rescore, and the scoring at finalisation, so a rule changed since the
 * request applies too):
 *
 * - its user agent;
 * - its headers as its stored signals say (hdr:no-lang means Accept-Language was missing,
 *   hdr:no-accept means Accept was; only whether a header was there counts);
 * - its network as stored with the row, since the address is never stored and cannot be looked
 *   up again: the network's name and ASN from the request, a datacenter when the row had a
 *   net:dc: signal or its name matches a datacenter name now.
 *
 * - its referrer, so a spam list newer than the request applies too (ref:spam).
 *
 * Behaviour signals (beh:*) play no part: the classifier never reads them.
 *
 * derived() works out the row's source and campaign again (Sources, from its stored query,
 * referrer and same-site flag), and values() gives both in the shape of rebuild()'s closure, so a
 * rescore fills them on rows recorded before 0.107 and applies a source group changed since.
 *
 * @since 0.106.0
 */
final class StoredRowClassifier
{
    public function __construct(
        private readonly Classifier $classifier,
        private readonly DatacenterNames $datacenters,
        private readonly Sources $sources = new Sources(),
    ) {
    }

    /**
     * The row classed again and its source and campaign worked out again, as rebuild()'s
     * closure returns them.
     *
     * @param array<string, mixed> $row
     * @return array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>, derived: array{source: string, utm_medium: ?string, utm_campaign: ?string, utm_content: ?string, utm_term: ?string}}
     */
    public function values(array $row): array
    {
        return [...$this->classify($row)->toArray(), 'derived' => $this->derived($row)];
    }

    /**
     * The row's source and campaign from what it stored.
     *
     * @param array<string, mixed> $row
     * @return array{source: string, utm_medium: ?string, utm_campaign: ?string, utm_content: ?string, utm_term: ?string}
     */
    public function derived(array $row): array
    {
        return $this->sources->of(
            is_string($row['query'] ?? null) ? $row['query'] : '',
            is_string($row['referrer'] ?? null) ? $row['referrer'] : null,
            is_bool($row['sameSite'] ?? null) ? $row['sameSite'] : null,
        );
    }

    /** @param array<string, mixed> $row a raw row (RawRows::rawRows(), or rebuild()'s closure) */
    public function classify(array $row): Classification
    {
        return $this->classifier->classify(
            (string) ($row['userAgent'] ?? ''),
            self::headers($row['signals'] ?? []),
            $this->network($row),
            is_string($row['referrer'] ?? null) ? $row['referrer'] : null,
        );
    }

    /**
     * The headers a row is classed with, as its signals say (only whether they were there counts).
     *
     * @return array<string, string>
     */
    private static function headers(mixed $signals): array
    {
        $signals = is_array($signals) ? $signals : [];
        $headers = [];
        if (!in_array('hdr:no-lang', $signals, true)) {
            $headers['accept-language'] = '*';
        }
        if (!in_array('hdr:no-accept', $signals, true)) {
            $headers['accept'] = '*/*';
        }

        return $headers;
    }

    /**
     * The row's network as stored: its name and ASN, a datacenter when the row had a net:dc:
     * signal or its name matches a datacenter name now.
     *
     * @param array<string, mixed> $row
     * @return array{name: string, asn: ?int, datacenter: bool}|null
     */
    private function network(array $row): ?array
    {
        $name = $row['network'] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }
        $datacenter = $this->datacenters->matches($name);
        foreach (is_array($row['signals'] ?? null) ? $row['signals'] : [] as $signal) {
            if (is_string($signal) && str_starts_with($signal, 'net:dc:')) {
                $datacenter = true;
            }
        }

        return ['name' => $name, 'asn' => is_int($row['asn'] ?? null) ? $row['asn'] : null, 'datacenter' => $datacenter];
    }
}
