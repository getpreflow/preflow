<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Lists;

use Preflow\Analytics\Console\ListsCommand;
use Preflow\Analytics\Lists\DatacenterNames;
use Preflow\Analytics\Lists\NetworkLists;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\Countries;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Core\Application;

/** analytics:lists downloads the network lists (here: fixture files, no network) and imports them. */
final class NetworkListsTest extends AnalyticsAppTestCase
{
    private const string FIXTURES = __DIR__ . '/fixtures';

    /** @var list<string> */
    private array $fetched = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich', 'datacenter_names' => ['Example Hosting']]);
    }

    public function test_imports_dbip_asn_csv_and_cloud_ranges_v4_and_v6(): void
    {
        $this->migrate();
        // This month's DB-IP file is not out yet (404): last month's is taken.
        $results = $this->lists()->update(new \DateTimeImmutable('2026-12-01 03:00:00', new \DateTimeZone('UTC')));

        $this->assertContains('https://download.db-ip.com/free/dbip-asn-lite-2026-12.csv.gz', $this->fetched);
        $this->assertContains('https://download.db-ip.com/free/dbip-asn-lite-2026-11.csv.gz', $this->fetched);
        $this->assertSame(['dbip-asn', 'dbip-country', 'aws', 'google-cloud', 'oracle-cloud', 'digitalocean', 'referrer-spam'], array_column($results, 'source'));
        $this->assertSame([true, true, true, true, true, true, true], array_column($results, 'ok'), json_encode($results, JSON_THROW_ON_ERROR));
        $this->assertFileExists($this->dir . '/storage/analytics/lists/dbip-asn-lite.csv.gz');
        $this->assertFileExists($this->dir . '/storage/analytics/lists/aws.json');

        $this->assertSame(['name' => 'Example Telecom, Inc.', 'asn' => 64501, 'datacenter' => false], $this->network('198.51.100.7'));
        $this->assertSame(['name' => 'Example Telecom IPv6', 'asn' => 64503, 'datacenter' => false], $this->network('2001:db8:1::1'));
        // Cloud lists, v4 and v6: the narrowest range names the address, the ASN comes from DB-IP.
        $this->assertSame(['name' => 'Amazon Web Services', 'asn' => 64502, 'datacenter' => true], $this->network('203.0.113.9'));
        $this->assertSame(['name' => 'Amazon Web Services', 'asn' => 64503, 'datacenter' => true], $this->network('2001:db8:aa00::5'));
        $this->assertSame(['name' => 'Google Cloud', 'asn' => 64501, 'datacenter' => true], $this->network('198.51.100.200'));
        $this->assertSame(['name' => 'Google Cloud', 'asn' => 64503, 'datacenter' => true], $this->network('2001:db8:bb00::5'));
        $this->assertSame(['name' => 'Oracle Cloud', 'asn' => 64500, 'datacenter' => true], $this->network('192.0.2.70'));
        $this->assertSame(['name' => 'DigitalOcean', 'asn' => 64502, 'datacenter' => true], $this->network('203.0.113.200'));
        $this->assertSame(['name' => 'DigitalOcean', 'asn' => 64503, 'datacenter' => true], $this->network('2001:db8:cc00::5'));
        $this->assertNull($this->network('192.0.3.1'));
    }

    public function test_datacenter_names_mark_asn_ranges(): void
    {
        $this->migrate();
        $this->lists()->update(new \DateTimeImmutable('2026-11-15 03:00:00', new \DateTimeZone('UTC')));

        // Shipped list: the name holds "Hetzner".
        $this->assertSame(['name' => 'Hetzner Online GmbH', 'asn' => 64500, 'datacenter' => true], $this->network('192.0.2.4'));
        // The site's own datacenter_names.
        $this->assertSame(['name' => 'Example Hosting', 'asn' => 64502, 'datacenter' => true], $this->network('203.0.113.100'));
        $this->assertSame(['name' => 'Example Telecom, Inc.', 'asn' => 64501, 'datacenter' => false], $this->network('198.51.100.7'));

        // Whole tokens, in order; a plural or suffix only on the last ("Huawei Cloud" in "HUAWEI-CLOUDS").
        $shipped = new DatacenterNames();
        foreach (['AMAZON-02', 'Hetzner Online GmbH', 'HUAWEI-CLOUDS', 'OVH SAS', 'HETZNER-AS', 'DIGITALOCEAN-ASN', 'M247 Europe SRL', 'IONOS SE'] as $name) {
            $this->assertTrue($shipped->matches($name), $name);
        }
        // Residential and other networks whose names merely contain a datacenter name.
        foreach (['Google Fiber', 'GOOGLE-FIBER', 'Amazonas Telecom', 'Amazonia Net', 'Telecommunication Osnabrück', 'NOVHOST', 'XM2470 Net', ''] as $name) {
            $this->assertFalse($shipped->matches($name), $name);
        }
        $site = new DatacenterNames(['Example Hosting']);
        $this->assertTrue($site->matches('example-hosting ltd'));
        $this->assertFalse($site->matches('Example Telecom'));
        $this->assertFalse($site->matches('Example Hostingplus'));
    }

    public function test_a_failed_source_keeps_its_last_import(): void
    {
        $this->migrate();
        $this->assertSame(0, $this->command()[0]);
        $this->assertSame('Amazon Web Services', $this->network('203.0.113.9')['name'] ?? null);

        // AWS fails to download, Google answers garbage: both keep what was imported before.
        [$code, $out] = $this->command(fail: [
            'https://ip-ranges.amazonaws.com/ip-ranges.json' => new \RuntimeException('connection timed out'),
            'https://www.gstatic.com/ipranges/cloud.json' => '<html>maintenance</html>',
        ]);

        $this->assertSame(0, $code, 'only failing when every source failed: ' . $out);
        $this->assertMatchesRegularExpression('/aws.*connection timed out/', $out);
        $this->assertMatchesRegularExpression('/google-cloud.*failed/', $out);
        $this->assertSame('Amazon Web Services', $this->network('203.0.113.9')['name'] ?? null);
        $this->assertSame('Google Cloud', $this->network('198.51.100.200')['name'] ?? null);
        $this->assertStringContainsString('ip_prefix', (string) file_get_contents($this->dir . '/storage/analytics/lists/aws.json'), 'the last download stays');

        // Every source failing exits non-zero.
        [$code, $out] = $this->command(fail: array_fill_keys([
            'https://download.db-ip.com/free/dbip-asn-lite-2026-12.csv.gz',
            'https://download.db-ip.com/free/dbip-asn-lite-2026-11.csv.gz',
            'https://download.db-ip.com/free/dbip-country-lite-2026-12.csv.gz',
            'https://download.db-ip.com/free/dbip-country-lite-2026-11.csv.gz',
            'https://raw.githubusercontent.com/matomo-org/referrer-spam-list/master/spammers.txt',
            'https://ip-ranges.amazonaws.com/ip-ranges.json',
            'https://www.gstatic.com/ipranges/cloud.json',
            'https://docs.oracle.com/en-us/iaas/tools/public_ip_ranges.json',
            'https://digitalocean.com/geo/google.csv',
        ], new \RuntimeException('offline')));
        $this->assertSame(1, $code, $out);
        $this->assertSame('Amazon Web Services', $this->network('203.0.113.9')['name'] ?? null);
    }

    public function test_a_file_that_cannot_be_kept_still_imports_and_says_so(): void
    {
        $this->migrate();
        $dir = $this->dir . '/storage/analytics/lists';
        @mkdir($dir . '/aws.json/blocked', 0777, true); // a folder where the kept file goes: rename() fails

        $aws = array_values(array_filter(
            $this->atTime('2026-12-01 04:00:00', fn (): array => $this->lists()->update(new \DateTimeImmutable('2026-12-01 04:00:00'))),
            static fn (array $r): bool => $r['source'] === 'aws',
        ))[0];

        $this->assertTrue($aws['ok']);
        $this->assertGreaterThan(0, $aws['segments']);
        $this->assertStringContainsString('aws.json could not be replaced', $aws['detail']);
        $this->assertSame('Amazon Web Services', $this->network('203.0.113.9')['name'] ?? null);
        $this->assertFileDoesNotExist($dir . '/aws.json.part', 'no part file is left');
    }

    public function test_country_ranges_import_and_lookup(): void
    {
        $this->migrate();
        $results = $this->lists()->update(new \DateTimeImmutable('2026-12-01 03:00:00', new \DateTimeZone('UTC')));

        $this->assertContains('https://download.db-ip.com/free/dbip-country-lite-2026-12.csv.gz', $this->fetched);
        $country = array_values(array_filter($results, static fn (array $r): bool => $r['source'] === 'dbip-country'))[0];
        $this->assertTrue($country['ok'], json_encode($country, JSON_THROW_ON_ERROR));
        $this->assertSame(3, $country['segments'], 'ZZ and the line that is no range are left out');
        $this->assertFileExists($this->dir . '/storage/analytics/lists/dbip-country-lite.csv.gz');

        $this->assertSame('CH', $this->country('192.0.2.77'));
        $this->assertSame('DE', $this->country('198.51.100.255'));
        $this->assertSame('US', $this->country('2001:db8:1234::9'));
        $this->assertNull($this->country('203.0.113.5'), 'ZZ is no country');
        $this->assertNull($this->country('192.0.3.1'));
        $this->assertNull($this->country('2001:db9::1'));
    }

    public function test_country_ranges_never_answer_network(): void
    {
        $this->migrate();
        $store = $this->app()->container()->get(AnalyticsStore::class);
        $this->assertInstanceOf(Countries::class, $store);
        $store->replaceCountries([['start_hex' => NetworkLists::hex('192.0.2.0'), 'end_hex' => NetworkLists::hex('192.0.2.255'), 'code' => 'ch']]);

        $this->assertSame('CH', $store->country(NetworkLists::hex('192.0.2.1')));
        $this->assertNull($store->network(NetworkLists::hex('192.0.2.1')));

        // Next to a real network list, and after it is replaced: still the network only.
        $store->replaceNetworks('dbip-asn', [['start_hex' => NetworkLists::hex('192.0.2.0'), 'end_hex' => NetworkLists::hex('192.0.2.127'), 'asn' => 64500, 'name' => 'Example', 'datacenter' => false]]);
        $this->assertSame('Example', $store->network(NetworkLists::hex('192.0.2.1'))['name'] ?? null);
        $this->assertNull($store->network(NetworkLists::hex('192.0.2.200')), 'the country range is no network');
        $this->assertSame('CH', $store->country(NetworkLists::hex('192.0.2.200')));
        $this->assertSame(0, $store->replaceCountries([]));
        $this->assertNull($store->country(NetworkLists::hex('192.0.2.1')));

        $this->expectException(\InvalidArgumentException::class);
        $store->replaceNetworks('dbip-country', []);
    }

    public function test_geo_off_skips_country_download_and_lookup(): void
    {
        $this->analytics(['enabled' => true, 'geo' => false, 'timezone' => 'Europe/Zurich']);
        $this->migrate();
        $results = $this->lists(geo: false)->update(new \DateTimeImmutable('2026-12-01 03:00:00', new \DateTimeZone('UTC')));

        $this->assertNotContains('dbip-country', array_column($results, 'source'));
        $this->assertSame([], array_values(array_filter($this->fetched, static fn (string $u): bool => str_contains($u, 'country'))));
        $this->assertFileDoesNotExist($this->dir . '/storage/analytics/lists/dbip-country-lite.csv.gz');
        $this->assertFalse($this->app()->container()->get(\Preflow\Analytics\AnalyticsConfig::class)->geo);

        [, $out] = $this->command();
        $this->assertStringNotContainsString('dbip-country', $out);
    }

    public function test_spam_list_is_written_to_lists_dir(): void
    {
        $this->migrate();
        [$code, $out] = $this->command();

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/referrer-spam\s+2 host\(s\) saved/', $out);
        $this->assertMatchesRegularExpression('/dbip-country\s+3 range\(s\) imported/', $out);
        $file = $this->dir . '/storage/analytics/lists/referrer-spam.txt';
        $this->assertFileExists($file);
        $this->assertFileDoesNotExist($file . '.part');
        $spam = \Preflow\Analytics\Classify\ReferrerSpam::fromFile($file);
        $this->assertTrue($spam->matches('www.spam.example/x') || $spam->matches('sub.spam.example/x'));
        $this->assertTrue($spam->matches('buy-links.example/'));
        $this->assertFalse($spam->matches('example.org/'));

        // A download with no host keeps the last file.
        [, $out] = $this->command(fail: ['https://raw.githubusercontent.com/matomo-org/referrer-spam-list/master/spammers.txt' => "# gone\n"]);
        $this->assertMatchesRegularExpression('/referrer-spam\s+failed: .*held no host/', $out);
        $this->assertStringContainsString('spam.example', (string) file_get_contents($file));
    }

    public function test_a_failing_source_does_not_stop_the_others(): void
    {
        $this->migrate();
        [$code, $out] = $this->command(fail: [
            'https://download.db-ip.com/free/dbip-country-lite-2026-11.csv.gz' => new \RuntimeException('connection timed out'),
            'https://raw.githubusercontent.com/matomo-org/referrer-spam-list/master/spammers.txt' => new \RuntimeException('offline'),
        ]);

        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/dbip-country\s+failed: .*connection timed out/', $out);
        $this->assertMatchesRegularExpression('/referrer-spam\s+failed: .*offline/', $out);
        $this->assertMatchesRegularExpression('/aws\s+\d+ range\(s\) imported/', $out);
        $this->assertSame('Example Telecom, Inc.', $this->network('198.51.100.7')['name'] ?? null);
        $this->assertNull($this->country('192.0.2.77'));
        $this->assertFileDoesNotExist($this->dir . '/storage/analytics/lists/referrer-spam.txt');
    }

    private function country(string $ip): ?string
    {
        $store = $this->app()->container()->get(AnalyticsStore::class);
        $this->assertInstanceOf(Countries::class, $store);

        return $store->country(NetworkLists::hex($ip));
    }

    /** @return array{name: string, asn: ?int, datacenter: bool}|null */
    private function network(string $ip): ?array
    {
        return $this->app()->container()->get(AnalyticsStore::class)->network(NetworkLists::hex($ip));
    }

    private function lists(bool $geo = true): NetworkLists
    {
        return new NetworkLists(
            $this->app()->container()->get(AnalyticsStore::class),
            $this->dir . '/storage/analytics/lists',
            ['Example Hosting'],
            $this->fetch([]),
            $geo,
        );
    }

    /**
     * analytics:lists on the app, with the clock in December 2026 (this month's DB-IP file 404s).
     *
     * @param array<string, \Throwable|string> $fail url => what to throw or answer instead
     * @return array{int, string}
     */
    private function command(array $fail = []): array
    {
        $command = new ListsCommand(fn (): Application => $this->app(), $this->fetch($fail));
        ob_start();
        try {
            $code = $this->atTime('2026-12-01 04:00:00', static fn (): int => $command->execute([]));
        } finally {
            $out = (string) ob_get_clean();
        }

        return [$code, $out];
    }

    /**
     * Answers the list URLs from the fixture files, records each URL asked for.
     *
     * @param array<string, \Throwable|string> $fail
     */
    private function fetch(array $fail): \Closure
    {
        $files = [
            'https://download.db-ip.com/free/dbip-asn-lite-2026-11.csv.gz' => 'dbip-asn-lite.csv',
            'https://download.db-ip.com/free/dbip-country-lite-2026-11.csv.gz' => 'dbip-country-lite.csv',
            'https://raw.githubusercontent.com/matomo-org/referrer-spam-list/master/spammers.txt' => 'referrer-spam.txt',
            'https://ip-ranges.amazonaws.com/ip-ranges.json' => 'aws.json',
            'https://www.gstatic.com/ipranges/cloud.json' => 'google-cloud.json',
            'https://docs.oracle.com/en-us/iaas/tools/public_ip_ranges.json' => 'oracle.json',
            'https://digitalocean.com/geo/google.csv' => 'digitalocean.csv',
        ];

        return function (string $url) use ($files, $fail): string {
            $this->fetched[] = $url;
            if (isset($fail[$url])) {
                if ($fail[$url] instanceof \Throwable) {
                    throw $fail[$url];
                }

                return $fail[$url];
            }
            if (!isset($files[$url])) {
                throw new \RuntimeException("{$url} answered HTTP 404", 404);
            }
            $body = (string) file_get_contents(self::FIXTURES . '/' . $files[$url]);

            return str_ends_with($url, '.gz') ? (string) gzencode($body) : $body;
        };
    }
}
