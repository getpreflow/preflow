<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

/**
 * What a store can also tell about the data it holds: whether a panel has anything to show yet.
 * Optional, so AnalyticsStore stays as it was: a reader answers "not available" for a store that
 * does not implement it.
 *
 * @since 0.107.0
 */
interface Availability
{
    /** Whether a country list is imported (a visitor's country can be looked up). */
    public function hasCountryRanges(): bool;

    /** The first day (Y-m-d) a visitor page view carries a country, or null when none does. */
    public function firstCountryDay(): ?string;

    /** The first day (Y-m-d) with a visitor event, or null when there is none. */
    public function firstEventDay(): ?string;
}
