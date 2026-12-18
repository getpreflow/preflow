<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * An optional ability of a store: the country of an address. A store that does not implement it
 * keeps no countries, and the counting then stores none: every reader answers "not known".
 *
 * Country ranges are kept apart from the network ranges: network() never answers with one.
 *
 * @since 0.107.0
 */
interface Countries
{
    /**
     * Replaces the stored country ranges with these, in one go (a failure keeps the old ones).
     * An ordered or nested list is fine: the store sorts it out. Ranges whose code is not two
     * letters, or is ZZ (DB-IP's "no country"), are passed over.
     *
     * @param iterable<array{start_hex: string, end_hex: string, code: string}> $ranges the bounds as 32 hex characters (the 16-byte address, IPv4 as IPv4-mapped IPv6)
     * @return int the ranges stored
     */
    public function replaceCountries(iterable $ranges): int;

    /**
     * The country of an address (32 hex characters, as for replaceCountries()): two capital
     * letters, or null when no range holds it, it is ZZ, or no country list is imported.
     */
    public function country(string $ipHex): ?string;
}
