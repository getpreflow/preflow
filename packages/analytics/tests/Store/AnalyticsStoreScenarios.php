<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Store;

use Preflow\Analytics\AgentRow;
use Preflow\Analytics\Behaviour\SignalGroups;
use Preflow\Analytics\BotRow;
use Preflow\Analytics\Classify\AiAgents;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Classify\StoredRowClassifier;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Events\EventHit;
use Preflow\Analytics\Hit;
use Preflow\Analytics\Lists\DatacenterNames;
use Preflow\Analytics\PageRow;
use Preflow\Analytics\Sources\Sources;
use Preflow\Analytics\Store\Countries;
use Preflow\Analytics\Store\DayIsFinal;
use Preflow\Analytics\Store\Dimensions;
use Preflow\Analytics\Store\EventStore;
use Preflow\Analytics\Store\Exports;
use Preflow\Analytics\Store\Schema;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\FrozenClock;
use Preflow\Data\RunsSql;
use Preflow\Testing\ContextFactory;

/**
 * The store's behaviour, run on SQLite (SqlAnalyticsStoreTest) and on MySQL
 * (SqlAnalyticsStoreMysqlTest). A using class gives db(): a storage with no analytics tables
 * ($fresh), or the same one again.
 */
trait AnalyticsStoreScenarios
{
    abstract protected function db(bool $fresh = true): RunsSql;

    private const string DAY = '2026-11-30';

    /** Ranges of a list import in the import tests: more than two import batches (2000 rows). */
    private const int MANY = 4500;

    /** Where an import test acts half-way: after two import batches are stored. */
    private const int MIDWAY = 4200;

    /** An address in the last of manyRanges(self::MANY). */
    private const string LAST = '10.17.147.1';

    /** 2026-11-30 10:00:00 UTC */
    private const int T0 = 1796032800;

    private function store(bool $fresh = true): SqlAnalyticsStore
    {
        $db = $this->db($fresh);
        Schema::ensure($db);

        return new SqlAnalyticsStore($db);
    }

    /** @param array<string, mixed> $with */
    private function hit(array $with = []): Hit
    {
        $class = $with['class'] ?? 'visitor';

        return new Hit(
            day: $with['day'] ?? self::DAY,
            at: $with['at'] ?? self::T0,
            host: $with['host'] ?? 'example.test',
            path: $with['path'] ?? '/',
            query: $with['query'] ?? '',
            kind: $with['kind'] ?? 'html',
            visitor: $with['visitor'] ?? str_repeat('a', 32),
            class: $class,
            family: $with['family'] ?? null,
            agentKind: $with['agentKind'] ?? null,
            botName: $with['botName'] ?? null,
            signals: $with['signals'] ?? [],
            userAgent: $with['userAgent'] ?? 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15',
            referrer: $with['referrer'] ?? null,
            network: $with['network'] ?? null,
            asn: $with['asn'] ?? null,
            browser: array_key_exists('browser', $with) ? $with['browser'] : ($class === 'visitor' ? 'Safari' : null),
            os: array_key_exists('os', $with) ? $with['os'] : ($class === 'visitor' ? 'Mac' : null),
            device: array_key_exists('device', $with) ? $with['device'] : ($class === 'visitor' ? 'desktop' : null),
            id: $with['id'] ?? null,
            sameSiteReferrer: $with['sameSiteReferrer'] ?? null,
            script: $with['script'] ?? false,
            source: $with['source'] ?? null,
            utmMedium: $with['utmMedium'] ?? null,
            utmCampaign: $with['utmCampaign'] ?? null,
            utmContent: $with['utmContent'] ?? null,
            utmTerm: $with['utmTerm'] ?? null,
            country: $with['country'] ?? null,
        );
    }

    private static function visitor(string $c): string
    {
        return str_repeat($c, 32);
    }

    private static function ipHex(string $ip): string
    {
        $packed = (string) inet_pton($ip);
        if (strlen($packed) === 4) {
            $packed = str_repeat("\0", 10) . "\xff\xff" . $packed;
        }

        return bin2hex($packed);
    }

