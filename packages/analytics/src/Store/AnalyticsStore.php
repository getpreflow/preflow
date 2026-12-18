<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

use Preflow\Analytics\AgentRow;
use Preflow\Analytics\BotRow;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Hit;
use Preflow\Analytics\PageRow;

/**
 * Where analytics keeps its rows: the raw request rows (kept retention_days for re-scoring), the
 * daily totals (kept until a site deletes them), the per-day salts and the network ranges.
 * SqlAnalyticsStore keeps them on any storage that runs SQL; NullAnalyticsStore keeps nothing
 * (bound while analytics is off). Days are dates (Y-m-d) in the site's analytics timezone.
 *
 * @since 0.98.0
 */
interface AnalyticsStore
{
    /** The classes a request falls into, in the order they are checked. */
    public const array CLASSES = ['visitor', 'ai', 'bot', 'suspected'];

    /** The kinds of answer that are counted. not_found is never a page view. */
    public const array KINDS = ['html', 'markdown', 'llms', 'feed', 'not_found'];

    /** Whether the store's tables exist (`preflow migrate` makes them; a request never does). */
    public function ready(): bool;

    /**
     * The day's salt (32 random bytes), made on the day's first call. When two processes make it
     * at once, both get the one stored first. Deleted when the day is finalised.
     *
     * @throws DayIsFinal when the day is final: its salt never comes back
     */
    public function salt(string $day): string;

    /**
     * Stores the request and updates its day's provisional totals. Returns its visit number: the
     * visitor's previous request that day at most 1800 s earlier continues that visit, otherwise
     * it is the visitor's next visit (1, 2, …).
     *
     * @throws DayIsFinal when the hit's day is final: nothing is stored
     */
    public function record(Hit $hit): int;

    /** @return list<string> the provisional days strictly before $finalBefore, oldest first */
    public function openDays(string $finalBefore): array;

    /** Rebuilds the day's totals from its raw rows, marks it final and deletes its salt. */
    public function finalise(string $day): void;

    /**
     * Deletes the salts of every day before $before, final or not (a salt made for a request that
     * then failed has no day to finalise it). Returns the salts deleted.
     */
    public function forgetSaltsBefore(string $before): int;

    /**
     * Rebuilds the day's totals from its raw rows; a final day stays final. With $reclassify,
     * each raw row is classed again first and its new class is stored on the row. The closure
     * gets the row with the keys of Hit (and id and visit), signals as a list, and returns
     * ['class' => …, 'family' => …, 'agentKind' => …, 'botName' => …, 'signals' => list<string>].
     * Since 0.107.0 it may also return 'derived' => ['source' => …, 'utm_medium' => …,
     * 'utm_campaign' => …, 'utm_content' => …, 'utm_term' => …]: the row's source and campaign
     * worked out again (StoredRowClassifier::values()), which a store that keeps them stores on
     * the row; a store that does not may ignore it. Without the key they stay as they are.
     * Throws when the day has no raw rows left (pruned): its totals then stay as they are.
     *
     * @param (\Closure(array<string, mixed>): array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>, derived?: array{source: string, utm_medium: ?string, utm_campaign: ?string, utm_content: ?string, utm_term: ?string}})|null $reclassify
     */
    public function rebuild(string $day, ?\Closure $reclassify = null): void;

    public function hasRawRows(string $day): bool;

    /** Deletes the raw rows of the days before $before; totals stay. Returns the rows deleted. */
    public function pruneRawRows(string $before): int;

    /**
     * Replaces the ranges imported from $source with $ranges. A range is ['start_hex' => …,
     * 'end_hex' => …, 'asn' => ?int, 'name' => string, 'datacenter' => bool], its bounds the
     * 32 hex characters of the 16-byte address (IPv4 as v4-mapped). Ranges may overlap and repeat:
     * they are stored as disjoint segments, each named by the narrowest range covering it.
     * Returns the segments stored.
     *
     * @param iterable<array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}> $ranges
     */
    public function replaceNetworks(string $source, iterable $ranges): int;

    /**
     * The network of an address (32 hex characters, as for replaceNetworks()): the narrowest
     * range that holds it names it, the ASN comes from the narrowest that has one, and it is a
     * datacenter when any range that holds it is one. Null when no range holds it.
     *
     * @return array{name: string, asn: ?int, datacenter: bool}|null
     */
    public function network(string $ipHex): ?array;

    /**
     * The days of the range (both ends included) that have totals. One call may span up to twice
     * AnalyticsReader::MAX_DAYS: overview() reads a period and its comparison period at once.
     *
     * @return list<DayTotals> oldest first
     */
    public function days(string $from, string $to): array;

    /**
     * The pages most viewed by a class (and one AI family, or all), most views first.
     *
     * @return list<PageRow>
     */
    public function pages(string $from, string $to, string $class, ?string $family, int $limit, int $offset): array;

    /** @return list<AgentRow> the declared AI agents, most requests first */
    public function agents(string $from, string $to): array;

    /** @return list<BotRow> the known bots, most requests first */
    public function bots(string $from, string $to, int $limit): array;

    /** @return list<PageRow> the pages that answered not found to visitors, most first */
    public function notFound(string $from, string $to, int $limit): array;
}
