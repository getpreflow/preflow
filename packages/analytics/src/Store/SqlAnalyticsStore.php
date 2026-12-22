<?php

declare(strict_types=1);

namespace Preflow\Analytics\Store;

use Preflow\Analytics\AgentRow;
use Preflow\Analytics\Behaviour\SignalGroups;
use Preflow\Analytics\BotRow;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Events\EventHit;
use Preflow\Analytics\Events\EventRules;
use Preflow\Analytics\Hit;
use Preflow\Analytics\PageRow;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\SystemClock;
use Preflow\Data\ExclusiveWrites;
use Preflow\Data\QuietQueries;
use Preflow\Data\RunsSql;
use Preflow\Data\Transactions;

/**
 * The analytics store on any storage that runs SQL (the package's own SQLite file by default,
 * or a site's SQLite or MySQL storage). The tables are Schema's; every statement runs on SQLite
 * and MySQL 8 alike.
 *
 * Counting: record() writes the raw row and adds to the day's provisional totals in the same
 * transaction, holding the storage's write lock (ExclusiveWrites, where the storage has it), so
 * two requests of one visitor never both count as the visitor's first. Visitors, visits and page
 * views count the answers that are page views (every kind but not_found); a visitor or visit
 * counts in each class it had a page view in. finalise() and rebuild() compute the same totals
 * from the raw rows, so a rebuilt day equals what was counted on the way.
 *
 * The IP never reaches this class: the visitor arrives hashed, the network as its name and ASN,
 * and network() takes the address as hex, never puts it in a message and looks it up through
 * QuietQueries where the storage has it, so the debug toolbar's query log never holds it.
 *
 * Networks: replaceNetworks() stages a list, then stores it split into disjoint segments
 * (DisjointRanges), so network() reads one row per source and is exact however the list nests
 * or repeats its ranges. An import never holds up counting: the new list is built aside, a
 * batch per statement, and switched in at the end (importRanges(), since 0.107.1).
 *
 * Events (EventStore, since 0.107.0) are raw rows too: an event's day counts as a day with raw
 * rows (hasRawRows(), so a day of events only is finalised from them), pruneRawRows() prunes
 * them, and a rebuild gives each event its visitor-day's class before it counts the totals.
 *
 * @since 0.98.0
 */
final class SqlAnalyticsStore implements AnalyticsStore, VisitStats, RawRows, Beacons, Engagement, Dimensions, Countries, EventStore, Exports, Availability
{
    /** Rows per multi-row INSERT, and per read of a batched walk. */
    private const int BATCH = 200;

    /**
     * Rows per statement of a list import (importRanges()): its inserts, its ordered read and its
     * deletes. Each statement commits on its own, and a commit costs an fsync: with a few
     * thousand statements fewer, the DB-IP lists import in well under half the time. Each
     * statement still takes the write lock only for the moment it runs.
     */
    private const int IMPORT_BATCH = 2000;

    /**
     * The most values one statement binds: SQLite's limit (32766 since SQLite 3.32; MySQL and
     * PostgreSQL take 65535). insertRows() puts no more rows in one INSERT than keep under it.
     */
    private const int MAX_BINDINGS = 32766;

    /** How close two requests of a visitor are to belong to one visit, in seconds. */
    private const int VISIT_GAP = 1800;

    /** The days with stored totals, as a condition on a day column named "day". */
    private const string FINAL_DAY = 'day IN (SELECT day FROM analytics_days WHERE is_final = 1)';

    /**
     * The open days a list read first that are still open, as a condition on the raw rows (alias
     * h). In the same statement as FINAL_DAY, so a day finalised between the two reads counts
     * from its stored totals only, never from both.
     */
    private const string STILL_OPEN = 'h.day NOT IN (SELECT day FROM analytics_days WHERE is_final = 1)';

    /** @var array<string, string> dimension => hit column */
    private const array DIMENSIONS = ['device' => 'device', 'browser' => 'browser', 'os' => 'os'];

    /** The longest source or campaign value a row keeps (Sources cuts to the same). */
    private const int SOURCE = 128;

    /** The longest name analytics_dimension_days keeps (a referrer is cut to it). */
    private const int DIMENSION_NAME = 255;

    /**
     * Rows per read of an export: a table of any size passes through this many at a time. Each
     * read runs the table's whole aggregate again (LIMIT/OFFSET), so a small batch makes a long
     * export slow enough to be cut off after its first line went out; 1000 keeps the reads few.
     */
    private const int EXPORT_BATCH = 1000;

    /** @var array<string, string> export table => the Dimensions name it lists */
    private const array EXPORT_DIMENSIONS = [
        'sources' => 'source', 'referrers' => 'referrer', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign',
        'utm_content' => 'utm_content', 'utm_term' => 'utm_term', 'countries' => 'country',
    ];

    /** @var array<string, string> export table => the devices() dimension it lists */
    private const array EXPORT_DEVICES = ['devices' => 'device', 'browsers' => 'browser', 'os' => 'os'];

    /** The columns reclassify() writes: the class values, and with derived values those too. */
    private const string CLASS_UPDATE = 'class = ?, family = ?, agent_kind = ?, bot_name = ?, signals = ?';

    private const string DERIVED_UPDATE = self::CLASS_UPDATE . ', source = ?, utm_medium = ?, utm_campaign = ?, utm_content = ?, utm_term = ?';

    /**
     * Put before a generation's name (see importRanges()): the source its list is staged under
     * while it is split into disjoint segments. No lookup reads it.
     */
    private const string STAGING = '~';

    /**
     * The country list's name: its generations are named after it, and its rows as 0.107.0
     * stored them carry it as their source. Never listed in network_sources, so network() skips it.
     */
    private const string COUNTRY_SOURCE = 'dbip-country';

    /** The analytics_meta row naming the country generation in use (without it: COUNTRY_SOURCE). */
    private const string COUNTRY_META = 'country_source';

    /**
     * Put before a generation's name: its claim, the analytics_meta row an import writes before
     * the generation's first row and deletes after its last (see importRanges()). The value is
     * the time it was claimed, or "out" for a generation switched out of use.
     */
    private const string CLAIM = '~import:';

    /** A claim's value once its generation was switched out of use: nothing writes its rows any more. */
    private const string SWITCHED_OUT = 'out';

    /** Seconds after which a claim whose import never ended (it died) is dropped with its rows. */
    private const int CLAIM_EXPIRY = 86400;

    /** The country generation in use, as an SQL expression (bind COUNTRY_META, then COUNTRY_SOURCE). */
    private const string COUNTRY_IN_USE = 'COALESCE((SELECT value FROM analytics_meta WHERE name = ?), ?)';

    private const array NETWORK_COLUMNS = ['source', 'seq', 'start_hex', 'end_hex', 'asn', 'name', 'datacenter', 'width_hex'];

    private const array EVENT_ORIGINS = ['app', 'script'];

    private const array EVENT_COLUMNS = ['id', 'day', 'ts', 'page_view_id', 'visitor', 'class', 'signals', 'origin', 'name', 'props'];