    /** A day of mixed traffic: visitors, AI agents, bots, a suspected client and two not-found pages. */
    private function recordMixedDay(SqlAnalyticsStore $store): void
    {
        $a = self::visitor('a');
        $b = self::visitor('b');
        // Visitor a: two visits (/, /about, then / again after an hour), and a 404.
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0, 'path' => '/']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 60, 'path' => '/about']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 4000, 'path' => '/']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 4010, 'path' => '/missing', 'kind' => 'not_found']));
        // Visitor b: one visit on / and a Markdown page, and the same 404.
        $store->record($this->hit(['visitor' => $b, 'at' => self::T0 + 100, 'path' => '/']));
        $store->record($this->hit(['visitor' => $b, 'at' => self::T0 + 110, 'path' => '/docs', 'kind' => 'markdown']));
        $store->record($this->hit(['visitor' => $b, 'at' => self::T0 + 120, 'path' => '/missing', 'kind' => 'not_found']));
        // AI: OpenAI crawler fetches two pages and llms.txt; Anthropic fetches one page for a user.
        $ai = ['class' => 'ai', 'family' => 'OpenAI', 'agentKind' => 'crawler', 'visitor' => self::visitor('c'), 'signals' => ['ai:GPTBot'], 'userAgent' => 'GPTBot/1.2'];
        $store->record($this->hit([...$ai, 'at' => self::T0 + 200, 'path' => '/']));
        $store->record($this->hit([...$ai, 'at' => self::T0 + 201, 'path' => '/about']));
        $store->record($this->hit([...$ai, 'at' => self::T0 + 202, 'path' => '/llms.txt', 'kind' => 'llms']));
        $store->record($this->hit([...$ai, 'at' => self::T0 + 203, 'path' => '/gone', 'kind' => 'not_found']));
        $store->record($this->hit(['class' => 'ai', 'family' => 'Anthropic', 'agentKind' => 'user', 'visitor' => self::visitor('d'), 'at' => self::T0 + 300, 'path' => '/docs', 'kind' => 'markdown', 'signals' => ['ai:Claude-User'], 'userAgent' => 'Claude-User/1.0']));
        // Bots: Googlebot three times, Bingbot once, one without a user agent.
        foreach ([0, 1, 2] as $i) {
            $store->record($this->hit(['class' => 'bot', 'botName' => 'Googlebot', 'visitor' => self::visitor('e'), 'at' => self::T0 + 400 + $i, 'path' => '/p' . $i, 'signals' => ['dd:Googlebot']]));
        }
        $store->record($this->hit(['class' => 'bot', 'botName' => 'Bingbot', 'visitor' => self::visitor('f'), 'at' => self::T0 + 500, 'path' => '/', 'kind' => 'feed', 'signals' => ['dd:Bingbot']]));
        $store->record($this->hit(['class' => 'bot', 'visitor' => self::visitor('9'), 'at' => self::T0 + 510, 'path' => '/', 'signals' => ['ua:empty'], 'userAgent' => '']));
        // Suspected: a curl client.
        $store->record($this->hit(['class' => 'suspected', 'visitor' => self::visitor('0'), 'at' => self::T0 + 600, 'path' => '/', 'signals' => ['ua:lib', 'hdr:no-lang'], 'userAgent' => 'curl/8.4.0']));
    }

    /** @return array<string, mixed> everything the store reads for a day, as arrays */
    private function readAll(SqlAnalyticsStore $store, string $day = self::DAY): array
    {
        $out = [
            'days' => array_map(static fn (DayTotals $d): array => $d->toArray(), $store->days($day, $day)),
            'agents' => array_map(static fn (AgentRow $r): array => $r->toArray(), $store->agents($day, $day)),
            'bots' => array_map(static fn (BotRow $r): array => $r->toArray(), $store->bots($day, $day, 50)),
            'not_found' => array_map(static fn (PageRow $r): array => $r->toArray(), $store->notFound($day, $day, 50)),
        ];
        foreach (['visitor', 'ai', 'bot', 'suspected'] as $class) {
            $out['pages_' . $class] = array_map(static fn (PageRow $r): array => $r->toArray(), $store->pages($day, $day, $class, null, 50, 0));
        }

        return $out;
    }

    public function test_salt_is_created_once_per_day_and_reread(): void
    {
        $store = $this->store();
        $salt = $store->salt(self::DAY);

        $this->assertSame(32, strlen($salt), '32 random bytes');
        $this->assertSame($salt, $store->salt(self::DAY));
        // Another process (a second store on the same storage) finds the stored salt instead of making one.
        $other = new SqlAnalyticsStore($this->db(false));
        $this->assertSame($salt, $other->salt(self::DAY));
        $this->assertNotSame($salt, $store->salt('2026-12-01'));
        $this->assertSame(1, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_salts WHERE day = ?', [self::DAY])[0]['n']);
    }

    public function test_visit_numbers_follow_the_30_minute_rule(): void
    {
        $store = $this->store();

        $this->assertSame(1, $store->record($this->hit(['at' => self::T0])));
        $this->assertSame(1, $store->record($this->hit(['at' => self::T0 + 1799, 'path' => '/a'])));
        $this->assertSame(2, $store->record($this->hit(['at' => self::T0 + 3600, 'path' => '/b'])));
        $this->assertSame(2, $store->record($this->hit(['at' => self::T0 + 5400, 'path' => '/c'])), 'exactly 1800 s later continues the visit');
        $this->assertSame(1, $store->record($this->hit(['at' => self::T0 + 3601, 'visitor' => self::visitor('b')])), 'another visitor starts at 1');
        $this->assertSame(1, $store->record($this->hit(['at' => self::T0 + 90000, 'day' => '2026-12-01'])), 'a new day starts at 1');

        $day = $store->days(self::DAY, self::DAY)[0];
        $this->assertSame(2, $day->visitors['visitor']);
        $this->assertSame(3, $day->visits['visitor']);
        $this->assertSame(5, $day->pageViews['visitor']);
    }

    public function test_provisional_totals_match_a_rebuild(): void
    {
        $store = $this->store();
        $this->recordMixedDay($store);
        $provisional = $this->readAll($store);

        $day = $store->days(self::DAY, self::DAY)[0];
        $this->assertFalse($day->final);
        $this->assertSame(['visitor' => 2, 'ai' => 2, 'bot' => 3, 'suspected' => 1], $day->visitors);
        $this->assertSame(['visitor' => 3, 'ai' => 2, 'bot' => 3, 'suspected' => 1], $day->visits);
        $this->assertSame(['visitor' => 5, 'ai' => 4, 'bot' => 5, 'suspected' => 1], $day->pageViews);
        $this->assertSame(2, $day->notFound, 'not-found answers to visitors, never page views');

        $store->rebuild(self::DAY);

        $this->assertSame($provisional, $this->readAll($store));
        $this->assertFalse($store->days(self::DAY, self::DAY)[0]->final, 'a rebuild keeps the day provisional');
    }

    public function test_finalise_marks_final_and_deletes_the_salt(): void
    {
        $store = $this->store();
        $store->salt('2026-11-29');
        $store->record($this->hit(['day' => '2026-11-29', 'at' => self::T0 - 86400]));
        $store->salt(self::DAY);
        $store->record($this->hit());
        $store->record($this->hit(['day' => '2026-12-01', 'at' => self::T0 + 86400]));

        $this->assertSame(['2026-11-29', self::DAY], $store->openDays('2026-12-01'));
        $this->assertSame(['2026-11-29'], $store->openDays(self::DAY), 'strictly before');

        $store->finalise('2026-11-29');

        $this->assertSame([self::DAY], $store->openDays('2026-12-01'));
        $days = $store->days('2026-11-29', '2026-12-01');
        $this->assertSame(['2026-11-29', self::DAY, '2026-12-01'], array_map(static fn (DayTotals $d): string => $d->day, $days));
        $this->assertSame([true, false, false], array_map(static fn (DayTotals $d): bool => $d->final, $days));
        $this->assertSame(1, $days[0]->pageViews['visitor']);
        $salts = $this->db(false)->rawQuery('SELECT day FROM analytics_salts ORDER BY day');
        $this->assertSame([self::DAY], array_column($salts, 'day'), 'the final day has no salt left');
    }

    public function test_a_final_day_takes_no_more_hits_and_makes_no_salt(): void
    {
        $store = $this->store();
        $store->salt(self::DAY);
        $store->record($this->hit());
        $store->finalise(self::DAY);
        $before = $this->readAll($store);

        try {
            $store->record($this->hit(['at' => self::T0 + 60, 'path' => '/late', 'visitor' => self::visitor('b')]));
            $this->fail('record() refuses a final day');
        } catch (DayIsFinal) {
        }
        try {
            $store->salt(self::DAY);
            $this->fail('salt() refuses a final day');
        } catch (DayIsFinal) {
        }

        $this->assertSame($before, $this->readAll($store), 'final totals never change');
        $this->assertSame([], $this->db(false)->rawQuery('SELECT day FROM analytics_salts'), 'no salt comes back');
        $this->assertSame(1, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_hits')[0]['n']);
    }

    public function test_forget_salts_before_deletes_the_earlier_days_salts(): void
    {
        $store = $this->store();
        foreach (['2026-11-27', '2026-11-28', self::DAY, '2026-12-01'] as $day) {
            $store->salt($day);
        }

        $this->assertSame(2, $store->forgetSaltsBefore('2026-11-29'));

        $this->assertSame([self::DAY, '2026-12-01'], array_column($this->db(false)->rawQuery('SELECT day FROM analytics_salts ORDER BY day'), 'day'));
    }

    public function test_rebuild_with_a_reclassifier_moves_rows_between_classes_and_keeps_final(): void
    {
        $store = $this->store();
        $store->record($this->hit(['visitor' => self::visitor('a'), 'userAgent' => 'Mozilla/5.0 Normal']));
        $store->record($this->hit(['visitor' => self::visitor('b'), 'userAgent' => 'Mozilla/5.0 NewlyListedBot/1.0', 'path' => '/x']));
        $store->record($this->hit(['visitor' => self::visitor('b'), 'userAgent' => 'Mozilla/5.0 NewlyListedBot/1.0', 'path' => '/y', 'at' => self::T0 + 5]));
        $store->finalise(self::DAY);
        $seen = [];

        $store->rebuild(self::DAY, static function (array $row) use (&$seen): array {
            $seen[] = $row;
            if (str_contains($row['userAgent'], 'NewlyListedBot')) {
                return ['class' => 'bot', 'family' => null, 'agentKind' => null, 'botName' => 'NewlyListedBot', 'signals' => ['ua:newlylistedbot']];
            }

            return ['class' => $row['class'], 'family' => $row['family'], 'agentKind' => $row['agentKind'], 'botName' => $row['botName'], 'signals' => $row['signals']];
        });

        $this->assertCount(3, $seen);
        $this->assertSame(['visitor', 'visitor', 'visitor'], array_column($seen, 'class'));
        $this->assertSame([], $seen[0]['signals']);
        $day = $store->days(self::DAY, self::DAY)[0];
        $this->assertTrue($day->final, 'a final day stays final');
        $this->assertSame(['visitor' => 1, 'ai' => 0, 'bot' => 1, 'suspected' => 0], $day->visitors);
        $this->assertSame(['visitor' => 1, 'ai' => 0, 'bot' => 2, 'suspected' => 0], $day->pageViews);
        $this->assertSame([['name' => 'NewlyListedBot', 'requests' => 2]], array_map(static fn (BotRow $r): array => $r->toArray(), $store->bots(self::DAY, self::DAY, 10)));
        $this->assertSame(['/'], array_map(static fn (PageRow $r): string => $r->path, $store->pages(self::DAY, self::DAY, 'visitor', null, 10, 0)));
        // The new class is stored on the raw rows: a plain rebuild keeps it.
        $store->rebuild(self::DAY);
        $this->assertSame(['visitor' => 1, 'ai' => 0, 'bot' => 2, 'suspected' => 0], $store->days(self::DAY, self::DAY)[0]->pageViews);
        $this->assertSame([], $store->openDays('2026-12-31'));
    }

    public function test_prune_removes_raw_rows_only(): void
    {
        $store = $this->store();
        $store->record($this->hit(['day' => '2026-11-28', 'at' => self::T0 - 2 * 86400]));
        $store->record($this->hit(['day' => '2026-11-28', 'at' => self::T0 - 2 * 86400 + 10, 'path' => '/a']));
        $store->record($this->hit(['day' => '2026-11-29', 'at' => self::T0 - 86400]));
        $store->record($this->hit());
        $store->finalise('2026-11-28');
        $store->finalise('2026-11-29');

        $this->assertSame(3, $store->pruneRawRows(self::DAY));

        $this->assertFalse($store->hasRawRows('2026-11-28'));
        $this->assertFalse($store->hasRawRows('2026-11-29'));
        $this->assertTrue($store->hasRawRows(self::DAY));
        $days = $store->days('2026-11-28', self::DAY);
        $this->assertSame([2, 1, 1], array_map(static fn (DayTotals $d): int => $d->pageViews['visitor'], $days), 'day totals are kept');
        $this->assertCount(2, $store->pages('2026-11-28', '2026-11-28', 'visitor', null, 10, 0), 'page totals are kept');
        $this->assertSame(0, $store->pruneRawRows(self::DAY));
    }

    public function test_a_long_lived_store_sees_lists_imported_by_another_process(): void
    {
        $worker = $this->store();
        $this->assertNull($worker->network(self::ipHex('192.0.2.10')));

        (new SqlAnalyticsStore($this->db(false)))->replaceNetworks('asn', [
            ['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'asn' => 64500, 'name' => 'Example', 'datacenter' => false],
        ]);

        $this->assertSame('Example', $worker->network(self::ipHex('192.0.2.10'))['name'] ?? null);
    }

    public function test_network_lookup_finds_v4_and_v6_ranges(): void
    {
        $store = $this->store();
        $this->assertNull($store->network(self::ipHex('192.0.2.10')), 'no lists imported');

        $this->assertSame(3, $store->replaceNetworks('asn', [
            ['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'asn' => 64500, 'name' => 'Example Hosting', 'datacenter' => false],
            ['start_hex' => self::ipHex('198.51.100.0'), 'end_hex' => self::ipHex('198.51.100.255'), 'asn' => 64501, 'name' => 'Example Telecom', 'datacenter' => false],
            ['start_hex' => self::ipHex('2001:db8::'), 'end_hex' => self::ipHex('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'), 'asn' => 64502, 'name' => 'Example Six', 'datacenter' => true],
        ]));
        $this->assertSame(1, $store->replaceNetworks('cloud', (static function (): \Generator {
            yield ['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.127'), 'asn' => null, 'name' => 'Example Cloud', 'datacenter' => true];
        })()));

        $this->assertSame(['name' => 'Example Cloud', 'asn' => 64500, 'datacenter' => true], $store->network(self::ipHex('192.0.2.10')), 'the narrowest range names it; the ASN comes from the range that has one');
        $this->assertSame(['name' => 'Example Hosting', 'asn' => 64500, 'datacenter' => false], $store->network(self::ipHex('192.0.2.200')));
        $this->assertSame(['name' => 'Example Telecom', 'asn' => 64501, 'datacenter' => false], $store->network(self::ipHex('198.51.100.255')), 'the end is inside');
        $this->assertSame(['name' => 'Example Six', 'asn' => 64502, 'datacenter' => true], $store->network(self::ipHex('2001:db8:1234::1')));
        $this->assertNull($store->network(self::ipHex('203.0.113.1')));
        $this->assertNull($store->network(self::ipHex('2001:db9::1')));

        // A new import replaces that source's ranges only.
        $this->assertSame(0, $store->replaceNetworks('cloud', []));
        $this->assertSame(['name' => 'Example Hosting', 'asn' => 64500, 'datacenter' => false], $store->network(self::ipHex('192.0.2.10')));
    }

    public function test_country_ranges_replace_and_stay_apart_from_networks(): void
    {
        $store = $this->store();
        $this->assertInstanceOf(Countries::class, $store);
        $this->assertNull($store->country(self::ipHex('192.0.2.10')), 'no country list imported');

        $this->assertSame(3, $store->replaceCountries([
            ['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'code' => 'ch'],
            ['start_hex' => self::ipHex('198.51.100.0'), 'end_hex' => self::ipHex('198.51.100.255'), 'code' => 'ZZ'],
            ['start_hex' => self::ipHex('2001:db8::'), 'end_hex' => self::ipHex('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'), 'code' => 'US'],
            ['start_hex' => self::ipHex('203.0.113.0'), 'end_hex' => self::ipHex('203.0.113.255'), 'code' => 'DEU'],
            ['start_hex' => self::ipHex('203.0.114.0'), 'end_hex' => self::ipHex('203.0.114.255'), 'code' => 'DE'],
        ]));
        $this->assertSame('CH', $store->country(self::ipHex('192.0.2.10')));
        $this->assertSame('US', $store->country(self::ipHex('2001:db8::1')));
        $this->assertSame('DE', $store->country(self::ipHex('203.0.114.255')), 'the end is inside');
        $this->assertNull($store->country(self::ipHex('198.51.100.1')), 'ZZ');
        $this->assertNull($store->country(self::ipHex('203.0.113.1')), 'not two letters');
        $this->assertNull($store->network(self::ipHex('192.0.2.10')), 'a country range is no network');

        $this->assertSame(1, $store->replaceCountries([['start_hex' => self::ipHex('10.0.0.0'), 'end_hex' => self::ipHex('10.0.0.255'), 'code' => 'FR']]));
        $this->assertNull($store->country(self::ipHex('192.0.2.10')), 'replaced');
        $this->assertSame('FR', $store->country(self::ipHex('10.0.0.1')));
    }

    public function test_network_lookup_is_exact_past_many_nested_ranges(): void
    {
        $store = $this->store();
        $ranges = [['start_hex' => self::ipHex('10.0.0.0'), 'end_hex' => self::ipHex('10.0.255.255'), 'asn' => null, 'name' => 'Big', 'datacenter' => true]];
        $six = [['start_hex' => self::ipHex('2001:db8::'), 'end_hex' => self::ipHex('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'), 'asn' => 64510, 'name' => 'Big Six', 'datacenter' => false]];
        for ($i = 0; $i < 10; $i++) {
            // Ten sibling sub-ranges at the start of the big one, each listed twice (lists repeat ranges).
            $small = ['start_hex' => self::ipHex('10.0.' . $i . '.0'), 'end_hex' => self::ipHex('10.0.' . $i . '.15'), 'asn' => 64511, 'name' => 'Small', 'datacenter' => false];
            $ranges[] = $small;
            $ranges[] = $small;
            $six[] = ['start_hex' => self::ipHex('2001:db8:' . $i . '::'), 'end_hex' => self::ipHex('2001:db8:' . $i . ':ffff:ffff:ffff:ffff:ffff'), 'asn' => null, 'name' => 'Small Six', 'datacenter' => true];
        }
        // Listed out of order: the import sorts.
        $store->replaceNetworks('cloud', array_reverse([...$ranges, ...$six]));

        $this->assertSame(['name' => 'Big', 'asn' => null, 'datacenter' => true], $store->network(self::ipHex('10.0.200.1')));
        $this->assertSame(['name' => 'Big', 'asn' => null, 'datacenter' => true], $store->network(self::ipHex('10.0.9.16')), 'between the sub-ranges');
        $this->assertSame(['name' => 'Small', 'asn' => 64511, 'datacenter' => true], $store->network(self::ipHex('10.0.9.15')), 'narrowest names it; datacenter from any');
        $this->assertSame(['name' => 'Small', 'asn' => 64511, 'datacenter' => true], $store->network(self::ipHex('10.0.0.0')));
        $this->assertSame(['name' => 'Big', 'asn' => null, 'datacenter' => true], $store->network(self::ipHex('10.0.255.255')));
        $this->assertNull($store->network(self::ipHex('10.1.0.0')));
        $this->assertSame(['name' => 'Big Six', 'asn' => 64510, 'datacenter' => false], $store->network(self::ipHex('2001:db8:ff00::1')));
        $this->assertSame(['name' => 'Small Six', 'asn' => 64510, 'datacenter' => true], $store->network(self::ipHex('2001:db8:9::1')));
        $this->assertNull($store->network(self::ipHex('2001:db9::')));
    }

    /**
     * $count ranges (the lower half of each /24 from 10.0.0.0 up, so none merge), named $name (as network ranges, or with 'code' => $name
     * as country ranges); $during runs before range $at is yielded (the import is between batches).
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private static function manyRanges(int $count, string $name, bool $countries = false, int $at = -1, ?\Closure $during = null): \Generator
    {
        for ($i = 0; $i < $count; $i++) {
            if ($i === $at && $during !== null) {
                $during();
            }
            $start = self::ipHex('10.' . intdiv($i, 256) . '.' . ($i % 256) . '.0');
            $end = self::ipHex('10.' . intdiv($i, 256) . '.' . ($i % 256) . '.127');
            yield $countries
                ? ['start_hex' => $start, 'end_hex' => $end, 'code' => $name]
                : ['start_hex' => $start, 'end_hex' => $end, 'asn' => 64500, 'name' => $name, 'datacenter' => false];
        }
    }

    private static function networkRowCount(SqlAnalyticsStore $store): int
    {
        return (int) $store->db()->rawQuery('SELECT COUNT(*) AS n FROM analytics_networks')[0]['n'];
    }

    public function test_lookups_answer_from_the_old_list_until_an_import_is_switched_in(): void
    {
        $store = $this->store();
        $store->replaceNetworks('asn', [['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'asn' => 64501, 'name' => 'Old', 'datacenter' => false]]);
        $store->replaceCountries([['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'code' => 'CH']]);
        $seen = [];
        $look = function () use ($store, &$seen): void {
            $seen[] = [
                $store->network(self::ipHex('192.0.2.10'))['name'] ?? null,
                $store->network(self::ipHex('10.0.0.1'))['name'] ?? null,
                $store->country(self::ipHex('192.0.2.10')),
                $store->country(self::ipHex('10.0.0.1')),
                $store->hasCountryRanges(),
            ];
        };

        // More than one import batch is stored before the lookups run.
        $this->assertSame(self::MANY, $store->replaceNetworks('asn', self::manyRanges(self::MANY, 'New', at: self::MIDWAY, during: $look)));
        $this->assertSame(self::MANY, $store->replaceCountries(self::manyRanges(self::MANY, 'DE', countries: true, at: self::MIDWAY, during: $look)));

        $this->assertSame(['Old', null, 'CH', null, true], $seen[0], 'during the network import: the old networks, the countries untouched');
        $this->assertSame([null, 'New', 'CH', null, true], $seen[1], 'during the country import: the new networks, the old countries');
        $this->assertNull($store->network(self::ipHex('192.0.2.10')));
        $this->assertSame('New', $store->network(self::ipHex(self::LAST))['name'] ?? null, 'the last range');
        $this->assertNull($store->country(self::ipHex('192.0.2.10')));
        $this->assertSame('DE', $store->country(self::ipHex(self::LAST)));
        $this->assertSame(2 * self::MANY, self::networkRowCount($store), 'the old rows and the staging rows are gone');

        // A list imported first: nothing answers until it is switched in.
        $fresh = $this->store();
        $seen = [];
        $look = function () use ($fresh, &$seen): void {
            $seen[] = [$fresh->country(self::ipHex('10.0.0.1')), $fresh->hasCountryRanges()];
        };
        $fresh->replaceCountries(self::manyRanges(self::MANY, 'FR', countries: true, at: self::MIDWAY, during: $look));
        $this->assertSame([[null, false]], $seen);
        $this->assertSame('FR', $fresh->country(self::ipHex('10.0.0.1')));
        $this->assertTrue($fresh->hasCountryRanges());

        // An empty list switched in: nothing answers, and its old rows are gone.
        $this->assertSame(0, $fresh->replaceCountries([]));
        $this->assertNull($fresh->country(self::ipHex('10.0.0.1')));
        $this->assertFalse($fresh->hasCountryRanges());
        $this->assertSame(0, self::networkRowCount($fresh));
    }

    public function test_an_import_that_fails_half_way_keeps_the_old_list_and_takes_its_rows_away(): void
    {
        $store = $this->store();
        $store->replaceNetworks('asn', [['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'asn' => 64501, 'name' => 'Old', 'datacenter' => false]]);
        $store->replaceCountries([['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'code' => 'CH']]);
        $fail = static function (): never {
            throw new \RuntimeException('the download broke off');
        };

        foreach ([
            fn (): int => $store->replaceNetworks('asn', self::manyRanges(self::MANY, 'New', at: self::MIDWAY, during: $fail)),
            fn (): int => $store->replaceCountries(self::manyRanges(self::MANY, 'DE', countries: true, at: self::MIDWAY, during: $fail)),
        ] as $import) {
            try {
                $import();
                $this->fail('the import throws');
            } catch (\RuntimeException $e) {
                $this->assertSame('the download broke off', $e->getMessage());
            }
        }
        $this->assertSame('Old', $store->network(self::ipHex('192.0.2.10'))['name'] ?? null, 'the old networks still answer');
        $this->assertNull($store->network(self::ipHex('10.0.0.1')));
        $this->assertSame('CH', $store->country(self::ipHex('192.0.2.10')), 'the old countries still answer');
        $this->assertNull($store->country(self::ipHex('10.0.0.1')));
        $this->assertTrue($store->hasCountryRanges());
        $this->assertSame(2, self::networkRowCount($store), 'the failed imports took the batches they had stored away');
        $this->assertSame([], $store->db()->rawQuery("SELECT name FROM analytics_meta WHERE name LIKE '~import:%'"), 'and their claims');

        $this->assertSame(3, $store->replaceNetworks('asn', self::manyRanges(3, 'Again')));
        $this->assertSame(2, $store->replaceCountries(self::manyRanges(2, 'AT', countries: true)));
        $this->assertSame('Again', $store->network(self::ipHex('10.0.2.1'))['name'] ?? null);
        $this->assertNull($store->network(self::ipHex('192.0.2.10')));
        $this->assertSame('AT', $store->country(self::ipHex('10.0.1.1')));
        $this->assertNull($store->country(self::ipHex('192.0.2.10')));
        $this->assertSame(5, self::networkRowCount($store), 'only the two new lists are left');
    }

    /** @param \Closure(): int $import */
    private function assertOvertaken(\Closure $import): void
    {
        $message = null;
        try {
            $import();
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        $this->assertNotNull($message, 'the import that a newer one overtook throws');
        $this->assertStringContainsString('newer import', (string) $message);
    }

    /**
     * Two imports of one list at once (a scheduled run and one by hand), each on its own
     * connection: the one that started last wins, the other one switches nothing in and takes
     * its rows away. A lookup answers from the old list or the newest one, never from a part.
     */
    public function test_overlapping_imports_of_a_list_switch_in_the_newest_whole(): void
    {
        $store = $this->store();
        $store->replaceCountries([['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'code' => 'CH']]);
        $other = new SqlAnalyticsStore($this->db(false));
        $answers = static fn (SqlAnalyticsStore $s): array => [$s->country(self::ipHex('192.0.2.10')), $s->country(self::ipHex('10.0.0.1')), $s->country(self::ipHex(self::LAST))];

        // The second import runs whole while the first is half-way.
        $this->assertOvertaken(fn (): int => $store->replaceCountries(self::manyRanges(self::MANY, 'DE', countries: true, at: self::MIDWAY, during: static function () use ($other): void {
            $other->replaceCountries(self::manyRanges(self::MANY, 'AT', countries: true));
        })));
        $this->assertSame([null, 'AT', 'AT'], $answers($store));
        $this->assertSame(self::MANY, self::networkRowCount($store), 'no rows of the overtaken import are left');

        // The second import starts while the first is half-way and ends after it.
        $fiber = new \Fiber(function () use ($other): int {
            return $other->replaceCountries(self::manyRanges(self::MANY, 'FR', countries: true, at: self::MIDWAY, during: static fn () => \Fiber::suspend()));
        });
        $midway = [];
        $start = function () use ($fiber, $store, $answers, &$midway): void {
            $fiber->start();
            $midway = $answers($store);
        };
        $this->assertOvertaken(fn (): int => $store->replaceCountries(self::manyRanges(self::MANY, 'DE', countries: true, at: self::MIDWAY, during: $start)));
        $this->assertSame([null, 'AT', 'AT'], $midway, 'both under way: the old list');
        $this->assertSame([null, 'AT', 'AT'], $answers($store), 'the first one ended without switching');
        $fiber->resume();
        $this->assertSame(self::MANY, $fiber->getReturn());
        $this->assertSame([null, 'FR', 'FR'], $answers($store));
        $this->assertSame(self::MANY, self::networkRowCount($store), 'only the newest list is left');

        // Networks the same way.
        $store->replaceNetworks('asn', [['start_hex' => self::ipHex('192.0.2.0'), 'end_hex' => self::ipHex('192.0.2.255'), 'asn' => 64501, 'name' => 'Old', 'datacenter' => false]]);
        $this->assertOvertaken(fn (): int => $store->replaceNetworks('asn', self::manyRanges(self::MANY, 'First', at: self::MIDWAY, during: static function () use ($other): void {
            $other->replaceNetworks('asn', self::manyRanges(self::MANY, 'Second'));
        })));
        $this->assertNull($store->network(self::ipHex('192.0.2.10')));
        $this->assertSame('Second', $store->network(self::ipHex(self::LAST))['name'] ?? null);
        $this->assertSame(2 * self::MANY, self::networkRowCount($store));

        // A newer import that empties the list: the older one, half-way, is still overtaken.
        $this->assertOvertaken(fn (): int => $store->replaceNetworks('asn', self::manyRanges(self::MANY, 'Third', at: self::MIDWAY, during: static function () use ($other): void {
            $other->replaceNetworks('asn', []);
        })));
        $this->assertNull($store->network(self::ipHex('10.0.0.1')), 'the empty list stays in use');
        $this->assertNull($store->network(self::ipHex(self::LAST)));
        $this->assertSame(self::MANY, self::networkRowCount($store), 'only the country list is left');
        $this->assertSame(1, $store->replaceNetworks('asn', self::manyRanges(1, 'Fourth')));
        $this->assertSame('Fourth', $store->network(self::ipHex('10.0.0.1'))['name'] ?? null);
    }

    /**
     * A claim's age is measured on the system clock: a render context whose clock is set days
     * ahead (a preview, a test) never lets an import take a running import's claim for expired.
     */
    public function test_a_shifted_context_clock_never_expires_a_running_claim(): void
    {
        $store = $this->store();
        $other = new SqlAnalyticsStore($this->db(false));
        $claims = static fn (): array => array_map(static fn (array $r): string => (string) $r['name'], $store->db()->rawQuery("SELECT name FROM analytics_meta WHERE name LIKE '~import:%'"));
        $seen = [];
        $ahead = ContextFactory::forTest()->withClock(new FrozenClock(new \DateTimeImmutable('+3 days'))); // clock: stamp
        $during = static function () use ($other, $ahead, $claims, &$seen): void {
            Contexts::run($ahead, static fn (): int => $other->replaceNetworks('asn', self::manyRanges(1, 'Second')));
            $seen = $claims();
        };
        $this->assertOvertaken(fn (): int => $store->replaceNetworks('asn', self::manyRanges(self::MANY, 'First', at: self::MIDWAY, during: $during)));
        $this->assertSame(['~import:asn#1'], $seen, 'the running import keeps its claim');
        $this->assertSame([], $claims());
        $this->assertSame(1, self::networkRowCount($store));
    }

    public function test_a_network_list_name_never_looks_like_a_generation_or_a_staging_source(): void
    {
        $store = $this->store();
        foreach (['asn#2', '#', '~asn'] as $name) {
            $message = null;
            try {
                $store->replaceNetworks($name, []);
            } catch (\InvalidArgumentException $e) {
                $message = $e->getMessage();
            }
            $this->assertNotNull($message, $name . ' is refused');
            $this->assertStringContainsString('"#"', (string) $message);
        }
        $this->assertSame(0, $store->replaceNetworks('as~n', []), 'a "~" further on is fine');
    }

    /**
     * Requirement: no transaction lasts longer than one statement that writes the list's rows.
     * Every statement of an import is recorded with whether a transaction was open: only the
     * claim and the switch run in one (they write meta rows), every insert and delete of
     * analytics_networks runs on its own, through the staging, the split, the staging delete
     * and the delete of the old generation.
     */
    public function test_an_import_writes_the_ranges_outside_any_transaction(): void
    {
        $store = $this->store();
        $store->replaceNetworks('asn', self::manyRanges(self::MANY, 'Old'));
        $store->replaceCountries(self::manyRanges(self::MANY, 'CH', countries: true));
        $spy = new StatementSpy($store->db());
        $spied = new SqlAnalyticsStore($spy);

        $this->assertSame(self::MANY, $spied->replaceNetworks('asn', self::manyRanges(self::MANY, 'New')));
        $this->assertSame(self::MANY, $spied->replaceCountries(self::manyRanges(self::MANY, 'DE', countries: true)));

        $writes = array_values(array_filter($spy->statements, static fn (array $s): bool => preg_match('/^\s*(INSERT|DELETE|UPDATE)\s.*analytics_networks/is', $s['sql']) === 1));
        // 4500 ranges in import batches of 2000: 3 inserts each for staging and segments, 3 deletes each for staging and the old generation.
        $this->assertSame(2 * 12, count($writes), 'staging, segments, the staging delete and the old generation delete, a batch per statement');
        $inserts = array_filter($writes, static fn (array $s): bool => str_starts_with(ltrim($s['sql']), 'INSERT'));
        $this->assertSame(2000 * 8, max(array_map(static fn (array $s): int => $s['bindings'], $inserts)), 'an insert stores a whole import batch');
        foreach ($spy->statements as $statement) {
            $this->assertLessThanOrEqual(32766, $statement['bindings'], 'within every driver\'s limit of bound values');
        }
        foreach ($writes as $write) {
            $this->assertNull($write['transaction'], 'no transaction around: ' . $write['sql']);
        }
        $this->assertSame(4, $spy->transactions, 'two per import: the claim and the switch');
        foreach ($spy->statements as $statement) {
            if ($statement['transaction'] !== null && preg_match('/^\s*(INSERT|UPDATE|DELETE)/i', $statement['sql']) === 1) {
                $this->assertStringContainsString('analytics_meta', $statement['sql'], 'a transaction writes meta rows only');
            }
        }
        $this->assertSame('New', $store->network(self::ipHex(self::LAST))['name'] ?? null);
        $this->assertSame('DE', $store->country(self::ipHex(self::LAST)));
    }

    /**
     * Two crashes the next import cleans up after: one between the switch and the end of the old
     * list's delete, and one long ago, whose claim is dropped with its rows. The list's name is
     * all digits, which PHP turns into an int as an array key.
     */
    public function test_an_import_cleans_up_after_a_crash_past_the_switch_and_drops_an_expired_claim(): void
    {
        $store = $this->store();
        $db = $store->db();
        $this->assertSame(1, $store->replaceNetworks('123', self::manyRanges(1, 'Now')));
        foreach (['123', '123#7', '~123#7'] as $source) {
            $db->execute(
                'INSERT INTO analytics_networks (source, seq, start_hex, end_hex, asn, name, datacenter, width_hex) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$source, 450, self::ipHex('192.0.2.0'), self::ipHex('192.0.2.255'), null, 'Left', 0, '00000000000000000000000000000100'],
            );
        }
        $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?), (?, ?)', ['~import:123', 'out', '~import:123#7', '1000']);

        $this->assertNull($store->network(self::ipHex('192.0.2.10')), 'left rows never answer');
        $this->assertSame(2, $store->replaceNetworks('123', self::manyRanges(2, 'Next')));

        $this->assertSame('Next', $store->network(self::ipHex('10.0.1.1'))['name'] ?? null);
        $this->assertSame(2, self::networkRowCount($store));
        $this->assertSame([], $db->rawQuery("SELECT name FROM analytics_meta WHERE name LIKE '~import:%'"), 'no claim is left');
    }

    /** Lists as 0.107.0 stored them: under their plain names, network_sources naming them. */
    public function test_lists_under_their_plain_names_still_answer_and_a_reimport_moves_them(): void
    {
        $store = $this->store();
        $db = $store->db();
        $row = static fn (string $source, string $from, string $to, string $name): array => [$source, 0, self::ipHex($from), self::ipHex($to), 64501, $name, 0, '00000000000000000000000000000100'];
        foreach ([
            $row('asn', '192.0.2.0', '192.0.2.255', 'Plain'),
            $row('cloud', '198.51.100.0', '198.51.100.255', 'Plain Cloud'),
            $row('dbip-country', '192.0.2.0', '192.0.2.255', 'CH'),
        ] as $values) {
            $db->execute('INSERT INTO analytics_networks (source, seq, start_hex, end_hex, asn, name, datacenter, width_hex) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', $values);
        }
        $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?)', ['network_sources', '["asn","cloud"]']);

        $this->assertSame('Plain', $store->network(self::ipHex('192.0.2.10'))['name'] ?? null);
        $this->assertSame('Plain Cloud', $store->network(self::ipHex('198.51.100.10'))['name'] ?? null);
        $this->assertSame('CH', $store->country(self::ipHex('192.0.2.10')));
        $this->assertTrue($store->hasCountryRanges());

        $this->assertSame(1, $store->replaceNetworks('asn', self::manyRanges(1, 'New')));
        $this->assertSame(1, $store->replaceCountries(self::manyRanges(1, 'DE', countries: true)));

        $this->assertNull($store->network(self::ipHex('192.0.2.10')));
        $this->assertSame('New', $store->network(self::ipHex('10.0.0.1'))['name'] ?? null);
        $this->assertSame('Plain Cloud', $store->network(self::ipHex('198.51.100.10'))['name'] ?? null, 'a list not imported again keeps its plain name');
        $this->assertNull($store->country(self::ipHex('192.0.2.10')));
        $this->assertSame('DE', $store->country(self::ipHex('10.0.0.1')));
        $sources = array_map(static fn (array $r): string => (string) $r['source'], $db->rawQuery('SELECT DISTINCT source FROM analytics_networks'));
        $this->assertNotContains('asn', $sources, 'the plain rows are deleted');
        $this->assertNotContains('dbip-country', $sources);
        $this->assertContains('cloud', $sources);
        $this->assertSame(3, self::networkRowCount($store));
    }

    public function test_pages_agents_bots_and_not_found_read_totals(): void
    {
        $store = $this->store();
        $this->recordMixedDay($store);
        // A second day adds to the period.
        $store->record($this->hit(['day' => '2026-12-01', 'at' => self::T0 + 86400, 'path' => '/about', 'visitor' => self::visitor('a')]));
        $store->record($this->hit(['day' => '2026-12-01', 'at' => self::T0 + 86400, 'path' => '/about', 'visitor' => self::visitor('b')]));
        $store->record($this->hit(['day' => '2026-12-01', 'at' => self::T0 + 86401, 'path' => '/about', 'visitor' => self::visitor('b')]));

        $pages = array_map(static fn (PageRow $r): array => $r->toArray(), $store->pages(self::DAY, '2026-12-01', 'visitor', null, 10, 0));
        $this->assertSame([
            ['host' => 'example.test', 'path' => '/about', 'views' => 4, 'visitors' => 3],
            ['host' => 'example.test', 'path' => '/', 'views' => 3, 'visitors' => 2],
            ['host' => 'example.test', 'path' => '/docs', 'views' => 1, 'visitors' => 1],
        ], $pages, 'a period\'s visitors of a page are its daily visitors added up');
        $this->assertSame(['/', '/docs'], array_map(static fn (PageRow $r): string => $r->path, $store->pages(self::DAY, '2026-12-01', 'visitor', null, 2, 1)), 'limit and offset');
        $this->assertSame(['/', '/about', '/llms.txt'], array_map(static fn (PageRow $r): string => $r->path, $store->pages(self::DAY, self::DAY, 'ai', 'OpenAI', 10, 0)), 'one family; ties by path');
        $this->assertSame(['/docs'], array_map(static fn (PageRow $r): string => $r->path, $store->pages(self::DAY, self::DAY, 'ai', 'Anthropic', 10, 0)));
        $this->assertSame(4, count($store->pages(self::DAY, self::DAY, 'ai', null, 10, 0)));

        $this->assertSame([
            ['family' => 'OpenAI', 'kind' => 'crawler', 'requests' => 4, 'by_kind' => ['html' => 2, 'markdown' => 0, 'llms' => 1, 'feed' => 0, 'other' => 1]],
            ['family' => 'Anthropic', 'kind' => 'user', 'requests' => 1, 'by_kind' => ['html' => 0, 'markdown' => 1, 'llms' => 0, 'feed' => 0, 'other' => 0]],
        ], array_map(static fn (AgentRow $r): array => $r->toArray(), $store->agents(self::DAY, '2026-12-01')));

        $this->assertSame([
            ['name' => 'Googlebot', 'requests' => 3],
            ['name' => '', 'requests' => 1],
            ['name' => 'Bingbot', 'requests' => 1],
        ], array_map(static fn (BotRow $r): array => $r->toArray(), $store->bots(self::DAY, '2026-12-01', 10)));
        $this->assertCount(1, $store->bots(self::DAY, self::DAY, 1));

        $this->assertSame(
            [['host' => 'example.test', 'path' => '/missing', 'views' => 2, 'visitors' => 2]],
            array_map(static fn (PageRow $r): array => $r->toArray(), $store->notFound(self::DAY, '2026-12-01', 10)),
            'visitors\' not-found pages only',
        );

        $days = $store->days(self::DAY, '2026-12-01');
        $this->assertSame([
            'day' => '2026-12-01',
            'final' => false,
            'visitors' => ['visitor' => 2, 'ai' => 0, 'bot' => 0, 'suspected' => 0],
            'visits' => ['visitor' => 2, 'ai' => 0, 'bot' => 0, 'suspected' => 0],
            'page_views' => ['visitor' => 3, 'ai' => 0, 'bot' => 0, 'suspected' => 0],
            'not_found' => 0,
        ], $days[1]->toArray());
        $this->assertSame([], $store->days('2026-11-01', '2026-11-29'));
    }

    public function test_schema_ensure_is_idempotent(): void
    {
        $db = $this->db();
        $store = new SqlAnalyticsStore($db);
        $this->assertFalse($store->ready());

        Schema::ensure($db);
        $store->record($this->hit());
        Schema::ensure($db);
        Schema::ensure($this->db(false));

        $this->assertTrue($store->ready());
        $this->assertSame(Schema::VERSION, (int) $db->rawQuery("SELECT value FROM analytics_meta WHERE name = 'schema_version'")[0]['value']);
        $this->assertSame(1, $store->days(self::DAY, self::DAY)[0]->pageViews['visitor'], 'nothing was reset');
    }

    public function test_schema_ensure_passes_over_indexes_of_a_run_that_stopped_half_way(): void
    {
        $db = $this->db();
        Schema::ensure($db);
        // A run that made the tables and indexes, then stopped before it stored the version.
        $db->execute('DELETE FROM analytics_meta WHERE name = ?', ['schema_version']);
        $this->assertSame(0, Schema::version($db));

        $this->assertTrue(Schema::ensure($db));
        $this->assertSame(Schema::VERSION, Schema::version($db));
    }

    /** @param list<array{path: string, visits: int}> $expected */
    private function assertPages(array $expected, array $rows): void
    {
        $this->assertSame($expected, array_map(static fn (array $r): array => ['path' => $r['path'], 'visits' => $r['visits']], $rows));
    }

    private function recordJourneys(SqlAnalyticsStore $store, string $day = self::DAY, int $at = self::T0): void
    {
        $a = self::visitor('a');
        $store->record($this->hit(['day' => $day, 'visitor' => $a, 'at' => $at, 'path' => '/']));
        $store->record($this->hit(['day' => $day, 'visitor' => $a, 'at' => $at + 10, 'path' => '/a']));
        $store->record($this->hit(['day' => $day, 'visitor' => $a, 'at' => $at + 20, 'path' => '/b']));
        $store->record($this->hit(['day' => $day, 'visitor' => self::visitor('b'), 'at' => $at + 30, 'path' => '/a']));
    }

    public function test_entry_and_exit_pages_of_an_open_day(): void
    {
        $store = $this->store();
        $this->recordJourneys($store);

        $this->assertPages([['path' => '/', 'visits' => 1], ['path' => '/a', 'visits' => 1]], $store->visitPages(self::DAY, self::DAY, 'entry', 10, 0));
        $this->assertPages([['path' => '/a', 'visits' => 1], ['path' => '/b', 'visits' => 1]], $store->visitPages(self::DAY, self::DAY, 'exit', 10, 0));
        $this->assertSame('example.test', $store->visitPages(self::DAY, self::DAY, 'entry', 1, 0)[0]['host']);
        $this->assertPages([['path' => '/a', 'visits' => 1]], $store->visitPages(self::DAY, self::DAY, 'entry', 1, 1));
    }

    /** SQLite compares exactly anyway: the MySQL run (SqlAnalyticsStoreMysqlTest) is the one that proves it. */
    public function test_names_that_differ_only_in_case_stay_apart_when_a_day_is_rebuilt(): void
    {
        $store = $this->store();
        $at = self::T0;
        foreach (['Examplebot', 'examplebot', 'examplebot'] as $i => $bot) {
            $store->record($this->hit(['class' => 'bot', 'botName' => $bot, 'visitor' => self::visitor(['a', 'b', 'c'][$i]), 'at' => $at++]));
        }
        foreach (['Agent', 'agent'] as $i => $family) {
            $store->record($this->hit(['class' => 'ai', 'family' => $family, 'agentKind' => 'crawler', 'visitor' => self::visitor(['d', 'e'][$i]), 'at' => $at++]));
        }
        foreach (['Safari', 'safari'] as $i => $browser) {
            $store->record($this->hit(['visitor' => self::visitor((string) ($i + 1)), 'at' => $at++, 'path' => '/p' . $i, 'browser' => $browser]));
        }
        $read = static fn (SqlAnalyticsStore $s): array => [
            array_map(static fn ($row): array => $row->toArray(), $s->bots(self::DAY, self::DAY, 10)),
            array_map(static fn ($row): array => [$row->family, $row->requests], $s->agents(self::DAY, self::DAY)),
            $s->devices(self::DAY, self::DAY, 'browser', 10),
        ];
        $counted = $read($store);

        $this->assertSame([['name' => 'examplebot', 'requests' => 2], ['name' => 'Examplebot', 'requests' => 1]], $counted[0]);
        $this->assertSame([['Agent', 1], ['agent', 1]], $counted[1]);
        $this->assertSame(1, $store->pages(self::DAY, self::DAY, 'ai', 'Agent', 10, 0)[0]->views, 'one family\'s view, not both');
        $this->assertSame([['name' => 'Safari', 'visitors' => 1], ['name' => 'safari', 'visitors' => 1]], $counted[2]);

        $store->finalise(self::DAY);
        $this->assertSame($counted, $read($store), 'the rebuilt day equals what was counted');
    }

    public function test_a_day_finalised_during_a_list_read_counts_once(): void
    {
        $store = $this->store();
        $this->recordJourneys($store);
        $store->record($this->hit(['visitor' => self::visitor('b'), 'at' => self::T0 + 40, 'device' => 'smartphone']));
        $entry = [['path' => '/', 'visits' => 1], ['path' => '/a', 'visits' => 1]];
        $devices = $store->devices(self::DAY, self::DAY, 'device', 10);

        // Another process finalises the day after a list has read the open days, before its totals read.
        foreach (['entry', 'devices'] as $list) {
            $db = $this->db(false);
            $racing = new SqlAnalyticsStore(new RacingStorage($db, 'is_final = 0', static function () use ($db): void {
                (new SqlAnalyticsStore($db))->finalise(self::DAY);
            }));
            if ($list === 'entry') {
                $this->assertPages($entry, $racing->visitPages(self::DAY, self::DAY, 'entry', 10, 0));
            } else {
                $this->assertSame($devices, $racing->devices(self::DAY, self::DAY, 'device', 10));
            }
            $this->assertNotSame([], $db->rawQuery('SELECT 1 AS f FROM analytics_days WHERE day = ? AND is_final = 1', [self::DAY]), 'the race ran');
            // Open again for the next list (its totals stay stored, as on a day finalised then read).
            $db->execute('UPDATE analytics_days SET is_final = 0 WHERE day = ?', [self::DAY]);
        }
    }

    public function test_a_second_visit_has_its_own_entry(): void
    {
        $store = $this->store();
        $a = self::visitor('a');
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0, 'path' => '/one']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 1801 + 10, 'path' => '/two']));

        $this->assertPages([['path' => '/one', 'visits' => 1], ['path' => '/two', 'visits' => 1]], $store->visitPages(self::DAY, self::DAY, 'entry', 10, 0));
        $this->assertPages([['path' => '/one', 'visits' => 1], ['path' => '/two', 'visits' => 1]], $store->visitPages(self::DAY, self::DAY, 'exit', 10, 0));
    }

    public function test_bots_and_not_found_are_left_out(): void
    {
        $store = $this->store();
        $this->recordJourneys($store);
        $pages = $store->visitPages(self::DAY, self::DAY, 'entry', 10, 0);
        $exits = $store->visitPages(self::DAY, self::DAY, 'exit', 10, 0);
        $devices = $store->devices(self::DAY, self::DAY, 'device', 10);

        $store->record($this->hit(['class' => 'ai', 'family' => 'OpenAI', 'agentKind' => 'crawler', 'visitor' => self::visitor('c'), 'at' => self::T0 + 40, 'path' => '/ai', 'device' => 'robot']));
        $store->record($this->hit(['visitor' => self::visitor('b'), 'at' => self::T0 + 50, 'path' => '/gone', 'kind' => 'not_found']));
        $store->record($this->hit(['visitor' => self::visitor('d'), 'at' => self::T0 + 60, 'path' => '/lost', 'kind' => 'not_found', 'device' => 'tablet']));

        $this->assertSame($pages, $store->visitPages(self::DAY, self::DAY, 'entry', 10, 0));
        $this->assertSame($exits, $store->visitPages(self::DAY, self::DAY, 'exit', 10, 0));
        $this->assertSame($devices, $store->devices(self::DAY, self::DAY, 'device', 10));
    }

    public function test_devices_count_distinct_visitors_and_unknown(): void
    {
        $store = $this->store();
        $a = self::visitor('a');
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0, 'device' => 'smartphone', 'browser' => 'Safari', 'os' => 'iOS']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 5, 'path' => '/x', 'device' => 'smartphone', 'browser' => 'Safari', 'os' => 'iOS']));
        $store->record($this->hit(['visitor' => self::visitor('b'), 'at' => self::T0 + 9, 'device' => null, 'browser' => null, 'os' => null]));

        $expected = [['name' => 'smartphone', 'visitors' => 1], ['name' => 'unknown', 'visitors' => 1]];
        $this->assertSame($expected, $store->devices(self::DAY, self::DAY, 'device', 10));
        $this->assertSame([['name' => 'Safari', 'visitors' => 1], ['name' => 'unknown', 'visitors' => 1]], $store->devices(self::DAY, self::DAY, 'browser', 10));
        $this->assertSame([['name' => 'iOS', 'visitors' => 1], ['name' => 'unknown', 'visitors' => 1]], $store->devices(self::DAY, self::DAY, 'os', 10));
        $this->assertSame([['name' => 'smartphone', 'visitors' => 1]], $store->devices(self::DAY, self::DAY, 'device', 1));
    }

    public function test_a_final_day_reads_its_totals_after_the_raw_rows_are_pruned(): void
    {
        $store = $this->store();
        $this->recordJourneys($store);
        $store->record($this->hit(['visitor' => self::visitor('b'), 'at' => self::T0 + 40, 'path' => '/z', 'device' => 'tablet']));
        $open = [
            $store->visitPages(self::DAY, self::DAY, 'entry', 10, 0),
            $store->visitPages(self::DAY, self::DAY, 'exit', 10, 0),
            $store->devices(self::DAY, self::DAY, 'device', 10),
        ];

        $store->finalise(self::DAY);
        $this->assertGreaterThan(0, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_visit_page_days')[0]['n']);
        $store->pruneRawRows('2026-12-01');

        $this->assertSame([], $this->db(false)->rawQuery('SELECT 1 FROM analytics_hits'));
        $this->assertSame($open, [
            $store->visitPages(self::DAY, self::DAY, 'entry', 10, 0),
            $store->visitPages(self::DAY, self::DAY, 'exit', 10, 0),
            $store->devices(self::DAY, self::DAY, 'device', 10),
        ]);
        $this->assertNotSame([], $open[0]);
    }

    public function test_a_period_adds_final_and_open_days(): void
    {
        $store = $this->store();
        $this->recordJourneys($store);
        $store->finalise(self::DAY);
        $this->recordJourneys($store, '2026-12-01', self::T0 + 86400);

        $this->assertPages([['path' => '/', 'visits' => 2], ['path' => '/a', 'visits' => 2]], $store->visitPages(self::DAY, '2026-12-01', 'entry', 10, 0));
        $this->assertPages([['path' => '/a', 'visits' => 2], ['path' => '/b', 'visits' => 2]], $store->visitPages(self::DAY, '2026-12-01', 'exit', 10, 0));
        $this->assertSame([['name' => 'desktop', 'visitors' => 4]], $store->devices(self::DAY, '2026-12-01', 'device', 10));
        $this->assertPages([['path' => '/', 'visits' => 1], ['path' => '/a', 'visits' => 1]], $store->visitPages('2026-12-01', '2026-12-01', 'entry', 10, 0));
    }

    /** Two final days that still have their raw rows and one open day: each day counts once. */
    public function test_final_days_with_raw_rows_are_not_counted_twice(): void
    {
        $store = $this->store();
        $this->recordJourneys($store, '2026-11-28', self::T0 - 2 * 86400);
        $this->recordJourneys($store, '2026-11-29', self::T0 - 86400);
        $store->finalise('2026-11-28');
        $store->finalise('2026-11-29');
        $this->recordJourneys($store, self::DAY, self::T0);
        $this->assertTrue($store->hasRawRows('2026-11-28'));

        $this->assertPages([['path' => '/', 'visits' => 3], ['path' => '/a', 'visits' => 3]], $store->visitPages('2026-11-28', self::DAY, 'entry', 10, 0));
        $this->assertPages([['path' => '/a', 'visits' => 3], ['path' => '/b', 'visits' => 3]], $store->visitPages('2026-11-28', self::DAY, 'exit', 10, 0));
        $this->assertSame([['name' => 'desktop', 'visitors' => 6]], $store->devices('2026-11-28', self::DAY, 'device', 10));
        $this->assertPages([['path' => '/', 'visits' => 2], ['path' => '/a', 'visits' => 2]], $store->visitPages('2026-11-28', '2026-11-29', 'entry', 10, 0));
    }

    public function test_schema_1_upgrades_to_the_current_version(): void
    {
        $db = $this->db();
        $version1 = [
            'analytics_meta' => 'name VARCHAR(64) NOT NULL PRIMARY KEY, value VARCHAR(255) NOT NULL',
            'analytics_days' => 'day VARCHAR(10) NOT NULL PRIMARY KEY, is_final SMALLINT NOT NULL, not_found INT NOT NULL',
        ];
        foreach ($version1 as $table => $columns) {
            $db->execute("CREATE TABLE {$table} ({$columns})");
        }
        $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?)', ['schema_version', '1']);

        $this->assertSame(1, Schema::version($db));
        $this->assertTrue(Schema::ensure($db));
        $this->assertFalse(Schema::ensure($db));
        $this->assertSame(Schema::VERSION, Schema::version($db));
        $this->assertSame([], $db->rawQuery('SELECT * FROM analytics_visit_page_days'));
        $this->assertSame([], $db->rawQuery('SELECT * FROM analytics_device_days'));
        $this->assertSame([], (new SqlAnalyticsStore($db))->visitPages(self::DAY, self::DAY, 'entry', 10, 0));
    }

    public function test_record_keeps_the_given_id_and_new_facts(): void
    {
        $store = $this->store();
        $id = str_repeat('a', 32);
        $store->record($this->hit(['id' => $id, 'sameSiteReferrer' => true, 'script' => true]));
        $store->record($this->hit(['at' => self::T0 + 5, 'path' => '/b']));

        $rows = iterator_to_array($store->rawRows(self::DAY), false);

        $this->assertCount(2, $rows);
        $this->assertSame($id, $rows[0]['id']);
        $this->assertTrue($rows[0]['sameSite']);
        $this->assertTrue($rows[0]['script']);
        $this->assertNull($rows[0]['leftMs']);
        $this->assertNull($rows[0]['engaged']);
        $this->assertNotSame($id, $rows[1]['id'], 'a hit without an id gets one made');
        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $rows[1]['id']));
        $this->assertNull($rows[1]['sameSite']);
        $this->assertFalse($rows[1]['script']);
    }

    public function test_a_given_id_that_is_not_hex_is_replaced(): void
    {
        $store = $this->store();
        $store->record($this->hit(['id' => 'not-an-id']));

        $rows = iterator_to_array($store->rawRows(self::DAY), false);

        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $rows[0]['id']));
    }

    public function test_beacon_writes_once_and_only_its_own_columns(): void
    {
        $store = $this->store();
        $id = str_repeat('b', 32);
        $store->record($this->hit(['id' => $id, 'script' => true, 'class' => 'bot', 'botName' => 'X', 'signals' => ['ua:x'], 'path' => '/p']));
        $before = iterator_to_array($store->rawRows(self::DAY), false)[0];

        $this->assertTrue($store->beacon($id, 4200, true));
        $after = iterator_to_array($store->rawRows(self::DAY), false)[0];
        $this->assertSame(4200, $after['leftMs']);
        $this->assertTrue($after['engaged']);

        $this->assertFalse($store->beacon($id, 9, false));
        $again = iterator_to_array($store->rawRows(self::DAY), false)[0];
        $this->assertSame(4200, $again['leftMs']);
        $this->assertTrue($again['engaged']);

        unset($before['leftMs'], $before['engaged'], $again['leftMs'], $again['engaged']);
        $this->assertSame($before, $again);
    }

    public function test_beacon_refuses_unknown_rows_rows_without_script_and_final_days(): void
    {
        $store = $this->store();
        $plain = str_repeat('c', 32);
        $late = str_repeat('d', 32);
        $store->record($this->hit(['id' => $plain, 'script' => false]));
        $store->record($this->hit(['id' => $late, 'script' => true, 'day' => '2026-11-29', 'at' => self::T0 - 86400]));
        $store->finalise('2026-11-29');

        $this->assertFalse($store->beacon(str_repeat('e', 32), 100, true), 'unknown id');
        $this->assertFalse($store->beacon($plain, 100, true), 'no script');
        $this->assertFalse($store->beacon($late, 100, true), 'final day');
        $this->assertNull(iterator_to_array($store->rawRows(self::DAY), false)[0]['leftMs']);
        $this->assertNull(iterator_to_array($store->rawRows('2026-11-29'), false)[0]['leftMs']);
    }

    public function test_raw_rows_are_ordered_by_visitor_then_time(): void
    {
        $store = $this->store();
        $store->record($this->hit(['visitor' => self::visitor('b'), 'at' => self::T0, 'path' => '/b1']));
        $store->record($this->hit(['visitor' => self::visitor('a'), 'at' => self::T0 + 20, 'path' => '/a2']));
        $store->record($this->hit(['visitor' => self::visitor('a'), 'at' => self::T0 + 10, 'path' => '/a1']));

        $paths = array_column(iterator_to_array($store->rawRows(self::DAY), false), 'path');

        $this->assertSame(['/a1', '/a2', '/b1'], $paths);
    }

    public function test_raw_rows_read_in_batches_without_loss(): void
    {
        $store = $this->store();
        for ($i = 0; $i < 450; $i++) {
            $store->record($this->hit(['visitor' => self::visitor('a'), 'at' => self::T0 + $i, 'path' => '/p' . $i]));
        }

        $rows = iterator_to_array($store->rawRows(self::DAY), false);

        $this->assertCount(450, $rows);
        $this->assertCount(450, array_unique(array_column($rows, 'id')));
        $this->assertSame('/p0', $rows[0]['path']);
        $this->assertSame('/p449', $rows[449]['path']);
    }

    public function test_the_reclassifier_sees_the_new_facts(): void
    {
        $store = $this->store();
        $store->record($this->hit(['id' => str_repeat('f', 32), 'script' => true, 'sameSiteReferrer' => false]));
        $seen = [];

        $store->rebuild(self::DAY, static function (array $row) use (&$seen): array {
            $seen = $row;

            return ['class' => $row['class'], 'family' => null, 'agentKind' => null, 'botName' => null, 'signals' => []];
        });

        $this->assertFalse($seen['sameSite']);
        $this->assertTrue($seen['script']);
        $this->assertArrayHasKey('leftMs', $seen);
        $this->assertArrayHasKey('engaged', $seen);
    }

    /** A page view of $visitor at $at (seconds after $base) that was sent with the script; $leftMs null: no beacon. */
    private function measured(SqlAnalyticsStore $store, string $visitor, int $at, string $path, ?int $leftMs, bool $engaged = false, string $day = self::DAY, int $base = self::T0): void
    {
        $id = bin2hex(random_bytes(16));
        $store->record($this->hit(['id' => $id, 'script' => true, 'day' => $day, 'visitor' => self::visitor($visitor), 'at' => $base + $at, 'path' => $path]));
        if ($leftMs !== null) {
            $this->assertTrue($store->beacon($id, $leftMs, $engaged));
        }
    }

    private function recordEngagement(SqlAnalyticsStore $store, string $day = self::DAY, int $base = self::T0): void
    {
        // a: measured visit of two pages, 3000 + 5000 ms.
        $this->measured($store, 'a', 0, '/', 3000, true, $day, $base);
        $this->measured($store, 'a', 10, '/x', 5000, true, $day, $base);
        // b: measured one-page visit nobody engaged with: a bounce, 700 ms.
        $this->measured($store, 'b', 0, '/', 700, false, $day, $base);
        // c: a one-page visit whose page never reported: not measured.
        $this->measured($store, 'c', 0, '/', null, false, $day, $base);
        // d: measured one-page visit that was engaged: no bounce, 1200 ms.
        $this->measured($store, 'd', 0, '/', 1200, true, $day, $base);
        // e: a bot with a beacon never counts.
        $id = bin2hex(random_bytes(16));
        $store->record($this->hit(['id' => $id, 'script' => true, 'day' => $day, 'class' => 'bot', 'botName' => 'X', 'visitor' => self::visitor('e'), 'at' => $base]));
        $store->beacon($id, 99999, false);
    }

    public function test_engagement_counts_measured_visits_bounces_and_duration(): void
    {
        $store = $this->store();
        $this->recordEngagement($store);

        $this->assertSame(['measured_visits' => 3, 'bounces' => 1, 'duration_ms' => 3000 + 5000 + 700 + 1200], $store->engagement(self::DAY, self::DAY));
        $this->assertSame(['measured_visits' => 0, 'bounces' => 0, 'duration_ms' => 0], $store->engagement('2026-12-01', '2026-12-05'));
    }

    public function test_a_second_visit_of_a_visitor_is_measured_on_its_own(): void
    {
        $store = $this->store();
        $this->measured($store, 'a', 0, '/', 1000, true);
        $this->measured($store, 'a', 4000, '/', 400, false);

        $this->assertSame(['measured_visits' => 2, 'bounces' => 1, 'duration_ms' => 1400], $store->engagement(self::DAY, self::DAY));
    }

    public function test_engagement_is_the_same_before_and_after_finalise(): void
    {
        $store = $this->store();
        $this->recordEngagement($store);
        $open = $store->engagement(self::DAY, self::DAY);
        $store->finalise(self::DAY);

        $this->assertSame($open, $store->engagement(self::DAY, self::DAY));
        $store->pruneRawRows('2026-12-01');
        $this->assertSame($open, $store->engagement(self::DAY, self::DAY), 'read from the totals once the raw rows are gone');
        $day = $store->db()->rawQuery('SELECT measured_visits, bounces, duration_ms FROM analytics_days WHERE day = ?', [self::DAY])[0];
        $this->assertSame([3, 1, 9900], [(int) $day['measured_visits'], (int) $day['bounces'], (int) $day['duration_ms']]);
    }

    public function test_engagement_adds_final_and_open_days_once(): void
    {
        $store = $this->store();
        $this->recordEngagement($store, '2026-11-29', self::T0 - 86400);
        $store->finalise('2026-11-29');
        $this->recordEngagement($store);

        $this->assertSame(['measured_visits' => 6, 'bounces' => 2, 'duration_ms' => 19800], $store->engagement('2026-11-29', self::DAY));
    }

    public function test_rebuilding_a_final_day_keeps_it_final_and_fills_engagement_and_signal_groups(): void
    {
        $store = $this->store();
        $this->recordEngagement($store);
        $this->recordSuspects($store);
        $engagement = $store->engagement(self::DAY, self::DAY);
        $groups = $store->signalGroups(self::DAY, self::DAY);
        $this->assertGreaterThan(0, $engagement['measured_visits']);
        $store->finalise(self::DAY);
        // The day as an older release left it: final, without engagement or signal-group totals.
        $store->db()->execute('UPDATE analytics_days SET measured_visits = 0, bounces = 0, duration_ms = 0 WHERE day = ?', [self::DAY]);
        $store->db()->execute('DELETE FROM analytics_signal_days WHERE day = ?', [self::DAY]);
        $this->assertSame(0, array_sum($store->signalGroups(self::DAY, self::DAY)));

        $store->rebuild(self::DAY);

        $this->assertTrue($store->days(self::DAY, self::DAY)[0]->final, 'a rebuilt final day stays final');
        $this->assertSame($engagement, $store->engagement(self::DAY, self::DAY));
        $this->assertSame($groups, $store->signalGroups(self::DAY, self::DAY));
    }

    /** @param list<string> $signals */
    private function suspected(SqlAnalyticsStore $store, string $visitor, array $signals, string $class = 'suspected', string $kind = 'html', string $day = self::DAY, int $base = self::T0): void
    {
        $store->record($this->hit(['day' => $day, 'class' => $class, 'kind' => $kind, 'visitor' => self::visitor($visitor), 'at' => $base + random_int(0, 50), 'path' => '/' . bin2hex(random_bytes(2)), 'signals' => $signals]));
    }

    private function recordSuspects(SqlAnalyticsStore $store, string $day = self::DAY, int $base = self::T0): void
    {
        $this->suspected($store, '1', ['net:dc:Example Cloud', 'hdr:no-lang'], day: $day, base: $base);
        $this->suspected($store, '1', ['ua:lib'], day: $day, base: $base);
        $this->suspected($store, '2', ['beh:volume', 'beh:no_script', 'ua:short'], day: $day, base: $base);
        $this->suspected($store, '2', ['beh:swarm'], kind: 'not_found', day: $day, base: $base);
        $this->suspected($store, '3', ['net:dc:Example Cloud', 'hdr:no-lang'], class: 'visitor', day: $day, base: $base);
        $this->suspected($store, '4', ['net:dc:Example Cloud'], class: 'bot', day: $day, base: $base);
    }

    public function test_signal_groups_count_suspected_page_views_per_group(): void
    {
        $store = $this->store();
        $this->recordSuspects($store);

        $this->assertSame(
            ['datacenter' => 1, 'headers' => 1, 'user_agent' => 2, 'volume' => 1, 'timing' => 0, 'crawl' => 0, 'no_script' => 1, 'swarm' => 0, 'burst' => 0],
            $store->signalGroups(self::DAY, self::DAY),
        );
        $none = $store->signalGroups('2026-12-01', '2026-12-02');
        $this->assertSame(array_keys(SignalGroups::GROUPS), array_keys($none));
        $this->assertSame(0, array_sum($none));
    }

    public function test_signal_groups_same_before_and_after_finalise(): void
    {
        $store = $this->store();
        $this->recordSuspects($store);
        $open = $store->signalGroups(self::DAY, self::DAY);
        $store->finalise(self::DAY);

        $this->assertSame($open, $store->signalGroups(self::DAY, self::DAY));
        $store->pruneRawRows('2026-12-01');
        $this->assertSame($open, $store->signalGroups(self::DAY, self::DAY));

        $this->recordSuspects($store, '2026-12-01', self::T0 + 86400);
        $this->assertSame(4, $store->signalGroups(self::DAY, '2026-12-01')['user_agent'], 'a final day from totals plus an open day from raw rows');
    }

    /** A version 2 database with rows upgrades to 3 without losing a row; the new columns read empty. */
    public function test_a_version_2_database_with_rows_upgrades_without_loss(): void
    {
        $db = $this->db();
        foreach (SchemaUpgradeTest::V2 as $table => $columns) {
            $db->execute("CREATE TABLE {$table} ({$columns})");
        }
        $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?)', ['schema_version', '2']);
        $db->execute('INSERT INTO analytics_days (day, is_final, not_found) VALUES (?, ?, ?)', [self::DAY, 0, 0]);
        foreach (['1', '2', '3'] as $n) {
            $db->execute(
                'INSERT INTO analytics_hits (id, day, ts, host, path, page_key, query_string, kind, visitor, visit_no, class, signals, user_agent) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [str_repeat($n, 32), self::DAY, self::T0, 'example.test', '/', str_repeat('k', 32), '', 'html', str_repeat('a', 32), 1, 'visitor', '[]', 'UA'],
            );
        }

        $this->assertSame(2, Schema::version($db));
        $this->assertTrue(Schema::ensure($db));
        $this->assertFalse(Schema::ensure($db));
        $this->assertSame(Schema::VERSION, Schema::version($db));

        $rows = $db->rawQuery('SELECT same_site_ref, script, left_ms, engaged FROM analytics_hits');
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertNull($row['same_site_ref']);
            $this->assertSame(0, (int) $row['script']);
            $this->assertNull($row['left_ms']);
            $this->assertNull($row['engaged']);
        }
        $day = $db->rawQuery('SELECT measured_visits, bounces, duration_ms FROM analytics_days')[0];
        $this->assertSame([0, 0, 0], [(int) $day['measured_visits'], (int) $day['bounces'], (int) $day['duration_ms']]);
        $this->assertSame([], $db->rawQuery('SELECT * FROM analytics_signal_days'));
        $store = new SqlAnalyticsStore($db);
        $this->assertSame(['measured_visits' => 0, 'bounces' => 0, 'duration_ms' => 0], $store->engagement(self::DAY, self::DAY));
        $this->assertCount(3, iterator_to_array($store->rawRows(self::DAY), false));
    }

    /** @return list<array{name: string, visitors: int, visits: int}> */
    private function dimension(SqlAnalyticsStore $store, string $dimension, string $from = self::DAY, string $to = self::DAY): array
    {
        return $store->dimension($from, $to, $dimension, 50, 0);
    }

    /** @return array<string, list<array{name: string, visitors: int, visits: int}>> */
    private function allDimensions(SqlAnalyticsStore $store): array
    {
        $out = [];
        foreach (Dimensions::NAMES as $dimension) {
            $out[$dimension] = $this->dimension($store, $dimension);
        }

        return $out;
    }

    /** Review focus 1: a later page view's referrer never changes where the visit came from. */
    public function test_source_comes_from_the_first_page_view_of_the_visit(): void
    {
        $store = $this->store();
        $a = self::visitor('a');
        // Visit 1: first view without a referrer, the second from Google.
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0, 'source' => '(direct)']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 60, 'path' => '/b', 'referrer' => 'www.google.ch/', 'sameSiteReferrer' => false, 'source' => 'Google']));
        // Visit 2, 40 minutes later: from t.co.
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 60 + 2400, 'referrer' => 't.co/x', 'sameSiteReferrer' => false, 'source' => 'X']));
        // Visit 3, 40 minutes later: a same-site referrer is never a source or a referrer.
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 60 + 4800, 'referrer' => 'example.test/b', 'sameSiteReferrer' => true, 'source' => '(direct)']));

        $this->assertSame([
            ['name' => '(direct)', 'visitors' => 1, 'visits' => 2],
            ['name' => 'X', 'visitors' => 1, 'visits' => 1],
        ], $this->dimension($store, 'source'));
        $this->assertSame([['name' => 't.co/x', 'visitors' => 1, 'visits' => 1]], $this->dimension($store, 'referrer'));
    }

    public function test_dimensions_count_visitor_class_only(): void
    {
        $store = $this->store();
        $store->record($this->hit(['visitor' => self::visitor('a'), 'source' => '(direct)', 'country' => 'CH']));
        $store->record($this->hit(['visitor' => self::visitor('b'), 'class' => 'bot', 'botName' => 'Spam', 'source' => 'Google', 'referrer' => 'google.com/', 'utmCampaign' => 'x', 'country' => 'US']));
        $store->record($this->hit(['visitor' => self::visitor('c'), 'class' => 'suspected', 'source' => 'Google', 'referrer' => 'google.com/', 'utmCampaign' => 'x', 'country' => 'US']));
        $store->record($this->hit(['visitor' => self::visitor('d'), 'kind' => 'not_found', 'source' => 'Bing', 'country' => 'DE']));

        $expected = [
            'source' => [['name' => '(direct)', 'visitors' => 1, 'visits' => 1]],
            'referrer' => [], 'utm_medium' => [], 'utm_campaign' => [], 'utm_content' => [], 'utm_term' => [],
            'country' => [['name' => 'CH', 'visitors' => 1, 'visits' => 1]],
        ];
        $this->assertSame($expected, $this->allDimensions($store));
        $store->finalise(self::DAY);
        $this->assertSame($expected, $this->allDimensions($store));
    }

    /** A day of sources, campaigns and countries, for the open and final reads. */
    private function recordSources(SqlAnalyticsStore $store, string $day = self::DAY, int $base = self::T0): void
    {
        $campaign = ['source' => 'news', 'utmMedium' => 'email', 'utmCampaign' => 'winter', 'utmContent' => 'top', 'utmTerm' => 'dice'];
        $store->record($this->hit(['day' => $day, 'visitor' => self::visitor('a'), 'at' => $base, 'country' => 'CH', ...$campaign]));
        $store->record($this->hit(['day' => $day, 'visitor' => self::visitor('a'), 'at' => $base + 3000, 'country' => 'CH', 'source' => 'Google', 'referrer' => 'www.google.ch/']));
        $store->record($this->hit(['day' => $day, 'visitor' => self::visitor('b'), 'at' => $base + 10, 'country' => 'DE', 'source' => 'Google', 'referrer' => 'google.de/']));
        $store->record($this->hit(['day' => $day, 'visitor' => self::visitor('c'), 'at' => $base + 20, 'source' => null]));
        $store->record($this->hit(['day' => $day, 'visitor' => self::visitor('d'), 'at' => $base + 30, 'source' => '(direct)', 'country' => 'CH']));
    }

    public function test_dimension_totals_match_open_day_reads_after_finalise(): void
    {
        $store = $this->store();
        $this->recordSources($store);
        $open = $this->allDimensions($store);

        $this->assertSame([
            ['name' => 'Google', 'visitors' => 2, 'visits' => 2],
            ['name' => '(direct)', 'visitors' => 1, 'visits' => 1],
            ['name' => '(not recorded)', 'visitors' => 1, 'visits' => 1],
            ['name' => 'news', 'visitors' => 1, 'visits' => 1],
        ], $open['source']);
        $this->assertSame([
            ['name' => 'CH', 'visitors' => 2, 'visits' => 3],
            ['name' => 'DE', 'visitors' => 1, 'visits' => 1],
            ['name' => 'unknown', 'visitors' => 1, 'visits' => 1],
        ], $open['country']);

        $store->finalise(self::DAY);
        $this->assertGreaterThan(0, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_dimension_days')[0]['n']);
        $this->assertSame($open, $this->allDimensions($store));
        $store->pruneRawRows('2026-12-01');
        $this->assertSame($open, $this->allDimensions($store), 'a final day reads its stored totals');

        // A period adds a final day and an open one; offset and limit page through it.
        $this->recordSources($store, '2026-12-01', self::T0 + 86400);
        $this->assertSame(
            [['name' => 'Google', 'visitors' => 4, 'visits' => 4], ['name' => '(direct)', 'visitors' => 2, 'visits' => 2]],
            $store->dimension(self::DAY, '2026-12-01', 'source', 2, 0),
        );
        $this->assertSame(
            [['name' => '(not recorded)', 'visitors' => 2, 'visits' => 2]],
            $store->dimension(self::DAY, '2026-12-01', 'source', 1, 2),
        );
    }

    public function test_campaign_dimensions_list_only_visits_with_a_value(): void
    {
        $store = $this->store();
        $store->record($this->hit(['visitor' => self::visitor('a'), 'source' => 'news', 'utmMedium' => 'email', 'utmCampaign' => 'winter']));
        $store->record($this->hit(['visitor' => self::visitor('b'), 'source' => '(direct)']));
        // A campaign on a later page view of the visit is not the visit's.
        $store->record($this->hit(['visitor' => self::visitor('b'), 'at' => self::T0 + 60, 'source' => 'other', 'utmCampaign' => 'later', 'utmTerm' => 'later']));

        $this->assertSame([['name' => 'email', 'visitors' => 1, 'visits' => 1]], $this->dimension($store, 'utm_medium'));
        $this->assertSame([['name' => 'winter', 'visitors' => 1, 'visits' => 1]], $this->dimension($store, 'utm_campaign'));
        $this->assertSame([], $this->dimension($store, 'utm_content'));
        $this->assertSame([], $this->dimension($store, 'utm_term'));
        $this->assertSame([], $this->dimension($store, 'referrer'));
    }

    public function test_country_counts_each_visitor_day_by_its_first_page_view(): void
    {
        $store = $this->store();
        $store->record($this->hit(['visitor' => self::visitor('a'), 'country' => 'CH']));
        $store->record($this->hit(['visitor' => self::visitor('a'), 'at' => self::T0 + 3000, 'country' => 'DE']));

        $this->assertSame([['name' => 'CH', 'visitors' => 1, 'visits' => 2]], $this->dimension($store, 'country'));
    }

    public function test_unknown_dimension_is_rejected(): void
    {
        $store = $this->store();

        $this->expectException(\InvalidArgumentException::class);
        $store->dimension(self::DAY, self::DAY, 'device', 10, 0);
    }

    public function test_rescore_backfills_source_of_old_rows(): void
    {
        $store = $this->store();
        $store->record($this->hit(['query' => 'utm_campaign=spring&utm_source=x']));
        $store->record($this->hit(['at' => self::T0 + 5000, 'referrer' => 'www.google.ch/', 'sameSiteReferrer' => false]));
        $this->assertSame([['name' => '(not recorded)', 'visitors' => 1, 'visits' => 2]], $this->dimension($store, 'source'));

        $classifier = new StoredRowClassifier(new Classifier(new AiAgents()), new DatacenterNames(), new Sources());
        $store->rebuild(self::DAY, $classifier->values(...));

        $rows = iterator_to_array($store->rawRows(self::DAY), false);
        $this->assertSame(['x', 'Google'], array_column($rows, 'source'));
        $this->assertSame(['spring', null], array_column($rows, 'utmCampaign'));
        $this->assertSame([null, null], array_column($rows, 'utmMedium'));
        $this->assertSame(
            [['name' => 'Google', 'visitors' => 1, 'visits' => 1], ['name' => 'x', 'visitors' => 1, 'visits' => 1]],
            $this->dimension($store, 'source'),
        );
    }

    /** A version 3 database (0.106) with rows upgrades to 4 without losing a row; the new columns read empty. */
    public function test_schema_3_database_upgrades_to_4_without_losing_rows(): void
    {
        $db = $this->db();
        foreach (SchemaUpgradeTest::V3 as $table => $columns) {
            $db->execute("CREATE TABLE {$table} ({$columns})");
        }
        $db->execute('INSERT INTO analytics_meta (name, value) VALUES (?, ?)', ['schema_version', '3']);
        $db->execute('INSERT INTO analytics_days (day, is_final, not_found) VALUES (?, ?, ?)', [self::DAY, 0, 0]);
        foreach (['1', '2', '3'] as $n) {
            $db->execute(
                'INSERT INTO analytics_hits (id, day, ts, host, path, page_key, query_string, kind, visitor, visit_no, class, signals, user_agent, script) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [str_repeat($n, 32), self::DAY, self::T0 + (int) $n, 'example.test', '/', str_repeat('k', 32), '', 'html', str_repeat('a', 32), 1, 'visitor', '[]', 'UA', 1],
            );
        }

        $this->assertSame(3, Schema::version($db));
        $this->assertTrue(Schema::ensure($db));
        $this->assertFalse(Schema::ensure($db), 'a second run finds it current');
        $this->assertSame(4, Schema::version($db));

        $rows = $db->rawQuery('SELECT source, utm_medium, utm_campaign, utm_content, utm_term, country, script FROM analytics_hits');
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame([null, null, null, null, null, null], [$row['source'], $row['utm_medium'], $row['utm_campaign'], $row['utm_content'], $row['utm_term'], $row['country']]);
            $this->assertSame(1, (int) $row['script']);
        }
        foreach (['analytics_dimension_days', 'analytics_events', 'analytics_event_days'] as $table) {
            $this->assertSame([], $db->rawQuery("SELECT * FROM {$table}"), $table);
        }
        $store = new SqlAnalyticsStore($db);
        $this->assertSame([['name' => '(not recorded)', 'visitors' => 1, 'visits' => 1]], $store->dimension(self::DAY, self::DAY, 'source', 10, 0));
        $this->assertSame([], $store->dimension(self::DAY, self::DAY, 'country', 10, 0), 'no country was looked up that day: no fake "unknown"');
        $store->finalise(self::DAY);
        $this->assertSame([['name' => '(not recorded)', 'visitors' => 1, 'visits' => 1]], $store->dimension(self::DAY, self::DAY, 'source', 10, 0));
        $this->assertSame([], $store->dimension(self::DAY, self::DAY, 'country', 10, 0));
    }

    /**
     * After the upgrade, migrate rebuilds the final days that still have raw rows: a day none of
     * whose rows carries a country (recorded before countries were looked up) gets no country
     * totals, open or final, rebuilt or not; a day with countries still counts its visitors
     * without one as "unknown".
     */
    public function test_a_day_without_any_country_has_no_country_totals(): void
    {
        $store = $this->store();
        $old = '2026-11-28';
        $store->record($this->hit(['day' => $old, 'at' => self::T0 - 2 * 86400, 'visitor' => self::visitor('a')]));
        $store->record($this->hit(['day' => $old, 'at' => self::T0 - 2 * 86400, 'visitor' => self::visitor('b'), 'class' => 'bot', 'botName' => 'Spam']));
        $store->record($this->hit(['visitor' => self::visitor('c'), 'country' => 'CH']));
        $store->record($this->hit(['visitor' => self::visitor('d')]));
        $both = static fn (): array => $store->dimension($old, self::DAY, 'country', 10, 0);
        $expected = [['name' => 'CH', 'visitors' => 1, 'visits' => 1], ['name' => 'unknown', 'visitors' => 1, 'visits' => 1]];

        $this->assertSame($expected, $both(), 'open days');
        $store->finalise($old);
        $store->rebuild($old);
        $this->assertSame($expected, $both(), 'the old day final and rebuilt');
        $this->assertSame([], $store->db()->rawQuery("SELECT name FROM analytics_dimension_days WHERE dimension = 'country' AND day = ?", [$old]));
        $store->finalise(self::DAY);
        $this->assertSame($expected, $both(), 'both final');
        $this->assertSame(self::DAY, $store->firstCountryDay());
    }

    public function test_events_tables_take_rows_on_both_databases(): void
    {
        $db = $this->store()->db();
        $db->execute(
            'INSERT INTO analytics_events (id, day, ts, page_view_id, visitor, class, signals, origin, name, props) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [str_repeat('e', 32), self::DAY, self::T0, null, str_repeat('a', 32), 'visitor', '[]', 'app', 'signup', '{}'],
        );
        $db->execute(
            'INSERT INTO analytics_event_days (id, day, name, property, value, count, visitors) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [str_repeat('f', 32), self::DAY, 'signup', '', '', 1, 1],
        );

        $this->assertSame('signup', $db->rawQuery('SELECT name FROM analytics_events')[0]['name']);
        $this->assertSame(1, (int) $db->rawQuery('SELECT count FROM analytics_event_days')[0]['count']);
    }

    /** @param array<string, mixed> $with */
    private function event(array $with = []): EventHit
    {
        return new EventHit(
            day: $with['day'] ?? self::DAY,
            at: $with['at'] ?? self::T0,
            visitor: $with['visitor'] ?? self::visitor('a'),
            class: $with['class'] ?? 'visitor',
            signals: $with['signals'] ?? [],
            origin: $with['origin'] ?? 'app',
            name: $with['name'] ?? 'signup',
            properties: $with['properties'] ?? [],
            pageViewId: $with['pageViewId'] ?? null,
            id: $with['id'] ?? null,
        );
    }

    /** @return array{events: list<array<string, mixed>>, properties: array<string, list<array<string, mixed>>>} */
    private function readEvents(SqlAnalyticsStore $store, string $from = self::DAY, string $to = self::DAY): array
    {
        $events = $store->events($from, $to, 50, 0);
        $properties = [];
        foreach ($events as $row) {
            $properties[$row['name']] = $store->eventProperties($from, $to, $row['name'], 50, 0);
        }

        return ['events' => $events, 'properties' => $properties];
    }

    private function recordEvents(SqlAnalyticsStore $store, string $day = self::DAY, int $base = self::T0): void
    {
        // Visitor a has a page view; b has none (its events keep their own class); c is a bot.
        $store->record($this->hit(['day' => $day, 'at' => $base, 'visitor' => self::visitor('a')]));
        $this->assertTrue($store->recordEvent($this->event(['day' => $day, 'at' => $base + 10, 'visitor' => self::visitor('a'), 'properties' => ['plan' => 'pro']])));
        $this->assertTrue($store->recordEvent($this->event(['day' => $day, 'at' => $base + 20, 'visitor' => self::visitor('a'), 'properties' => ['plan' => 'pro', 'step' => 'Zürich']])));
        $this->assertTrue($store->recordEvent($this->event(['day' => $day, 'at' => $base + 30, 'visitor' => self::visitor('a'), 'name' => 'newsletter'])));
        $this->assertTrue($store->recordEvent($this->event(['day' => $day, 'at' => $base + 40, 'visitor' => self::visitor('b'), 'properties' => ['plan' => 'free']])));
        $this->assertTrue($store->recordEvent($this->event(['day' => $day, 'at' => $base + 50, 'visitor' => self::visitor('c'), 'class' => 'bot', 'signals' => ['ua:lib'], 'properties' => ['plan' => 'pro']])));
    }

    public function test_event_totals_per_name_and_property_match_open_reads_after_finalise(): void
    {
        $store = $this->store();
        $this->assertInstanceOf(EventStore::class, $store);
        $this->recordEvents($store);
        $open = $this->readEvents($store);

        $this->assertSame([
            ['name' => 'signup', 'count' => 3, 'visitors' => 2],
            ['name' => 'newsletter', 'count' => 1, 'visitors' => 1],
        ], $open['events'], 'class visitor only, most first');
        $this->assertSame([
            ['property' => 'plan', 'value' => 'pro', 'count' => 2, 'visitors' => 1],
            ['property' => 'plan', 'value' => 'free', 'count' => 1, 'visitors' => 1],
            ['property' => 'step', 'value' => 'Zürich', 'count' => 1, 'visitors' => 1],
        ], $open['properties']['signup']);
        $this->assertSame([], $open['properties']['newsletter']);

        $store->finalise(self::DAY);
        $this->assertGreaterThan(0, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_event_days')[0]['n']);
        $this->assertSame($open, $this->readEvents($store));
        $store->pruneRawRows('2026-12-01');
        $this->assertSame(0, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_events')[0]['n']);
        $this->assertSame($open, $this->readEvents($store), 'a final day reads its stored totals');
        $this->assertFalse($store->recordEvent($this->event(['at' => self::T0 + 60])), 'a final day takes no event');

        // A period adds a final day and an open one; visitors count once per day; limit and offset page.
        $this->recordEvents($store, '2026-12-01', self::T0 + 86400);
        $this->assertSame([['name' => 'signup', 'count' => 6, 'visitors' => 4]], $store->events(self::DAY, '2026-12-01', 1, 0));
        $this->assertSame([['name' => 'newsletter', 'count' => 2, 'visitors' => 2]], $store->events(self::DAY, '2026-12-01', 1, 1));
        $this->assertSame(
            [['property' => 'plan', 'value' => 'free', 'count' => 2, 'visitors' => 2]],
            $store->eventProperties(self::DAY, '2026-12-01', 'signup', 1, 1),
        );
        $this->assertSame([], $store->eventProperties(self::DAY, '2026-12-01', 'SIGNUP', 10, 0), 'names are exact');
        $this->assertSame([], $store->events('2026-12-02', '2026-12-03', 10, 0));
    }

    public function test_events_are_pruned_with_raw_rows(): void
    {
        $store = $this->store();
        // 2026-11-28 has events only: it is a day with raw rows, finalised with its event totals.
        $this->assertTrue($store->recordEvent($this->event(['day' => '2026-11-28', 'at' => self::T0 - 2 * 86400])));
        $this->assertTrue($store->recordEvent($this->event(['day' => '2026-11-28', 'at' => self::T0 - 2 * 86400 + 5, 'name' => 'newsletter'])));
        $store->record($this->hit(['day' => '2026-11-29', 'at' => self::T0 - 86400]));
        $this->assertTrue($store->recordEvent($this->event(['day' => '2026-11-29', 'at' => self::T0 - 86400 + 5])));
        $store->record($this->hit());
        $this->assertTrue($store->recordEvent($this->event(['at' => self::T0 + 5])));
        $this->assertTrue($store->hasRawRows('2026-11-28'));
        $this->assertSame(['2026-11-28', '2026-11-29'], $store->openDays(self::DAY));
        $store->finalise('2026-11-28');
        $store->finalise('2026-11-29');

        $this->assertSame(4, $store->pruneRawRows(self::DAY), 'a hit and three events');

        $this->assertFalse($store->hasRawRows('2026-11-28'));
        $this->assertFalse($store->hasRawRows('2026-11-29'));
        $this->assertSame(1, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_events')[0]['n'], 'the open day keeps its event');
        $this->assertSame(
            [['name' => 'signup', 'count' => 3, 'visitors' => 3], ['name' => 'newsletter', 'count' => 1, 'visitors' => 1]],
            $store->events('2026-11-28', self::DAY, 10, 0),
            'event totals are kept; a visitor counts once per day',
        );
        $this->assertSame(0, $store->pruneRawRows(self::DAY));
    }

    public function test_rebuild_gives_each_event_the_class_of_its_visitor_day(): void
    {
        $store = $this->store();
        $a = self::visitor('a');
        $first = str_repeat('1', 32);
        $second = str_repeat('2', 32);
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0, 'class' => 'suspected', 'signals' => ['beh:volume'], 'id' => $first]));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 100, 'id' => $second, 'path' => '/b']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 200, 'class' => 'bot', 'kind' => 'not_found', 'path' => '/gone']));
        $events = [
            'named' => ['at' => self::T0 + 500, 'pageViewId' => $first, 'class' => 'bot', 'signals' => ['ua:lib']],
            'before' => ['at' => self::T0 - 100],
            'between' => ['at' => self::T0 + 50],
            'same_time' => ['at' => self::T0 + 100, 'class' => 'suspected'],
            'after_404' => ['at' => self::T0 + 300, 'class' => 'suspected'],
            'no_views' => ['visitor' => self::visitor('b'), 'class' => 'bot', 'signals' => ['ua:lib']],
        ];
        foreach ($events as $key => $with) {
            $this->assertTrue($store->recordEvent($this->event(['id' => hash('xxh128', $key), ...$with])));
        }

        $store->rebuild(self::DAY);

        $classes = [];
        foreach ($this->db(false)->rawQuery('SELECT id, class, signals FROM analytics_events') as $row) {
            $classes[(string) $row['id']] = [(string) $row['class'], json_decode((string) $row['signals'], true)];
        }
        $this->assertSame([
            'named' => ['suspected', ['ua:lib']],
            'before' => ['suspected', []],
            'between' => ['suspected', []],
            'same_time' => ['visitor', []],
            'after_404' => ['visitor', []],
            'no_views' => ['bot', ['ua:lib']],
        ], array_map(static fn (string $key): array => $classes[hash('xxh128', $key)], array_combine(array_keys($events), array_keys($events))));
        $this->assertSame([['name' => 'signup', 'count' => 2, 'visitors' => 1]], $store->events(self::DAY, self::DAY, 10, 0));
    }

    public function test_raw_rows_say_whether_a_script_event_names_them(): void
    {
        $store = $this->store();
        $named = str_repeat('6', 32);
        $appOnly = str_repeat('7', 32);
        $silent = str_repeat('8', 32);
        $store->record($this->hit(['id' => $named, 'script' => true, 'visitor' => self::visitor('b'), 'at' => self::T0]));
        $store->record($this->hit(['id' => $appOnly, 'script' => true, 'visitor' => self::visitor('b'), 'at' => self::T0 + 1]));
        $store->record($this->hit(['id' => $silent, 'script' => true, 'visitor' => self::visitor('b'), 'at' => self::T0 + 2]));
        $this->assertTrue($store->scriptEvent($named, 'outbound', ['url' => 'example.org/a'], 5));
        $this->assertTrue($store->recordEvent($this->event(['pageViewId' => $appOnly, 'visitor' => self::visitor('b')])));

        $flags = [];
        foreach ($store->rawRows(self::DAY) as $row) {
            $flags[$row['id']] = $row['scriptEvent'];
        }

        $this->assertSame([$named => true, $appOnly => false, $silent => false], $flags, 'only a script event counts, never an app event');
    }

    public function test_script_event_needs_its_page_view_an_open_day_and_room_under_the_cap(): void
    {
        $store = $this->store();
        $page = str_repeat('3', 32);
        $plain = str_repeat('4', 32);
        $store->record($this->hit(['id' => $page, 'script' => true, 'class' => 'suspected', 'signals' => ['hdr:no-lang'], 'visitor' => self::visitor('b')]));
        $store->record($this->hit(['id' => $plain, 'at' => self::T0 + 10]));
        // An app event naming the page view does not count against the script's cap.
        $this->assertTrue($store->recordEvent($this->event(['pageViewId' => $page, 'visitor' => self::visitor('b')])));

        $this->assertTrue($store->scriptEvent($page, 'outbound', ['url' => 'example.org/a'], 2));
        $this->assertTrue($store->scriptEvent($page, 'download', ['url' => 'example.test/a.pdf'], 2));
        $this->assertFalse($store->scriptEvent($page, 'outbound', ['url' => 'example.org/b'], 2), 'the cap is reached');
        $this->assertFalse($store->scriptEvent($plain, 'outbound', ['url' => 'example.org/a'], 2), 'a page sent without the script');
        $this->assertFalse($store->scriptEvent(str_repeat('5', 32), 'outbound', [], 2), 'no such page view');
        $this->assertFalse($store->scriptEvent('not-hex', 'outbound', [], 2));
        $this->assertFalse($store->scriptEvent($page, 'Bad Name', [], 20), 'an invalid event');

        $rows = $this->db(false)->rawQuery("SELECT * FROM analytics_events WHERE origin = 'script' ORDER BY name DESC");
        $this->assertCount(2, $rows);
        $this->assertSame([$page, self::DAY, self::visitor('b'), 'suspected', ['hdr:no-lang'], 'outbound', ['url' => 'example.org/a']], [
            $rows[0]['page_view_id'], $rows[0]['day'], $rows[0]['visitor'], $rows[0]['class'], json_decode((string) $rows[0]['signals'], true),
            $rows[0]['name'], json_decode((string) $rows[0]['props'], true),
        ], 'class, visitor and day come from the page view');

        $store->finalise(self::DAY);
        $this->assertFalse($store->scriptEvent($page, 'outbound', ['url' => 'example.org/c'], 20), 'a final day');
        $this->assertSame(3, (int) $this->db(false)->rawQuery('SELECT COUNT(*) AS n FROM analytics_events')[0]['n']);
    }

    /** @return list<array<string, string|int|null>> */
    private function exported(SqlAnalyticsStore $store, string $table, string $from = self::DAY, string $to = self::DAY): array
    {
        $this->assertInstanceOf(Exports::class, $store);

        return iterator_to_array($store->exportRows($table, $from, $to), false);
    }

    /** The spec ruling: the export is the whole table, not a panel's top-N, and it reads in batches. */
    public function test_export_is_the_whole_table(): void
    {
        $store = $this->store();
        $rows = self::exportBatch() + 50;
        for ($i = 0; $i < $rows; $i++) {
            $visitor = str_pad(dechex($i + 1), 32, '0', STR_PAD_LEFT);
            $store->record($this->hit(['visitor' => $visitor, 'at' => self::T0 + $i, 'path' => "/p{$i}", 'referrer' => "site{$i}.test/", 'sameSiteReferrer' => false, 'source' => "S{$i}"]));
            $store->recordEvent($this->event(['visitor' => $visitor, 'at' => self::T0 + $i, 'name' => 'e' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'properties' => ['k' => 'v']]));
        }

        foreach (['pages', 'entry_pages', 'exit_pages', 'sources', 'referrers', 'events', 'event_properties'] as $table) {
            $this->assertCount($rows, $this->exported($store, $table), $table);
        }
        $this->assertCount($rows, array_unique(array_column($this->exported($store, 'pages'), 'path')), 'no row twice, none missing across batches');
        $this->assertCount($rows, array_unique(array_column($this->exported($store, 'event_properties'), 'name')));
    }

    /** The store's export batch, so the batch tests cross a batch boundary whatever its size. */
    private static function exportBatch(): int
    {
        return (int) (new \ReflectionClassConstant(\Preflow\Analytics\Store\SqlAnalyticsStore::class, 'EXPORT_BATCH'))->getValue();
    }

    public function test_export_rows_have_the_documented_columns(): void
    {
        $store = $this->store();
        $a = self::visitor('a');
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0, 'source' => 'Google', 'referrer' => 'www.google.ch/', 'sameSiteReferrer' => false, 'utmMedium' => 'cpc', 'country' => 'CH']));
        $store->record($this->hit(['visitor' => $a, 'at' => self::T0 + 60, 'path' => '/b']));
        $store->record($this->hit(['visitor' => self::visitor('b'), 'at' => self::T0, 'class' => 'bot', 'botName' => 'Googlebot']));
        $store->record($this->hit(['visitor' => self::visitor('c'), 'at' => self::T0, 'class' => 'ai', 'family' => 'OpenAI', 'agentKind' => 'user', 'kind' => 'html']));
        $store->recordEvent($this->event(['visitor' => $a, 'name' => 'signup', 'properties' => ['plan' => 'pro']]));

        $this->assertSame([['host' => 'example.test', 'path' => '/', 'views' => 1, 'visitors' => 1], ['host' => 'example.test', 'path' => '/b', 'views' => 1, 'visitors' => 1]], $this->exported($store, 'pages'));
        $this->assertSame([['host' => 'example.test', 'path' => '/', 'visits' => 1]], $this->exported($store, 'entry_pages'));
        $this->assertSame([['host' => 'example.test', 'path' => '/b', 'visits' => 1]], $this->exported($store, 'exit_pages'));
        $this->assertSame([['name' => 'Google', 'visitors' => 1, 'visits' => 1]], $this->exported($store, 'sources'));
        $this->assertSame([['name' => 'www.google.ch/', 'visitors' => 1, 'visits' => 1]], $this->exported($store, 'referrers'));
        $this->assertSame([['name' => 'cpc', 'visitors' => 1, 'visits' => 1]], $this->exported($store, 'utm_medium'));
        $this->assertSame([['name' => 'CH', 'visitors' => 1, 'visits' => 1]], $this->exported($store, 'countries'));
        $this->assertSame([['name' => 'desktop', 'visitors' => 1]], $this->exported($store, 'devices'));
        $this->assertSame([['name' => 'Safari', 'visitors' => 1]], $this->exported($store, 'browsers'));
        $this->assertSame([['name' => 'Mac', 'visitors' => 1]], $this->exported($store, 'os'));
        $this->assertSame([['name' => 'signup', 'count' => 1, 'visitors' => 1]], $this->exported($store, 'events'));
        $this->assertSame([['name' => 'signup', 'property' => 'plan', 'value' => 'pro', 'count' => 1, 'visitors' => 1]], $this->exported($store, 'event_properties'));
        $this->assertSame([['family' => 'OpenAI', 'kind' => 'user', 'requests' => 1]], $this->exported($store, 'ai'));
        $this->assertSame([['name' => 'Googlebot', 'requests' => 1]], $this->exported($store, 'bots'));
        $days = $this->exported($store, 'days');
        $this->assertSame(['day' => self::DAY, 'class' => 'visitor', 'visitors' => 1, 'visits' => 1, 'page_views' => 2, 'provisional' => 1], $days[array_search('visitor', array_column($days, 'class'), true)]);
        $this->assertSame([], $this->exported($store, 'pages', '2026-01-01', '2026-01-02'), 'another period');
    }

    /** The export of one event's properties is complete and in order across batches, final and open days merged. */
    public function test_event_properties_export_is_complete_and_ordered_across_batches(): void
    {
        $store = $this->store();
        $days = ['2026-11-28', '2026-11-29', self::DAY];
        $expected = [];
        $values = self::exportBatch() + 150;
        for ($i = 0; $i < $values; $i++) {
            $value = 'https://x.test/' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            foreach ($days as $n => $day) {
                // More distinct values than a batch on three days; every third value only on one day.
                if ($n > 0 && $i % 3 === 0) {
                    continue;
                }
                $store->recordEvent($this->event(['day' => $day, 'at' => self::T0 + $i, 'visitor' => str_pad(dechex($i + 1), 32, '0', STR_PAD_LEFT), 'origin' => 'script', 'name' => 'outbound', 'properties' => ['url' => $value]]));
                $expected[$value] = ($expected[$value] ?? 0) + 1;
            }
        }
        $store->finalise('2026-11-28');
        $store->finalise('2026-11-29'); // DAY stays open: its raw events are merged in

        $rows = $this->exported($store, 'event_properties', '2026-11-28', self::DAY);

        ksort($expected, SORT_STRING);
        $this->assertSame(array_keys($expected), array_column($rows, 'value'), 'every value once, in byte order');
        $this->assertSame(array_values($expected), array_column($rows, 'count'));
        $this->assertSame(['name' => 'outbound', 'property' => 'url'], array_intersect_key($rows[0], ['name' => 1, 'property' => 1]));
        // The panel's answer is unchanged by the export's own reading.
        $panel = $store->eventProperties('2026-11-28', self::DAY, 'outbound', $values, 0);
        $this->assertCount($values, $panel);
        $this->assertSame(array_sum($expected), array_sum(array_column($panel, 'count')));
    }

    public function test_export_refuses_an_unknown_table(): void
    {
        $store = $this->store();
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array($store->exportRows('users', self::DAY, self::DAY));
    }
}