    /**
     * Gives each event of a day (bound last) the class of its visitor-day, as EventStore
     * describes: the page view it names, else the visitor's latest page view at or before it,
     * else the earliest after it, else its own. Ties by id, as everywhere else.
     */
    private const string EVENT_CLASS_UPDATE = "UPDATE analytics_events SET class = COALESCE(
            (SELECT h.class FROM analytics_hits h WHERE h.id = analytics_events.page_view_id AND h.day = analytics_events.day),
            (SELECT h.class FROM analytics_hits h WHERE h.day = analytics_events.day AND h.visitor = analytics_events.visitor
                AND h.kind <> 'not_found' AND h.ts <= analytics_events.ts ORDER BY h.ts DESC, h.id DESC LIMIT 1),
            (SELECT h.class FROM analytics_hits h WHERE h.day = analytics_events.day AND h.visitor = analytics_events.visitor
                AND h.kind <> 'not_found' AND h.ts > analytics_events.ts ORDER BY h.ts ASC, h.id ASC LIMIT 1),
            class)
        WHERE day = ?";

    public function __construct(private readonly RunsSql $db)
    {
    }

    /** The storage the store keeps its tables on (Schema::ensure() makes them there). */
    public function db(): RunsSql
    {
        return $this->db;
    }

    public function ready(): bool
    {
        return Schema::version($this->db) >= Schema::VERSION;
    }

    public function salt(string $day): string
    {
        $stored = $this->storedSalt($day);
        if ($stored !== null) {
            return $stored;
        }
        if ($this->isFinal($day)) {
            throw new DayIsFinal($day);
        }
        $bindings = [$day, bin2hex(random_bytes(32))];
        $dialect = $this->db->dialect();
        $sql = $dialect->insertOrUpdateSql('analytics_salts', ['day', 'salt'], 'day', [
            'salt' => $dialect->quoteIdentifier('analytics_salts') . '.' . $dialect->quoteIdentifier('salt'),
        ]);
        if ($sql !== null) {
            // Another process that made it first wins: the update keeps its salt.
            $this->db->execute($sql, $bindings);
        } else {
            try {
                $this->db->execute('INSERT INTO analytics_salts (day, salt) VALUES (?, ?)', $bindings);
            } catch (\PDOException $e) {
                if (!$dialect->isPrimaryKeyViolation($e, 'analytics_salts', 'day')) {
                    throw $e;
                }
            }
        }

        // finalise() may have run between the check and the insert: its salt must not come back.
        if ($this->isFinal($day)) {
            $this->db->execute('DELETE FROM analytics_salts WHERE day = ?', [$day]);

            throw new DayIsFinal($day);
        }

        return $this->storedSalt($day) ?? throw new \RuntimeException("The analytics salt of {$day} could not be stored.");
    }

    public function record(Hit $hit): int
    {
        $this->check($hit);

        return $this->locked(function () use ($hit): int {
            // Under the same lock as finalise(), so a hit never lands on a day being finalised.
            if ($this->isFinal($hit->day)) {
                throw new DayIsFinal($hit->day);
            }
            $pageKey = self::pageKey($hit->host, $hit->path);
            $family = self::cut($hit->family ?? '', ClassColumns::FAMILY);
            $previous = $this->db->rawQuery(
                'SELECT ts, visit_no FROM analytics_hits WHERE day = ? AND visitor = ? AND ts <= ? ORDER BY ts DESC LIMIT 1',
                [$hit->day, $hit->visitor, $hit->at],
            );
            $visit = 1;
            if ($previous !== []) {
                $last = (int) $previous[0]['visit_no'];
                $visit = $hit->at - (int) $previous[0]['ts'] <= self::VISIT_GAP ? $last : $last + 1;
            }
            $pageView = $hit->kind !== 'not_found';
            $newVisitor = $newVisit = $newPageVisitor = $newNotFoundVisitor = false;
            if ($pageView) {
                $newVisitor = !$this->exists('day = ? AND visitor = ? AND class = ? AND kind <> ?', [$hit->day, $hit->visitor, $hit->class, 'not_found']);
                $newVisit = $newVisitor || !$this->exists('day = ? AND visitor = ? AND visit_no = ? AND class = ? AND kind <> ?', [$hit->day, $hit->visitor, $visit, $hit->class, 'not_found']);
                $newPageVisitor = $newVisitor || !$this->exists(
                    "day = ? AND visitor = ? AND page_key = ? AND class = ? AND COALESCE(family, '') = ? AND kind <> ?",
                    [$hit->day, $hit->visitor, $pageKey, $hit->class, $family, 'not_found'],
                );
            } elseif ($hit->class === 'visitor') {
                $newNotFoundVisitor = !$this->exists('day = ? AND visitor = ? AND page_key = ? AND class = ? AND kind = ?', [$hit->day, $hit->visitor, $pageKey, 'visitor', 'not_found']);
            }

            $this->insertRows('analytics_hits', [
                'id', 'day', 'ts', 'host', 'path', 'page_key', 'query_string', 'kind', 'visitor', 'visit_no', 'class', 'family',
                'agent_kind', 'bot_name', 'signals', 'user_agent', 'referrer', 'network', 'asn', 'browser', 'os', 'device',
                'same_site_ref', 'script', 'source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'country',
            ], [[
                $hit->id !== null && self::isHex($hit->id) ? $hit->id : bin2hex(random_bytes(16)), $hit->day, $hit->at, self::cut($hit->host, 255), $hit->path, $pageKey, $hit->query, $hit->kind,
                $hit->visitor, $visit, $hit->class, $hit->family === null ? null : $family, self::cutOrNull($hit->agentKind, ClassColumns::AGENT_KIND),
                self::cutOrNull($hit->botName, ClassColumns::BOT_NAME), json_encode($hit->signals, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                $hit->userAgent, $hit->referrer, self::cutOrNull($hit->network, 255), $hit->asn,
                self::cutOrNull($hit->browser, 64), self::cutOrNull($hit->os, 64), self::cutOrNull($hit->device, 64),
                $hit->sameSiteReferrer === null ? null : (int) $hit->sameSiteReferrer, (int) $hit->script,
                self::cutOrNull($hit->source, self::SOURCE), self::cutOrNull($hit->utmMedium, self::SOURCE), self::cutOrNull($hit->utmCampaign, self::SOURCE),
                self::cutOrNull($hit->utmContent, self::SOURCE), self::cutOrNull($hit->utmTerm, self::SOURCE), self::countryCode($hit->country),
            ]]);

            $notFound = !$pageView && $hit->class === 'visitor' ? 1 : 0;
            $this->add('analytics_days', $hit->day, ['is_final' => 0], ['not_found' => $notFound], idColumn: 'day');
            if ($pageView) {
                $this->add('analytics_day_classes', self::id($hit->day, $hit->class), ['day' => $hit->day, 'class' => $hit->class], [
                    'visitors' => (int) $newVisitor,
                    'visits' => (int) $newVisit,
                    'page_views' => 1,
                ]);
                $this->add('analytics_page_days', self::id($hit->day, $hit->class, $family, $pageKey), [
                    'day' => $hit->day, 'class' => $hit->class, 'family' => $family, 'page_key' => $pageKey,
                    'host' => self::cut($hit->host, 255), 'path' => $hit->path,
                ], ['views' => 1, 'visitors' => (int) $newPageVisitor]);
            } elseif ($hit->class === 'visitor') {
                $this->add('analytics_not_found_days', self::id($hit->day, $pageKey), [
                    'day' => $hit->day, 'page_key' => $pageKey, 'host' => self::cut($hit->host, 255), 'path' => $hit->path,
                ], ['views' => 1, 'visitors' => (int) $newNotFoundVisitor]);
            }
            if ($hit->class === 'ai') {
                $agentKind = self::cut($hit->agentKind ?? '', ClassColumns::AGENT_KIND);
                $this->add('analytics_agent_days', self::id($hit->day, $family, $agentKind, $hit->kind), [
                    'day' => $hit->day, 'family' => $family, 'agent_kind' => $agentKind, 'kind' => $hit->kind,
                ], ['requests' => 1]);
            } elseif ($hit->class === 'bot') {
                $name = self::cut($hit->botName ?? '', ClassColumns::BOT_NAME);
                $this->add('analytics_bot_days', self::id($hit->day, $name), ['day' => $hit->day, 'name' => $name], ['requests' => 1]);
            }

            return $visit;
        });
    }

    public function openDays(string $finalBefore): array
    {
        $rows = $this->db->rawQuery('SELECT day FROM analytics_days WHERE is_final = 0 AND day < ? ORDER BY day', [$finalBefore]);

        return array_values(array_map(static fn (array $row): string => (string) $row['day'], $rows));
    }

    public function finalise(string $day): void
    {
        $this->locked(function () use ($day): void {
            if ($this->hasRawRows($day)) {
                $this->rebuildTotals($day, true);
            } else {
                $this->db->execute('UPDATE analytics_days SET is_final = 1 WHERE day = ?', [$day]);
            }
            $this->db->execute('DELETE FROM analytics_salts WHERE day = ?', [$day]);
        });
    }

    public function forgetSaltsBefore(string $before): int
    {
        return $this->db->execute('DELETE FROM analytics_salts WHERE day < ?', [$before]);
    }

    public function rebuild(string $day, ?\Closure $reclassify = null): void
    {
        if (!$this->hasRawRows($day)) {
            throw new \RuntimeException("Analytics day {$day} has no raw rows left to rebuild from; its totals stay as they are.");
        }
        if ($reclassify !== null) {
            $this->reclassify($day, $reclassify);
        }
        $this->locked(function () use ($day): void {
            $final = $this->db->rawQuery('SELECT is_final FROM analytics_days WHERE day = ?', [$day]);
            $this->rebuildTotals($day, $final !== [] && (int) $final[0]['is_final'] === 1);
        });
    }

    public function hasRawRows(string $day): bool
    {
        return $this->exists('day = ?', [$day])
            || $this->db->rawQuery('SELECT 1 AS hit FROM analytics_events WHERE day = ? LIMIT 1', [$day]) !== [];
    }

    public function pruneRawRows(string $before): int
    {
        return $this->db->execute('DELETE FROM analytics_hits WHERE day < ?', [$before])
            + $this->db->execute('DELETE FROM analytics_events WHERE day < ?', [$before]);
    }

    public function recordEvent(EventHit $event): bool
    {
        if (!in_array($event->class, self::CLASSES, true)) {
            throw new \InvalidArgumentException("Unknown analytics class \"{$event->class}\".");
        }
        if (!in_array($event->origin, self::EVENT_ORIGINS, true)) {
            throw new \InvalidArgumentException("Unknown analytics event origin \"{$event->origin}\".");
        }
        if (!self::isHex($event->visitor)) {
            throw new \InvalidArgumentException('An analytics visitor is a hash of 32 hex characters.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $event->day) !== 1) {
            throw new \InvalidArgumentException("An analytics day is a date (Y-m-d), not \"{$event->day}\".");
        }
        $reason = EventRules::check($event->name, $event->properties, $event->origin === 'script');
        if ($reason !== null) {
            throw new \InvalidArgumentException("An analytics event was refused: {$reason}.");
        }

        return $this->locked(function () use ($event): bool {
            // Under the same lock as finalise(), so an event never lands on a day being finalised.
            if ($this->isFinal($event->day)) {
                return false;
            }
            $this->insertEvent($event);

            return true;
        });
    }

    public function scriptEvent(string $pageViewId, string $name, array $properties, int $cap): bool
    {
        if (!self::isHex($pageViewId) || $cap < 1 || EventRules::check($name, $properties, true) !== null) {
            return false;
        }
        /** @var array<string, string> $properties EventRules allowed them */
        return $this->locked(function () use ($pageViewId, $name, $properties, $cap): bool {
            $page = $this->db->rawQuery(
                'SELECT day, visitor, class, signals FROM analytics_hits WHERE id = ? AND script = 1 '
                . 'AND day NOT IN (SELECT day FROM analytics_days WHERE is_final = 1)',
                [$pageViewId],
            );
            if ($page === []) {
                return false;
            }
            $sent = $this->db->rawQuery("SELECT COUNT(*) AS n FROM analytics_events WHERE page_view_id = ? AND origin = 'script'", [$pageViewId]);
            if ((int) ($sent[0]['n'] ?? 0) >= $cap) {
                return false;
            }
            $signals = json_decode((string) $page[0]['signals'], true);
            $this->insertEvent(new EventHit(
                day: (string) $page[0]['day'],
                at: Contexts::clock()->now()->getTimestamp(),
                visitor: (string) $page[0]['visitor'],
                class: (string) $page[0]['class'],
                signals: is_array($signals) ? array_values(array_map('strval', $signals)) : [],
                origin: 'script',
                name: $name,
                properties: $properties,
                pageViewId: $pageViewId,
            ));

            return true;
        });
    }

    public function events(string $from, string $to, int $limit, int $offset): array
    {
        $union = "SELECT name, count AS n, visitors FROM analytics_event_days WHERE property = '' AND day >= ? AND day <= ? AND " . self::FINAL_DAY;
        $bindings = [$from, $to];
        $open = $this->openDaysOf($from, $to);
        if ($open !== []) {
            $named = $this->exact('h.name');
            $union .= " UNION ALL SELECT {$named} AS name, COUNT(*) AS n, COUNT(DISTINCT h.visitor) AS visitors FROM analytics_events h
                 WHERE h.day IN (" . self::marks($open) . ') AND ' . self::STILL_OPEN . " AND h.class = 'visitor'
                 GROUP BY h.day, {$named}";
            $bindings = [...$bindings, ...$open];
        }
        $name = $this->exact('u.name');
        $rows = $this->db->rawQuery(
            "SELECT {$name} AS name, SUM(u.n) AS total, SUM(u.visitors) AS total_visitors FROM ({$union}) u GROUP BY {$name}
             ORDER BY total DESC, {$name} ASC LIMIT " . max(0, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings,
        );

        return array_values(array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'count' => (int) $r['total'], 'visitors' => (int) $r['total_visitors']], $rows));
    }

    public function eventProperties(string $from, string $to, string $name, int $limit, int $offset): array
    {
        // One list of open days decides for each day where it is read from: the open ones from
        // the raw events, every other from its stored totals. A day finalised meanwhile still has
        // its raw events (they are pruned only after retention_days), so no day counts twice.
        $open = $this->openDaysOf($from, $to);
        $totals = [];
        if ($open !== []) {
            $totals = self::propertyTotals($this->eventRows(
                'h.day IN (' . self::marks($open) . ") AND h.class = 'visitor' AND " . $this->exact('h.name') . ' = ?',
                [...$open, $name],
            ));
        }
        $final = "SELECT property, value, count AS n, visitors FROM analytics_event_days
                  WHERE {$this->exact('name')} = ? AND property <> '' AND day >= ? AND day <= ?";
        $bindings = [$name, $from, $to];
        if ($open !== []) {
            $final .= ' AND day NOT IN (' . self::marks($open) . ')';
            $bindings = [...$bindings, ...$open];
        }
        foreach ($this->db->rawQuery($final, $bindings) as $row) {
            $key = $name . "\0" . $row['property'] . "\0" . $row['value'];
            $totals[$key] ??= ['name' => $name, 'property' => (string) $row['property'], 'value' => (string) $row['value'], 'count' => 0, 'visitors' => 0];
            $totals[$key]['count'] += (int) $row['n'];
            $totals[$key]['visitors'] += (int) $row['visitors'];
        }
        $rows = array_values(array_map(
            static fn (array $t): array => ['property' => $t['property'], 'value' => $t['value'], 'count' => $t['count'], 'visitors' => $t['visitors']],
            $totals,
        ));
        // strcmp, not <=>: '10' and '9' compare as text, as the database sorts names.
        usort($rows, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcmp($a['property'], $b['property']) ?: strcmp($a['value'], $b['value']));

        return array_slice($rows, max(0, $offset), max(0, $limit));
    }

    /** Inserts an event and makes sure its day has a row, so the day is listed open and finalised. Runs inside locked(). */
    private function insertEvent(EventHit $event): void
    {
        $this->add('analytics_days', $event->day, ['is_final' => 0], ['not_found' => 0], idColumn: 'day');
        $this->insertRows('analytics_events', self::EVENT_COLUMNS, [[
            $event->id !== null && self::isHex($event->id) ? $event->id : bin2hex(random_bytes(16)),
            $event->day,
            $event->at,
            $event->pageViewId !== null && self::isHex($event->pageViewId) ? $event->pageViewId : null,
            $event->visitor,
            $event->class,
            json_encode($event->signals, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $event->origin,
            $event->name,
            json_encode((object) $event->properties, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]]);
    }

    /**
     * The events $where picks (an alias h) with their day, name, visitor and properties, read in
     * batches by id so a busy day never sits in memory at once.
     *
     * @param list<mixed> $bindings
     * @return \Generator<int, array{day: string, name: string, visitor: string, properties: array<string, string>}>
     */
    private function eventRows(string $where, array $bindings): \Generator
    {
        $after = '';
        do {
            $rows = $this->db->rawQuery(
                "SELECT h.id, h.day, h.name, h.visitor, h.props FROM analytics_events h WHERE {$where} AND h.id > ? ORDER BY h.id LIMIT " . self::BATCH,
                [...$bindings, $after],
            );
            foreach ($rows as $row) {
                $after = (string) $row['id'];
                $properties = json_decode((string) $row['props'], true);
                yield [
                    'day' => (string) $row['day'],
                    'name' => (string) $row['name'],
                    'visitor' => (string) $row['visitor'],
                    'properties' => is_array($properties) ? $properties : [],
                ];
            }
        } while (count($rows) === self::BATCH);
    }

    /**
     * Per name, property and value: the events and their visitors (distinct per day, added
     * across days), keyed by the three joined with NUL.
     *
     * @param iterable<array{day: string, name: string, visitor: string, properties: array<string, string>}> $events
     * @return array<string, array{name: string, property: string, value: string, count: int, visitors: int}>
     */
    private static function propertyTotals(iterable $events): array
    {
        $totals = [];
        $seen = [];
        foreach ($events as $event) {
            foreach ($event['properties'] as $property => $value) {
                $key = $event['name'] . "\0" . $property . "\0" . $value;
                $totals[$key] ??= ['name' => $event['name'], 'property' => (string) $property, 'value' => (string) $value, 'count' => 0, 'visitors' => 0];
                $totals[$key]['count']++;
                if (!isset($seen[$key][$event['day']][$event['visitor']])) {
                    $seen[$key][$event['day']][$event['visitor']] = true;
                    $totals[$key]['visitors']++;
                }
            }
        }

        return $totals;
    }

    public function replaceNetworks(string $source, iterable $ranges): int
    {
        if ($source === '' || strlen($source) > 24) {
            throw new \InvalidArgumentException('A network source is named in 1 to 24 characters.');
        }
        if ($source === self::COUNTRY_SOURCE) {
            throw new \InvalidArgumentException('The source "' . self::COUNTRY_SOURCE . '" holds the country ranges (replaceCountries()).');
        }
        if (str_contains($source, '#') || str_starts_with($source, self::STAGING)) {
            // The store names a list's generations "<source>#<n>" and stages them under "~…".
            throw new \InvalidArgumentException('A network source is named without "#" and does not start with "' . self::STAGING . '": the store keeps its imports under such names.');
        }

        return $this->importRanges($source, $ranges, true);
    }

    public function replaceCountries(iterable $ranges): int
    {
        $named = static function () use ($ranges): \Generator {
            foreach ($ranges as $range) {
                $code = self::countryCode($range['code']);
                if ($code !== null && $code !== 'ZZ') {
                    yield ['start_hex' => $range['start_hex'], 'end_hex' => $range['end_hex'], 'asn' => null, 'name' => $code, 'datacenter' => false];
                }
            }
        };

        return $this->importRanges(self::COUNTRY_SOURCE, $named(), false);
    }

    public function country(string $ipHex): ?string
    {
        $ip = strtolower($ipHex);
        if (!self::isHex($ip)) {
            throw new \InvalidArgumentException('country() takes an address as 32 hex characters.');
        }
        // As network(): the address must never reach a query log. One statement reads the
        // generation in use and its range, so a switch never leaves it between two lists.
        $lookup = fn (): array => $this->db->rawQuery(
            'SELECT end_hex, name FROM analytics_networks WHERE source = ' . self::COUNTRY_IN_USE . ' AND start_hex <= ? ORDER BY start_hex DESC LIMIT 1',
            [self::COUNTRY_META, self::COUNTRY_SOURCE, $ip],
        );
        $rows = $this->db instanceof QuietQueries ? $this->db->quietly($lookup) : $lookup();
        if ($rows === [] || strcmp((string) $rows[0]['end_hex'], $ip) < 0) {
            return null;
        }

        return self::countryCode((string) $rows[0]['name']);
    }

    /**
     * Imports $ranges as list $list without holding up counting: the new list is built aside and
     * switched in at the end, every statement on its own (no transaction lasts longer than one
     * statement of IMPORT_BATCH rows), so other connections write between any two batches.
     *
     * Each import writes a new generation of the list, source "<list>#<n>": the ranges as given
     * are staged under "~<list>#<n>", read back in order and stored split into disjoint segments
     * under "<list>#<n>". Lookups read only the generation in use (network_sources, or the
     * country_source meta row), so until the switch they answer from the old list, after it
     * from the new one. The switch is one short transaction that writes those meta rows; the
     * old generation is deleted after it, a batch at a time.
     *
     * Every generation that is not in use but may have rows has a claim (CLAIM). An import
     * claims its generation first, under the lock counting takes, with the next number after
     * every generation of the list in use or claimed, then deletes the rows of the older claimed
     * ones: a generation switched out, one an import that died left (an import that throws
     * leaves its rows too, as a crash would), and one an import still running builds. The
     * running one has been overtaken: it never switches in. Only an import whose generation is
     * still the newest of its list at the switch switches it in; an overtaken one deletes its
     * rows and claim and throws. A network list emptied by an import keeps that import's claim
     * (switched out), so its number is never lost while no generation of the list is in use. So with two imports of a list at once, the one started last
     * wins, and a lookup answers from the old list or the newest one, whole. A claim stays until
     * its rows are gone and, for one whose import may still run, CLAIM_EXPIRY has passed (on the
     * system clock). An import that throws deletes its own rows and claim before it rethrows; one
     * that dies (a killed process) leaves them to the next import of the list.
     *
     * A list stored by 0.107.0 under its plain name is the generation in use until its first
     * re-import, which deletes it like any other.
     *
     * $listed: a network list that network() reads (the country list is not).
     *
     * @param iterable<array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}> $ranges
     */
    private function importRanges(string $list, iterable $ranges, bool $listed): int
    {
        // 1. Claimed: the next generation number of the list.
        $generation = $this->locked(function () use ($list, $listed): string {
            $numbers = array_map(
                static fn (string $source): int => self::generationNumber($list, $source),
                [(string) $this->generationInUse($list, $listed), ...array_map(strval(...), array_keys($this->claims($list)))],
            );
            $generation = $list . '#' . (max($numbers) + 1);
            $this->setMeta(self::CLAIM . $generation, (string) self::systemTime());

            return $generation;
        });
        $number = self::generationNumber($list, $generation);
        $staging = self::STAGING . $generation;

        // 2. The older generations not in use (and their staging rows) deleted.
        $inUse = $this->generationInUse($list, $listed);
        foreach ($this->claims($list) as $claimed => $value) {
            $claimed = (string) $claimed;
            if ($claimed === $inUse || self::generationNumber($list, $claimed) >= $number) {
                continue;
            }
            $this->deleteSource(self::STAGING . $claimed);
            $this->deleteSource($claimed);
            if ($value === self::SWITCHED_OUT || (int) $value < self::systemTime() - self::CLAIM_EXPIRY) {
                $this->db->execute('DELETE FROM analytics_meta WHERE name = ?', [self::CLAIM . $claimed]);
            }
        }

        // 3. and 4. On a failure (a broken download, a bad range) this import takes its own rows
        // and claim away before it rethrows; one that dies leaves them to the next import.
        try {
            // 3. The list as given, under the staging source.
            $batch = [];
            $seq = 0;
            foreach ($ranges as $range) {
                $start = strtolower($range['start_hex']);
                $end = strtolower($range['end_hex']);
                if (!self::isHex($start) || !self::isHex($end) || strcmp($start, $end) > 0) {
                    throw new \InvalidArgumentException("Network range {$seq} of {$list}: start_hex and end_hex are 32 hex characters, start first.");
                }
                $batch[] = [$staging, $seq++, $start, $end, $range['asn'], self::cut($range['name'], 255), $range['datacenter'] ? 1 : 0, DisjointRanges::width($start, $end)];
                if (count($batch) === self::IMPORT_BATCH) {
                    $this->insertRows('analytics_networks', self::NETWORK_COLUMNS, $batch, self::IMPORT_BATCH);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $this->insertRows('analytics_networks', self::NETWORK_COLUMNS, $batch, self::IMPORT_BATCH);
            }
            // 4. Read back in order and stored as disjoint segments, so a lookup reads one row.
            $count = 0;
            $batch = [];
            foreach (DisjointRanges::split($this->stagedInOrder($staging)) as $segment) {
                $batch[] = [$generation, $count++, $segment['start_hex'], $segment['end_hex'], $segment['asn'], $segment['name'], $segment['datacenter'] ? 1 : 0, $segment['width_hex']];
                if (count($batch) === self::IMPORT_BATCH) {
                    $this->insertRows('analytics_networks', self::NETWORK_COLUMNS, $batch, self::IMPORT_BATCH);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $this->insertRows('analytics_networks', self::NETWORK_COLUMNS, $batch, self::IMPORT_BATCH);
            }
            $this->deleteSource($staging);
        } catch (\Throwable $e) {
            $this->dropGeneration($generation);

            throw $e;
        }

        // 5. The switch: the meta rows only, under the lock counting takes (so two imports never
        // write network_sources over each other), and only while this generation is the newest.
        $switchedOut = $this->locked(function () use ($listed, $list, $generation, $number, $count): string|false|null {
            $inUse = $this->generationInUse($list, $listed);
            foreach ([(string) $inUse, ...array_map(strval(...), array_keys($this->claims($list)))] as $source) {
                if (self::generationNumber($list, $source) > $number) {
                    return false;
                }
            }
            if ($listed) {
                $sources = array_values(array_filter($this->sources(), static fn (string $source): bool => !self::isGeneration($list, $source)));
                if ($count > 0) {
                    $sources[] = $generation;
                    sort($sources);
                }
                $this->setMeta('network_sources', json_encode($sources, JSON_THROW_ON_ERROR));
            } else {
                $this->setMeta(self::COUNTRY_META, $generation);
            }
            if ($listed && $count === 0) {
                // An emptied network list is in use nowhere: its claim stays (as switched out)
                // so its number does too, and an older import still under way is overtaken.
                $this->setMeta(self::CLAIM . $generation, self::SWITCHED_OUT);
            } else {
                $this->db->execute('DELETE FROM analytics_meta WHERE name = ?', [self::CLAIM . $generation]);
            }
            if ($inUse !== null) {
                $this->setMeta(self::CLAIM . $inUse, self::SWITCHED_OUT);
            }

            return $inUse;
        });
        if ($switchedOut === false) {
            $this->dropGeneration($generation);

            throw new \RuntimeException("A newer import of the list {$list} started while this one ran; the newer one replaces the list.");
        }

        // 6. The old generation, out of use now, deleted a batch at a time.
        if ($switchedOut !== null) {
            $this->deleteSource($switchedOut);
            $this->db->execute('DELETE FROM analytics_meta WHERE name = ?', [self::CLAIM . $switchedOut]);
        }

        return $count;
    }

    /**
     * The time a claim is stamped and aged with: the system's, not the render context's, so a
     * context whose clock is set elsewhere (a preview, a test) never takes a running import's
     * claim for expired. Claims are compared between processes, so they need the real time.
     */
    private static function systemTime(): int
    {
        return (new SystemClock())->now()->getTimestamp();
    }

    /** The generation of list $list in use, or null (a network list not imported, or emptied). */
    private function generationInUse(string $list, bool $listed): ?string
    {
        return $listed ? $this->networkGeneration($list) : $this->countryGeneration();
    }

    /**
     * The claimed generations of list $list (the meta table holds a few rows).
     *
     * @return array<array-key, string> generation => claim value (an all-digit name is an int key)
     */
    private function claims(string $list): array
    {
        $claims = [];
        foreach ($this->db->rawQuery('SELECT name, value FROM analytics_meta WHERE name LIKE ?', [self::CLAIM . '%']) as $row) {
            $name = (string) $row['name'];
            $generation = substr($name, strlen(self::CLAIM));
            if (str_starts_with($name, self::CLAIM) && self::isGeneration($list, $generation)) {
                $claims[$generation] = (string) $row['value'];
            }
        }

        return $claims;
    }

    /** The generation of network list $list in use (as network_sources names it), or null. */
    private function networkGeneration(string $list): ?string
    {
        foreach ($this->sources() as $source) {
            if (self::isGeneration($list, $source)) {
                return $source;
            }
        }

        return null;
    }

    /** The country generation in use: the meta row's, else the plain name 0.107.0 stored the list under. */
    private function countryGeneration(): string
    {
        return $this->meta(self::COUNTRY_META) ?? self::COUNTRY_SOURCE;
    }

    /** Whether $source is a generation of list $list: "<list>#<n>", or the plain name 0.107.0 used. */
    private static function isGeneration(string $list, string $source): bool
    {
        return $source === $list || self::generationNumber($list, $source) > 0;
    }

    /** n of the generation "<list>#<n>"; 0 for the plain name, null or another list's source. */
    private static function generationNumber(string $list, ?string $source): int
    {
        if ($source === null || !str_starts_with($source, $list . '#')) {
            return 0;
        }
        $n = substr($source, strlen($list) + 1);

        return ctype_digit($n) && $n[0] !== '0' ? (int) $n : 0;
    }

    /**
     * Deletes the rows of $source a batch of seq numbers at a time (each statement its own
     * transaction): by seq ranges on the primary key (source, seq), which SQLite and MySQL both
     * run without DELETE … LIMIT.
     */
    private function deleteSource(string $source): void
    {
        $rows = $this->db->rawQuery('SELECT MIN(seq) AS low, MAX(seq) AS high FROM analytics_networks WHERE source = ?', [$source]);
        if (!isset($rows[0]['low'], $rows[0]['high'])) {
            return;
        }
        $high = (int) $rows[0]['high'];
        for ($from = (int) $rows[0]['low']; $from <= $high; $from += self::IMPORT_BATCH) {
            $this->db->execute('DELETE FROM analytics_networks WHERE source = ? AND seq >= ? AND seq < ?', [$source, $from, $from + self::IMPORT_BATCH]);
        }
    }

    /**
     * Deletes generation $generation's staging rows and rows, then its claim, but the claim only
     * when both deletes went through (else the next import finds the rows by it). A failure here
     * is not the one that matters: the caller rethrows its own.
     */
    private function dropGeneration(string $generation): void
    {
        try {
            $this->deleteSource(self::STAGING . $generation);
            $this->deleteSource($generation);
            $this->db->execute('DELETE FROM analytics_meta WHERE name = ?', [self::CLAIM . $generation]);
        } catch (\Throwable) {
        }
    }

    private function meta(string $name): ?string
    {
        $rows = $this->db->rawQuery('SELECT value FROM analytics_meta WHERE name = ?', [$name]);

        return $rows === [] ? null : (string) $rows[0]['value'];
    }

    private function setMeta(string $name, string $value): void
    {
        $this->add('analytics_meta', $name, [], ['value' => $value], replace: true, idColumn: 'name');
    }

    /**
     * The staged ranges ordered by start, read a batch at a time.
     *
     * @return \Generator<int, array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}>
     */
    private function stagedInOrder(string $staging): \Generator
    {
        $start = '';
        $seq = -1;
        do {
            $rows = $this->db->rawQuery(
                'SELECT seq, start_hex, end_hex, asn, name, datacenter FROM analytics_networks
                 WHERE source = ? AND (start_hex > ? OR (start_hex = ? AND seq > ?)) ORDER BY start_hex, seq LIMIT ' . self::IMPORT_BATCH,
                [$staging, $start, $start, $seq],
            );
            foreach ($rows as $row) {
                $start = (string) $row['start_hex'];
                $seq = (int) $row['seq'];
                yield [
                    'start_hex' => $start,
                    'end_hex' => (string) $row['end_hex'],
                    'asn' => $row['asn'] === null ? null : (int) $row['asn'],
                    'name' => (string) $row['name'],
                    'datacenter' => (int) $row['datacenter'] === 1,
                ];
            }
        } while (count($rows) === self::IMPORT_BATCH);
    }

    public function network(string $ipHex): ?array
    {
        $ip = strtolower($ipHex);
        if (!self::isHex($ip)) {
            throw new \InvalidArgumentException('network() takes an address as 32 hex characters.');
        }
        // The address must never reach a query log (the debug toolbar): look it up quietly.
        //
        // The generations in use (network_sources) and their ranges are read in one transaction,
        // and the answer relies on that being a snapshot read: on InnoDB (REPEATABLE READ, the
        // default) every read sees the snapshot of the first; on SQLite the transaction holds one
        // SHARED lock (rollback journal: no writer commits meanwhile) or one WAL snapshot. So a
        // list switched in meanwhile, and the old generation deleted after the switch, are seen
        // whole or not at all. A driver at READ COMMITTED would read each statement's own
        // committed state: a lookup that read network_sources just before a switch could then
        // read the old generation while it is being deleted and miss a range (one lookup answers
        // null or a wider network; nothing is stored wrong beyond that one request).
        $read = function () use ($ip): array {
            $holding = [];
            foreach ($this->sources() as $source) {
                $rows = $this->db->rawQuery(
                    'SELECT start_hex, end_hex, asn, name, datacenter, width_hex FROM analytics_networks WHERE source = ? AND start_hex <= ? ORDER BY start_hex DESC LIMIT 1',
                    [$source, $ip],
                );
                if ($rows !== [] && strcmp((string) $rows[0]['end_hex'], $ip) >= 0) {
                    $holding[] = $rows[0];
                }
            }

            return $holding;
        };
        $db = $this->db;
        $lookup = $db instanceof Transactions ? static fn (): array => $db->transaction($read) : $read;
        $holding = $db instanceof QuietQueries ? $db->quietly($lookup) : $lookup();
        if ($holding === []) {
            return null;
        }
        // Sources are disjoint each; across sources the narrowest original range names it.
        usort($holding, static fn (array $a, array $b): int => strcmp((string) $a['width_hex'], (string) $b['width_hex']));
        $asn = null;
        $datacenter = false;
        foreach ($holding as $row) {
            $asn ??= $row['asn'] === null ? null : (int) $row['asn'];
            $datacenter = $datacenter || (int) $row['datacenter'] === 1;
        }

        return ['name' => (string) $holding[0]['name'], 'asn' => $asn, 'datacenter' => $datacenter];
    }

    public function days(string $from, string $to): array
    {
        $byDay = [];
        foreach ($this->db->rawQuery('SELECT day, class, visitors, visits, page_views FROM analytics_day_classes WHERE day >= ? AND day <= ?', [$from, $to]) as $row) {
            $byDay[(string) $row['day']][(string) $row['class']] = $row;
        }
        $zero = array_fill_keys(self::CLASSES, 0);
        $days = [];
        foreach ($this->db->rawQuery('SELECT day, is_final, not_found FROM analytics_days WHERE day >= ? AND day <= ? ORDER BY day', [$from, $to]) as $row) {
            $day = (string) $row['day'];
            $visitors = $visits = $pageViews = $zero;
            foreach ($byDay[$day] ?? [] as $class => $counts) {
                $visitors[$class] = (int) $counts['visitors'];
                $visits[$class] = (int) $counts['visits'];
                $pageViews[$class] = (int) $counts['page_views'];
            }
            $days[] = new DayTotals($day, (int) $row['is_final'] === 1, $visitors, $visits, $pageViews, (int) $row['not_found']);
        }

        return $days;
    }

    public function pages(string $from, string $to, string $class, ?string $family, int $limit, int $offset): array
    {
        $where = 'day >= ? AND day <= ? AND class = ?';
        $bindings = [$from, $to, $class];
        if ($family !== null) {
            $where .= ' AND ' . $this->exact('family') . ' = ?'; // 'Agent' is not 'agent', on MySQL too
            $bindings[] = $family;
        }

        return $this->pageRows('analytics_page_days', $where, $bindings, $limit, $offset);
    }

    public function agents(string $from, string $to): array
    {
        $agents = [];
        [$family, $agentKind] = [$this->exact('family'), $this->exact('agent_kind')];
        $rows = $this->db->rawQuery(
            "SELECT {$family} AS family, {$agentKind} AS agent_kind, kind, SUM(requests) AS total FROM analytics_agent_days
             WHERE day >= ? AND day <= ? GROUP BY {$family}, {$agentKind}, kind",
            [$from, $to],
        );
        foreach ($rows as $row) {
            $key = $row['family'] . "\n" . $row['agent_kind'];
            $agents[$key] ??= ['family' => (string) $row['family'], 'kind' => (string) $row['agent_kind'], 'requests' => 0, 'by_kind' => ['html' => 0, 'markdown' => 0, 'llms' => 0, 'feed' => 0, 'other' => 0]];
            $kind = in_array($row['kind'], ['html', 'markdown', 'llms', 'feed'], true) ? (string) $row['kind'] : 'other';
            $agents[$key]['requests'] += (int) $row['total'];
            $agents[$key]['by_kind'][$kind] += (int) $row['total'];
        }
        usort($agents, static fn (array $a, array $b): int => [$b['requests'], $a['family'], $a['kind']] <=> [$a['requests'], $b['family'], $b['kind']]);

        return array_map(static fn (array $a): AgentRow => new AgentRow($a['family'], $a['kind'], $a['requests'], $a['by_kind']), $agents);
    }

    public function bots(string $from, string $to, int $limit): array
    {
        $name = $this->exact('name');
        $rows = $this->db->rawQuery(
            "SELECT {$name} AS name, SUM(requests) AS total FROM analytics_bot_days WHERE day >= ? AND day <= ?
             GROUP BY {$name} ORDER BY total DESC, {$name} ASC LIMIT " . max(0, $limit),
            [$from, $to],
        );

        return array_values(array_map(static fn (array $row): BotRow => new BotRow((string) $row['name'], (int) $row['total']), $rows));
    }

    public function notFound(string $from, string $to, int $limit): array
    {
        return $this->pageRows('analytics_not_found_days', 'day >= ? AND day <= ?', [$from, $to], $limit, 0);
    }

    /**
     * @param list<mixed> $bindings
     * @return list<PageRow>
     */
    private function pageRows(string $table, string $where, array $bindings, int $limit, int $offset): array
    {
        $rows = $this->db->rawQuery(
            "SELECT page_key, MAX(host) AS page_host, MAX(path) AS page_path, SUM(views) AS total_views, SUM(visitors) AS total_visitors
             FROM {$table} WHERE {$where} GROUP BY page_key
             ORDER BY total_views DESC, {$this->exact('MAX(path)')} ASC, page_key ASC LIMIT " . max(0, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings,
        );

        return array_values(array_map(static fn (array $row): PageRow => new PageRow((string) $row['page_host'], (string) $row['page_path'], (int) $row['total_views'], (int) $row['total_visitors']), $rows));
    }

    public function visitPages(string $from, string $to, string $role, int $limit, int $offset): array
    {
        $union = 'SELECT page_key, host, path, visits FROM analytics_visit_page_days WHERE role = ? AND day >= ? AND day <= ? AND ' . self::FINAL_DAY;
        $bindings = [$role, $from, $to];
        $open = $this->openDaysOf($from, $to);
        if ($open !== []) {
            $union .= ' UNION ALL ' . $this->visitPagesSql('h.day IN (' . self::marks($open) . ') AND ' . self::STILL_OPEN, $role);
            $bindings = [...$bindings, ...$open];
        }
        $rows = $this->db->rawQuery(
            "SELECT page_key, MAX(host) AS page_host, MAX(path) AS page_path, SUM(visits) AS total
             FROM ({$union}) u GROUP BY page_key
             ORDER BY total DESC, {$this->exact('MAX(path)')} ASC, page_key ASC LIMIT " . max(0, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings,
        );

        return array_values(array_map(static fn (array $r): array => ['host' => (string) $r['page_host'], 'path' => (string) $r['page_path'], 'visits' => (int) $r['total']], $rows));
    }

    public function devices(string $from, string $to, string $dimension, int $limit): array
    {
        if (!array_key_exists($dimension, self::DIMENSIONS)) {
            throw new \InvalidArgumentException("Unknown analytics dimension \"{$dimension}\".");
        }
        $column = self::DIMENSIONS[$dimension];
        $union = 'SELECT name, visitors FROM analytics_device_days WHERE dimension = ? AND day >= ? AND day <= ? AND ' . self::FINAL_DAY;
        $bindings = [$dimension, $from, $to];
        $open = $this->openDaysOf($from, $to);
        if ($open !== []) {
            $named = $this->exact("COALESCE(NULLIF(h.{$column}, ''), 'unknown')");
            $union .= " UNION ALL SELECT {$named} AS name, COUNT(DISTINCT h.visitor) AS visitors FROM analytics_hits h
                 WHERE h.day IN (" . self::marks($open) . ') AND ' . self::STILL_OPEN . " AND h.class = 'visitor' AND h.kind <> 'not_found'
                 GROUP BY {$named}, h.day";
            $bindings = [...$bindings, ...$open];
        }
        $name = $this->exact('u.name');
        $rows = $this->db->rawQuery(
            "SELECT {$name} AS name, SUM(u.visitors) AS total FROM ({$union}) u GROUP BY {$name}
             ORDER BY total DESC, {$name} ASC LIMIT " . max(0, $limit),
            $bindings,
        );

        return array_values(array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'visitors' => (int) $r['total']], $rows));
    }

    public function dimension(string $from, string $to, string $dimension, int $limit, int $offset): array
    {
        if (!in_array($dimension, self::NAMES, true)) {
            throw new \InvalidArgumentException("Unknown analytics dimension \"{$dimension}\".");
        }
        $union = 'SELECT name, visitors, visits FROM analytics_dimension_days WHERE dimension = ? AND day >= ? AND day <= ? AND ' . self::FINAL_DAY;
        $bindings = [$dimension, $from, $to];
        $open = $this->openDaysOf($from, $to);
        if ($dimension === 'country') {
            // As finalisation: a day from before countries were looked up has no country totals.
            $open = $this->daysWithCountries($open);
        }
        if ($open !== []) {
            $union .= ' UNION ALL ' . $this->dimensionSql('h.day IN (' . self::marks($open) . ') AND ' . self::STILL_OPEN, $dimension);
            $bindings = [...$bindings, ...$open];
        }
        $name = $this->exact('u.name');
        $rows = $this->db->rawQuery(
            "SELECT {$name} AS name, SUM(u.visitors) AS total_visitors, SUM(u.visits) AS total_visits FROM ({$union}) u GROUP BY {$name}
             ORDER BY total_visits DESC, {$name} ASC LIMIT " . max(0, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings,
        );

        return array_values(array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'visitors' => (int) $r['total_visitors'], 'visits' => (int) $r['total_visits']], $rows));
    }

    /**
     * Per day and name of $dimension, the visitors and visits of the visitor-class page views
     * $where picks (an alias h), as Dimensions describes. One window pass numbers each visit's
     * rows (as visitPagesSql()); the visit's first row names it. country takes the visitor-day's
     * first row instead (FIRST_VALUE over the day), so all of a visitor-day's visits count under
     * one country. Rows without a value for a campaign or referrer are left out.
     */
    private function dimensionSql(string $where, string $dimension): string
    {
        $value = match ($dimension) {
            'source' => "COALESCE(h.source, '(not recorded)')",
            // Only another site's page: a same-site referrer (stored before it was dropped) is no referrer.
            'referrer' => "CASE WHEN h.same_site_ref = 1 THEN NULL ELSE SUBSTR(NULLIF(h.referrer, ''), 1, " . self::DIMENSION_NAME . ') END',
            'country' => "COALESCE(FIRST_VALUE(h.country) OVER (PARTITION BY h.day, h.visitor ORDER BY h.ts, h.id), 'unknown')",
            default => "NULLIF(h.{$dimension}, '')",
        };
        $name = $this->exact('v.name');

        return "SELECT {$name} AS name, COUNT(DISTINCT v.visitor) AS visitors, COUNT(*) AS visits
                FROM (SELECT h.day, h.visitor, {$value} AS name,
                             ROW_NUMBER() OVER (PARTITION BY h.day, h.visitor, h.visit_no ORDER BY h.ts, h.id) AS n
                      FROM analytics_hits h
                      WHERE {$where} AND h.class = 'visitor' AND h.kind <> 'not_found') v
                WHERE v.n = 1 AND v.name IS NOT NULL
                GROUP BY v.day, {$name}";
    }

    public function exportRows(string $table, string $from, string $to): \Generator
    {
        if (!isset(Exports::COLUMNS[$table])) {
            throw new \InvalidArgumentException(sprintf('table must be one of %s; "%s" is not.', implode(', ', array_keys(Exports::COLUMNS)), $table));
        }
        if ($table === 'days') {
            // At most one row per day and class, a period being at most a year or so.
            foreach ($this->days($from, $to) as $day) {
                foreach (self::CLASSES as $class) {
                    yield ['day' => $day->day, 'class' => $class, 'visitors' => $day->visitors[$class] ?? 0, 'visits' => $day->visits[$class] ?? 0, 'page_views' => $day->pageViews[$class] ?? 0, 'provisional' => $day->final ? 0 : 1];
                }
            }
        } elseif ($table === 'pages') {
            yield from $this->exportPaged(fn (int $limit, int $offset): array => array_map(
                static fn (PageRow $r): array => ['host' => $r->host, 'path' => $r->path, 'views' => $r->views, 'visitors' => $r->visitors],
                $this->pages($from, $to, 'visitor', null, $limit, $offset),
            ));
        } elseif ($table === 'entry_pages' || $table === 'exit_pages') {
            yield from $this->exportPaged(fn (int $limit, int $offset): array => $this->visitPages($from, $to, $table === 'entry_pages' ? 'entry' : 'exit', $limit, $offset));
        } elseif (isset(self::EXPORT_DIMENSIONS[$table])) {
            yield from $this->exportPaged(fn (int $limit, int $offset): array => $this->dimension($from, $to, self::EXPORT_DIMENSIONS[$table], $limit, $offset));
        } elseif (isset(self::EXPORT_DEVICES[$table])) {
            // The distinct names of one client dimension (browsers, systems): a short list, read at once.
            yield from $this->devices($from, $to, self::EXPORT_DEVICES[$table], PHP_INT_MAX);
        } elseif ($table === 'events') {
            yield from $this->exportPaged(fn (int $limit, int $offset): array => $this->events($from, $to, $limit, $offset));
        } elseif ($table === 'event_properties') {
            // Per event name, each name's property values in property, value order, read in batches.
            foreach ($this->exportPaged(fn (int $limit, int $offset): array => $this->events($from, $to, $limit, $offset)) as $event) {
                foreach ($this->exportEventProperties($from, $to, $event['name']) as $row) {
                    yield ['name' => $event['name'], 'property' => $row['property'], 'value' => $row['value'], 'count' => $row['count'], 'visitors' => $row['visitors']];
                }
            }
        } elseif ($table === 'ai') {
            foreach ($this->agents($from, $to) as $agent) {
                yield ['family' => $agent->family, 'kind' => $agent->kind, 'requests' => $agent->requests];
            }
        } else {
            foreach ($this->bots($from, $to, PHP_INT_MAX) as $bot) {
                yield ['name' => $bot->name, 'requests' => $bot->requests];
            }
        }
    }

    /**
     * One event name's property values over the period, ordered by property then value (byte
     * order), for the export: the final days are added up per property and value in SQL and read
     * in batches, the open days (raw events, a day or two) are added up in a small map and merged
     * in as the batches pass, so no list as long as the distinct values is ever held.
     *
     * @return \Generator<int, array{property: string, value: string, count: int, visitors: int}>
     */
    private function exportEventProperties(string $from, string $to, string $name): \Generator
    {
        $open = $this->openDaysOf($from, $to);
        $pending = [];
        if ($open !== []) {
            foreach (self::propertyTotals($this->eventRows(
                'h.day IN (' . self::marks($open) . ") AND h.class = 'visitor' AND " . $this->exact('h.name') . ' = ?',
                [...$open, $name],
            )) as $total) {
                $pending[] = ['property' => $total['property'], 'value' => $total['value'], 'count' => $total['count'], 'visitors' => $total['visitors']];
            }
            usort($pending, static fn (array $a, array $b): int => strcmp($a['property'], $b['property']) ?: strcmp($a['value'], $b['value']));
        }
        [$property, $value] = [$this->exact('property'), $this->exact('value')];
        $where = "{$this->exact('name')} = ? AND property <> '' AND day >= ? AND day <= ?";
        $bindings = [$name, $from, $to];
        if ($open !== []) {
            $where .= ' AND day NOT IN (' . self::marks($open) . ')';
            $bindings = [...$bindings, ...$open];
        }
        for ($offset = 0;; $offset += self::EXPORT_BATCH) {
            $rows = $this->db->rawQuery(
                "SELECT property, value, SUM(count) AS n, SUM(visitors) AS v FROM analytics_event_days WHERE {$where}
                 GROUP BY property, value ORDER BY {$property} ASC, {$value} ASC LIMIT " . self::EXPORT_BATCH . ' OFFSET ' . $offset,
                $bindings,
            );
            foreach ($rows as $row) {
                $current = ['property' => (string) $row['property'], 'value' => (string) $row['value'], 'count' => (int) $row['n'], 'visitors' => (int) $row['v']];
                while ($pending !== [] && ($order = strcmp($pending[0]['property'], $current['property']) ?: strcmp($pending[0]['value'], $current['value'])) <= 0) {
                    $next = array_shift($pending);
                    if ($order === 0) {
                        $current['count'] += $next['count'];
                        $current['visitors'] += $next['visitors'];
                        break;
                    }
                    yield $next;
                }
                yield $current;
            }
            if (count($rows) < self::EXPORT_BATCH) {
                break;
            }
        }
        yield from $pending;
    }

    /**
     * Every row of a list a batch at a time: $page(limit, offset) answers a batch in the list's
     * stable order (ties broken by name), and a short batch ends it.
     *
     * @template T of array<string, mixed>
     * @param \Closure(int, int): list<T> $page
     * @return \Generator<int, T>
     */
    private function exportPaged(\Closure $page): \Generator
    {
        for ($offset = 0;; $offset += self::EXPORT_BATCH) {
            $rows = $page(self::EXPORT_BATCH, $offset);
            yield from $rows;
            if (count($rows) < self::EXPORT_BATCH) {
                return;
            }
        }
    }

    public function hasCountryRanges(): bool
    {
        return $this->db->rawQuery('SELECT 1 AS found FROM analytics_networks WHERE source = ' . self::COUNTRY_IN_USE . ' LIMIT 1', [self::COUNTRY_META, self::COUNTRY_SOURCE]) !== [];
    }

    public function firstCountryDay(): ?string
    {
        // Final days keep their country totals; the open days are read from the raw rows (none is final there).
        return self::earliest(
            $this->db->rawQuery("SELECT MIN(day) AS d FROM analytics_dimension_days WHERE dimension = 'country' AND name <> 'unknown'"),
            $this->db->rawQuery("SELECT MIN(day) AS d FROM analytics_hits WHERE country IS NOT NULL AND country <> '' AND class = 'visitor' AND kind <> 'not_found' AND day IN (SELECT day FROM analytics_days WHERE is_final = 0)"),
        );
    }

    public function firstEventDay(): ?string
    {
        return self::earliest(
            $this->db->rawQuery('SELECT MIN(day) AS d FROM analytics_event_days'),
            $this->db->rawQuery("SELECT MIN(day) AS d FROM analytics_events WHERE class = 'visitor' AND day IN (SELECT day FROM analytics_days WHERE is_final = 0)"),
        );
    }

    /** @param array<int, array<string, mixed>> ...$results each one row with the day "d" or null */
    private static function earliest(array ...$results): ?string
    {
        $days = [];
        foreach ($results as $rows) {
            if (isset($rows[0]['d']) && $rows[0]['d'] !== '') {
                $days[] = (string) $rows[0]['d'];
            }
        }

        return $days === [] ? null : min($days);
    }

    public function engagement(string $from, string $to): array
    {
        $final = $this->db->rawQuery(
            'SELECT COALESCE(SUM(measured_visits), 0) AS measured_visits, COALESCE(SUM(bounces), 0) AS bounces, COALESCE(SUM(duration_ms), 0) AS duration_ms
             FROM analytics_days WHERE is_final = 1 AND day >= ? AND day <= ?',
            [$from, $to],
        )[0] ?? [];
        $total = [(int) ($final['measured_visits'] ?? 0), (int) ($final['bounces'] ?? 0), (int) ($final['duration_ms'] ?? 0)];
        $open = $this->openDaysOf($from, $to);
        if ($open !== []) {
            $raw = $this->db->rawQuery($this->engagementSql('h.day IN (' . self::marks($open) . ') AND ' . self::STILL_OPEN), $open)[0] ?? [];
            $total[0] += (int) ($raw['measured_visits'] ?? 0);
            $total[1] += (int) ($raw['bounces'] ?? 0);
            $total[2] += (int) ($raw['duration_ms'] ?? 0);
        }

        return ['measured_visits' => $total[0], 'bounces' => $total[1], 'duration_ms' => $total[2]];
    }

    public function signalGroups(string $from, string $to): array
    {
        $totals = array_map(static fn (): int => 0, SignalGroups::GROUPS);
        foreach ($this->db->rawQuery(
            'SELECT grp, SUM(page_views) AS n FROM analytics_signal_days WHERE day >= ? AND day <= ? AND ' . self::FINAL_DAY . ' GROUP BY grp',
            [$from, $to],
        ) as $row) {
            if (array_key_exists((string) $row['grp'], $totals)) {
                $totals[(string) $row['grp']] += (int) $row['n'];
            }
        }
        $open = $this->openDaysOf($from, $to);
        if ($open !== []) {
            $raw = $this->db->rawQuery($this->signalGroupsSql('h.day IN (' . self::marks($open) . ') AND ' . self::STILL_OPEN), [...$this->signalPatterns(), ...$open])[0] ?? [];
            foreach (array_keys(SignalGroups::GROUPS) as $i => $group) {
                $totals[$group] += (int) ($raw['g' . $i] ?? 0);
            }
        }

        return $totals;
    }

    /**
     * Per visit of the visitor-class rows $where picks (an alias h), one row: a visit is measured
     * when one of its rows has a beacon and has at least one page view; its time is the sum of its
     * rows' left_ms; it bounced when its one page view was not engaged with. One grouped pass, so
     * a final day's totals and an open day's raw rows are the same arithmetic.
     */
    private function engagementSql(string $where): string
    {
        return "SELECT COUNT(*) AS measured_visits, COALESCE(SUM(v.bounced), 0) AS bounces, COALESCE(SUM(v.duration), 0) AS duration_ms
                FROM (SELECT CASE WHEN SUM(CASE WHEN h.kind <> 'not_found' THEN 1 ELSE 0 END) = 1
                                   AND SUM(CASE WHEN h.kind <> 'not_found' AND h.engaged = 0 THEN 1 ELSE 0 END) = 1 THEN 1 ELSE 0 END AS bounced,
                             SUM(COALESCE(h.left_ms, 0)) AS duration
                      FROM analytics_hits h
                      WHERE {$where} AND h.class = 'visitor'
                      GROUP BY h.day, h.visitor, h.visit_no
                      HAVING SUM(CASE WHEN h.kind <> 'not_found' THEN 1 ELSE 0 END) >= 1
                         AND SUM(CASE WHEN h.left_ms IS NOT NULL THEN 1 ELSE 0 END) >= 1) v";
    }

    /**
     * The LIKE patterns of SignalGroups::GROUPS, in order, for signalGroupsSql().
     *
     * @return list<string>
     */
    private function signalPatterns(): array
    {
        return array_values(array_map(static fn (string $fragment): string => '%' . $fragment . '%', SignalGroups::GROUPS));
    }

    /**
     * One row of page views (g0, g1, … in the order of GROUPS) of the suspected rows $where picks
     * (an alias h); a row counts in every group it has. The patterns bind first.
     */
    private function signalGroupsSql(string $where): string
    {
        $columns = [];
        foreach (array_keys(array_values(SignalGroups::GROUPS)) as $i) {
            $columns[] = "COALESCE(SUM(CASE WHEN h.signals LIKE ? THEN 1 ELSE 0 END), 0) AS g{$i}";
        }

        return 'SELECT ' . implode(', ', $columns) . " FROM analytics_hits h WHERE {$where} AND h.class = 'suspected' AND h.kind <> 'not_found'";
    }

    /**
     * The days of the range without stored totals. Every recorded hit writes its day's
     * analytics_days row, so a day with raw rows and no such row does not occur; reading the open
     * days first lets the raw query use the day index for those few days instead of walking
     * every retained row of the range.
     *
     * @return list<string>
     */
    private function openDaysOf(string $from, string $to): array
    {
        $rows = $this->db->rawQuery('SELECT day FROM analytics_days WHERE is_final = 0 AND day >= ? AND day <= ? ORDER BY day', [$from, $to]);

        return array_values(array_map(static fn (array $row): string => (string) $row['day'], $rows));
    }

    /**
     * The days of $days on which at least one row carries a country. A day without any was
     * recorded before 0.107 or without the country file: its visitors are not "unknown", there
     * is simply no country for that day, so the country dimension leaves it out.
     *
     * @param list<string> $days
     * @return list<string>
     */
    private function daysWithCountries(array $days): array
    {
        $found = [];
        foreach ($days as $day) {
            // One indexed probe per day (the open days are a day or two): stops at the first row with a country.
            if ($this->db->rawQuery("SELECT 1 AS found FROM analytics_hits WHERE day = ? AND country IS NOT NULL AND country <> '' LIMIT 1", [$day]) !== []) {
                $found[] = $day;
            }
        }

        return $found;
    }

    /** @param list<string> $values */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * Visits per entry or exit page of the visitor-class rows $where picks (an alias h): the page
     * of each visit's first (or last) page view, the earliest or latest ts, ties by id. One window
     * pass numbers each visit's rows, so no row runs a subquery of its own.
     */
    private function visitPagesSql(string $where, string $role): string
    {
        $order = $role === 'exit' ? 'DESC' : 'ASC';

        return "SELECT v.page_key AS page_key, MAX(v.host) AS host, MAX(v.path) AS path, COUNT(*) AS visits
                FROM (SELECT h.page_key, h.host, h.path,
                             ROW_NUMBER() OVER (PARTITION BY h.day, h.visitor, h.visit_no ORDER BY h.ts {$order}, h.id {$order}) AS n
                      FROM analytics_hits h
                      WHERE {$where} AND h.class = 'visitor' AND h.kind <> 'not_found') v
                WHERE v.n = 1
                GROUP BY v.page_key";
    }

    /** Recomputes the day's totals from its raw rows. Runs inside locked(). */
    private function rebuildTotals(string $day, bool $final): void
    {
        foreach (['analytics_visit_page_days', 'analytics_device_days', 'analytics_dimension_days', 'analytics_event_days', 'analytics_day_classes', 'analytics_page_days', 'analytics_not_found_days', 'analytics_agent_days', 'analytics_bot_days', 'analytics_signal_days', 'analytics_days'] as $table) {
            $this->db->execute("DELETE FROM {$table} WHERE day = ?", [$day]);
        }

        $classes = [];
        $visits = $this->db->rawQuery(
            "SELECT class, COUNT(*) AS visits, COUNT(DISTINCT visitor) AS visitors
             FROM (SELECT class, visitor, visit_no FROM analytics_hits WHERE day = ? AND kind <> 'not_found' GROUP BY class, visitor, visit_no) v
             GROUP BY class",
            [$day],
        );
        foreach ($visits as $row) {
            $classes[(string) $row['class']] = ['visitors' => (int) $row['visitors'], 'visits' => (int) $row['visits'], 'page_views' => 0];
        }
        foreach ($this->db->rawQuery("SELECT class, COUNT(*) AS n FROM analytics_hits WHERE day = ? AND kind <> 'not_found' GROUP BY class", [$day]) as $row) {
            $classes[(string) $row['class']]['page_views'] = (int) $row['n'];
        }
        $this->insertRows('analytics_day_classes', ['id', 'day', 'class', 'visitors', 'visits', 'page_views'], array_map(
            static fn (string $class, array $c): array => [self::id($day, $class), $day, $class, $c['visitors'] ?? 0, $c['visits'] ?? 0, $c['page_views']],
            array_keys($classes),
            $classes,
        ));

        // Names group by their exact characters, as record() keys them (MySQL's collation would merge 'Bot' and 'bot').
        $family = $this->exact("COALESCE(family, '')");
        $pages = $this->db->rawQuery(
            "SELECT class, {$family} AS fam, page_key, MAX(host) AS page_host, MAX(path) AS page_path, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors
             FROM analytics_hits WHERE day = ? AND kind <> 'not_found' GROUP BY class, {$family}, page_key",
            [$day],
        );
        $this->insertRows('analytics_page_days', ['id', 'day', 'class', 'family', 'page_key', 'host', 'path', 'views', 'visitors'], array_map(
            static fn (array $r): array => [self::id($day, (string) $r['class'], (string) $r['fam'], (string) $r['page_key']), $day, $r['class'], $r['fam'], $r['page_key'], $r['page_host'], $r['page_path'], (int) $r['views'], (int) $r['visitors']],
            $pages,
        ));

        $notFound = $this->db->rawQuery(
            "SELECT page_key, MAX(host) AS page_host, MAX(path) AS page_path, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors
             FROM analytics_hits WHERE day = ? AND kind = 'not_found' AND class = 'visitor' GROUP BY page_key",
            [$day],
        );
        $this->insertRows('analytics_not_found_days', ['id', 'day', 'page_key', 'host', 'path', 'views', 'visitors'], array_map(
            static fn (array $r): array => [self::id($day, (string) $r['page_key']), $day, $r['page_key'], $r['page_host'], $r['page_path'], (int) $r['views'], (int) $r['visitors']],
            $notFound,
        ));

        $agents = $this->db->rawQuery(
            "SELECT {$family} AS fam, {$this->exact("COALESCE(agent_kind, '')")} AS ak, kind, COUNT(*) AS n
             FROM analytics_hits WHERE day = ? AND class = 'ai' GROUP BY {$family}, {$this->exact("COALESCE(agent_kind, '')")}, kind",
            [$day],
        );
        $this->insertRows('analytics_agent_days', ['id', 'day', 'family', 'agent_kind', 'kind', 'requests'], array_map(
            static fn (array $r): array => [self::id($day, (string) $r['fam'], (string) $r['ak'], (string) $r['kind']), $day, $r['fam'], $r['ak'], $r['kind'], (int) $r['n']],
            $agents,
        ));

        $bots = $this->db->rawQuery(
            "SELECT {$this->exact("COALESCE(bot_name, '')")} AS bot, COUNT(*) AS n FROM analytics_hits WHERE day = ? AND class = 'bot' GROUP BY {$this->exact("COALESCE(bot_name, '')")}",
            [$day],
        );
        $this->insertRows('analytics_bot_days', ['id', 'day', 'name', 'requests'], array_map(
            static fn (array $r): array => [self::id($day, (string) $r['bot']), $day, $r['bot'], (int) $r['n']],
            $bots,
        ));

        foreach (['entry', 'exit'] as $role) {
            $this->insertRows('analytics_visit_page_days', ['id', 'day', 'role', 'page_key', 'host', 'path', 'visits'], array_map(
                static fn (array $r): array => [self::id($day, $role, (string) $r['page_key']), $day, $role, $r['page_key'], $r['host'], $r['path'], (int) $r['visits']],
                $this->db->rawQuery($this->visitPagesSql('h.day = ?', $role), [$day]),
            ));
        }
        foreach (self::DIMENSIONS as $dimension => $column) {
            $this->insertRows('analytics_device_days', ['id', 'day', 'dimension', 'name', 'visitors'], array_map(
                static fn (array $r): array => [self::id($day, $dimension, (string) $r['name']), $day, $dimension, $r['name'], (int) $r['visitors']],
                $this->db->rawQuery(
                    "SELECT {$this->exact("COALESCE(NULLIF({$column}, ''), 'unknown')")} AS name, COUNT(DISTINCT visitor) AS visitors FROM analytics_hits
                     WHERE day = ? AND class = 'visitor' AND kind <> 'not_found' GROUP BY {$this->exact("COALESCE(NULLIF({$column}, ''), 'unknown')")}",
                    [$day],
                ),
            ));
        }

        foreach (self::NAMES as $dimension) {
            if ($dimension === 'country' && $this->daysWithCountries([$day]) === []) {
                // A day from before countries were looked up (or without the country file): not
                // one row carries a country, so it gets no country totals rather than all "unknown".
                continue;
            }
            $this->insertRows('analytics_dimension_days', ['id', 'day', 'dimension', 'name', 'visitors', 'visits'], array_map(
                static fn (array $r): array => [self::id($day, $dimension, (string) $r['name']), $day, $dimension, $r['name'], (int) $r['visitors'], (int) $r['visits']],
                $this->db->rawQuery($this->dimensionSql('h.day = ?', $dimension), [$day]),
            ));
        }

        $groups = array_keys(SignalGroups::GROUPS);
        $counts = $this->db->rawQuery($this->signalGroupsSql('h.day = ?'), [...$this->signalPatterns(), $day])[0] ?? [];
        $this->insertRows('analytics_signal_days', ['id', 'day', 'grp', 'page_views'], array_values(array_filter(array_map(
            static fn (int $i, string $group): array => [self::id($day, $group), $day, $group, (int) ($counts['g' . $i] ?? 0)],
            array_keys($groups),
            $groups,
        ), static fn (array $row): bool => $row[3] > 0)));

        // Events first take the class of their visitor-day (the hits' classes are final by now), then count.
        $this->db->execute(self::EVENT_CLASS_UPDATE, [$day]);
        $named = $this->exact('name');
        $eventDays = array_map(
            static fn (array $r): array => [self::id($day, (string) $r['name'], '', ''), $day, (string) $r['name'], '', '', (int) $r['n'], (int) $r['visitors']],
            $this->db->rawQuery(
                "SELECT {$named} AS name, COUNT(*) AS n, COUNT(DISTINCT visitor) AS visitors FROM analytics_events
                 WHERE day = ? AND class = 'visitor' GROUP BY {$named}",
                [$day],
            ),
        );
        foreach (self::propertyTotals($this->eventRows("h.day = ? AND h.class = 'visitor'", [$day])) as $t) {
            $eventDays[] = [self::id($day, $t['name'], $t['property'], $t['value']), $day, $t['name'], $t['property'], $t['value'], $t['count'], $t['visitors']];
        }
        $this->insertRows('analytics_event_days', ['id', 'day', 'name', 'property', 'value', 'count', 'visitors'], $eventDays);

        $engagement = $this->db->rawQuery($this->engagementSql('h.day = ?'), [$day])[0] ?? [];
        $this->insertRows('analytics_days', ['day', 'is_final', 'not_found', 'measured_visits', 'bounces', 'duration_ms'], [[
            $day, $final ? 1 : 0, array_sum(array_map(static fn (array $r): int => (int) $r['views'], $notFound)),
            (int) ($engagement['measured_visits'] ?? 0), (int) ($engagement['bounces'] ?? 0), (int) ($engagement['duration_ms'] ?? 0),
        ]]);
    }

    public function rawRows(string $day): \Generator
    {
        $visitor = '';
        $ts = -1;
        $id = '';
        do {
            // Keyset on (visitor, ts, id): each batch starts after the last row of the one before.
            $rows = $this->db->rawQuery(
                'SELECT h.*, EXISTS (SELECT 1 FROM analytics_events e WHERE e.page_view_id = h.id AND e.origin = \'script\') AS script_event '
                . 'FROM analytics_hits h WHERE h.day = ? AND (h.visitor > ? OR (h.visitor = ? AND (h.ts > ? OR (h.ts = ? AND h.id > ?)))) '
                . 'ORDER BY h.visitor, h.ts, h.id LIMIT ' . self::BATCH,
                [$day, $visitor, $visitor, $ts, $ts, $id],
            );
            foreach ($rows as $row) {
                $visitor = (string) $row['visitor'];
                $ts = (int) $row['ts'];
                $id = (string) $row['id'];

                yield self::rawRow($row);
            }
        } while (count($rows) === self::BATCH);
    }

    public function beacon(string $id, int $leftMs, bool $engaged): bool
    {
        if (!self::isHex($id)) {
            return false;
        }

        return $this->locked(fn (): bool => $this->db->execute(
            'UPDATE analytics_hits SET left_ms = ?, engaged = ? WHERE id = ? AND script = 1 AND left_ms IS NULL '
            . 'AND day NOT IN (SELECT day FROM analytics_days WHERE is_final = 1)',
            [max(0, min($leftMs, 2147483647)), (int) $engaged, $id],
        ) > 0);
    }

    /** Classes the day's raw rows again, a batch at a time, and stores what changed. */
    private function reclassify(string $day, \Closure $reclassify): void
    {
        $after = '';
        do {
            $rows = $this->db->rawQuery('SELECT * FROM analytics_hits WHERE day = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH, [$day, $after]);
            $changes = [];
            foreach ($rows as $row) {
                $after = (string) $row['id'];
                $raw = self::rawRow($row);
                $new = $reclassify($raw);
                if (!is_array($new) || !in_array($new['class'] ?? null, self::CLASSES, true)) {
                    throw new \UnexpectedValueException("The reclassifier returned no known class for a row of {$day}.");
                }
                $signals = json_encode(array_values((array) ($new['signals'] ?? [])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $values = [
                    (string) $new['class'],
                    self::cutOrNull(isset($new['family']) ? (string) $new['family'] : null, ClassColumns::FAMILY),
                    self::cutOrNull(isset($new['agentKind']) ? (string) $new['agentKind'] : null, ClassColumns::AGENT_KIND),
                    self::cutOrNull(isset($new['botName']) ? (string) $new['botName'] : null, ClassColumns::BOT_NAME),
                    $signals,
                ];
                $stored = [$row['class'], $row['family'], $row['agent_kind'], $row['bot_name'], $row['signals']];
                $columns = self::CLASS_UPDATE;
                if (array_key_exists('derived', $new)) {
                    $values = [...$values, ...self::derived($new['derived'], $day)];
                    $stored = [...$stored, $row['source'], $row['utm_medium'], $row['utm_campaign'], $row['utm_content'], $row['utm_term']];
                    $columns = self::DERIVED_UPDATE;
                }
                if ($values !== $stored) {
                    $changes[] = [$columns, [...$values, $after]];
                }
            }
            if ($changes !== []) {
                $this->locked(function () use ($changes): void {
                    foreach ($changes as [$columns, $bindings]) {
                        $this->db->execute("UPDATE analytics_hits SET {$columns} WHERE id = ?", $bindings);
                    }
                });
            }
        } while (count($rows) === self::BATCH);
    }

    /**
     * The derived values a reclassifier returned, as the row stores them.
     *
     * @return list<?string> source, utm_medium, utm_campaign, utm_content, utm_term
     */
    private static function derived(mixed $derived, string $day): array
    {
        if (!is_array($derived) || !is_string($derived['source'] ?? null) || $derived['source'] === '') {
            throw new \UnexpectedValueException("The reclassifier returned derived values without a source for a row of {$day}.");
        }
        $values = [self::cut($derived['source'], self::SOURCE)];
        foreach (['utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $key) {
            $value = $derived[$key] ?? null;
            $values[] = is_string($value) && $value !== '' ? self::cut($value, self::SOURCE) : null;
        }

        return $values;
    }

    /** A two-letter country code in capitals, or null for anything else. */
    private static function countryCode(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $code = strtoupper(trim($code));

        return preg_match('/^[A-Z]{2}$/', $code) === 1 ? $code : null;
    }

    /**
     * A raw row with Hit's keys (and id, visit), signals decoded.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function rawRow(array $row): array
    {
        $signals = json_decode((string) $row['signals'], true);

        return [
            'id' => (string) $row['id'],
            'day' => (string) $row['day'],
            'at' => (int) $row['ts'],
            'host' => (string) $row['host'],
            'path' => (string) $row['path'],
            'query' => (string) $row['query_string'],
            'kind' => (string) $row['kind'],
            'visitor' => (string) $row['visitor'],
            'visit' => (int) $row['visit_no'],
            'class' => (string) $row['class'],
            'family' => $row['family'] === null ? null : (string) $row['family'],
            'agentKind' => $row['agent_kind'] === null ? null : (string) $row['agent_kind'],
            'botName' => $row['bot_name'] === null ? null : (string) $row['bot_name'],
            'signals' => is_array($signals) ? array_values(array_map('strval', $signals)) : [],
            'userAgent' => (string) $row['user_agent'],
            'referrer' => $row['referrer'] === null ? null : (string) $row['referrer'],
            'network' => $row['network'] === null ? null : (string) $row['network'],
            'asn' => $row['asn'] === null ? null : (int) $row['asn'],
            'browser' => $row['browser'] === null ? null : (string) $row['browser'],
            'os' => $row['os'] === null ? null : (string) $row['os'],
            'device' => $row['device'] === null ? null : (string) $row['device'],
            'sameSite' => ($row['same_site_ref'] ?? null) === null ? null : (int) $row['same_site_ref'] === 1,
            'script' => (int) ($row['script'] ?? 0) === 1,
            'leftMs' => ($row['left_ms'] ?? null) === null ? null : (int) $row['left_ms'],
            'engaged' => ($row['engaged'] ?? null) === null ? null : (int) $row['engaged'] === 1,
            'scriptEvent' => (int) ($row['script_event'] ?? 0) === 1,
            'source' => self::stringOrNull($row['source'] ?? null),
            'utmMedium' => self::stringOrNull($row['utm_medium'] ?? null),
            'utmCampaign' => self::stringOrNull($row['utm_campaign'] ?? null),
            'utmContent' => self::stringOrNull($row['utm_content'] ?? null),
            'utmTerm' => self::stringOrNull($row['utm_term'] ?? null),
            'country' => self::stringOrNull($row['country'] ?? null),
        ];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Runs $fn holding the storage's write lock for the analytics rows, in one transaction.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    private function locked(\Closure $fn): mixed
    {
        $db = $this->db;
        $run = $db instanceof Transactions ? static fn (): mixed => $db->transaction($fn) : $fn;

        return $db instanceof ExclusiveWrites ? $db->exclusive('analytics_hits', $run) : $run();
    }

    /** A text expression that groups, compares and sorts by its exact characters, whatever the collation. */
    private function exact(string $expression): string
    {
        return $this->db->dialect()->exactText($expression);
    }

    /** @param list<mixed> $bindings */
    private function exists(string $where, array $bindings): bool
    {
        return $this->db->rawQuery("SELECT 1 AS hit FROM analytics_hits WHERE {$where} LIMIT 1", $bindings) !== [];
    }

    /** @phpstan-impure another process may finalise the day between two calls */
    private function isFinal(string $day): bool
    {
        return $this->db->rawQuery('SELECT 1 AS final FROM analytics_days WHERE day = ? AND is_final = 1', [$day]) !== [];
    }

    private function storedSalt(string $day): ?string
    {
        $rows = $this->db->rawQuery('SELECT salt FROM analytics_salts WHERE day = ?', [$day]);
        if ($rows === []) {
            return null;
        }
        $salt = hex2bin((string) $rows[0]['salt']);

        return $salt === false ? null : $salt;
    }

    /**
     * Inserts the row with $id or, when it is there, adds $add to its counters (with $replace,
     * sets them). One statement where the dialect has one; otherwise a read and a write under
     * locked() (the callers hold it).
     *
     * @param array<string, mixed> $insert the row's other columns
     * @param non-empty-array<string, int|string> $add
     */
    private function add(string $table, string $id, array $insert, array $add, bool $replace = false, string $idColumn = 'id'): void
    {
        $dialect = $this->db->dialect();
        $columns = [$idColumn, ...array_keys($insert), ...array_keys($add)];
        $values = [$id, ...array_values($insert), ...array_values($add)];
        $set = [];
        foreach (array_keys($add) as $column) {
            $set[$column] = $replace ? '?' : $dialect->quoteIdentifier($table) . '.' . $dialect->quoteIdentifier($column) . ' + ?';
        }
        $sql = $dialect->insertOrUpdateSql($table, $columns, $idColumn, $set);
        if ($sql !== null) {
            $this->db->execute($sql, [...$values, ...array_values($add)]);

            return;
        }
        if ($this->db->rawQuery("SELECT 1 AS hit FROM {$table} WHERE {$idColumn} = ?", [$id]) === []) {
            $this->insertRows($table, $columns, [$values]);

            return;
        }
        $assign = implode(', ', array_map(static fn (string $column): string => $replace ? "{$column} = ?" : "{$column} = {$column} + ?", array_keys($add)));
        $this->db->execute("UPDATE {$table} SET {$assign} WHERE {$idColumn} = ?", [...array_values($add), $id]);
    }

    /**
     * Inserts $rows, $perStatement to a statement, and never more than keep the statement's bound
     * values within MAX_BINDINGS.
     *
     * @param list<string> $columns
     * @param array<int, list<mixed>> $rows
     */
    private function insertRows(string $table, array $columns, array $rows, int $perStatement = self::BATCH): void
    {
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, max(1, min($perStatement, intdiv(self::MAX_BINDINGS, max(1, count($columns)))))) as $chunk) {
            $this->db->execute(
                "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES ' . implode(', ', array_fill(0, count($chunk), $placeholders)),
                array_merge(...$chunk),
            );
        }
    }

    /**
     * The network sources in use (each list's generation, see importRanges()), read on each
     * lookup (one small row), so a long-lived process sees a list analytics:lists imported
     * after it started.
     *
     * @return list<string>
     */
    private function sources(): array
    {
        $rows = $this->db->rawQuery('SELECT value FROM analytics_meta WHERE name = ?', ['network_sources']);
        $sources = $rows === [] ? [] : json_decode((string) $rows[0]['value'], true);

        return is_array($sources) ? array_values(array_filter($sources, 'is_string')) : [];
    }

    private function check(Hit $hit): void
    {
        if (!in_array($hit->class, self::CLASSES, true)) {
            throw new \InvalidArgumentException("Unknown analytics class \"{$hit->class}\".");
        }
        if (!in_array($hit->kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown analytics kind \"{$hit->kind}\".");
        }
        if (preg_match('/^[0-9a-f]{32}$/', $hit->visitor) !== 1) {
            throw new \InvalidArgumentException('An analytics visitor is a hash of 32 hex characters.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $hit->day) !== 1) {
            throw new \InvalidArgumentException("An analytics day is a date (Y-m-d), not \"{$hit->day}\".");
        }
    }

    private static function pageKey(string $host, string $path): string
    {
        return hash('xxh128', $host . "\n" . $path);
    }

    private static function id(string ...$parts): string
    {
        return hash('xxh128', implode("\n", $parts));
    }

    private static function isHex(string $value): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $value) === 1;
    }

    private static function cut(string $value, int $length): string
    {
        return ClassColumns::cut($value, $length);
    }

    private static function cutOrNull(?string $value, int $length): ?string
    {
        return ClassColumns::cutOrNull($value, $length);
    }
}
