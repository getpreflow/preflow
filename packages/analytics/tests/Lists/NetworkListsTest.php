<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Lists;

use Preflow\Analytics\Console\ListsCommand;
use Preflow\Analytics\Lists\DatacenterNames;
use Preflow\Analytics\Lists\NetworkLists;
use Preflow\Analytics\Store\AnalyticsStore;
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
        $this->assertSame(['dbip-asn', 'aws', 'google-cloud', 'oracle-cloud', 'digitalocean'], array_column($results, 'source'));
        $this->assertSame([true, true, true, true, true], array_column($results, 'ok'), json_encode($results, JSON_THROW_ON_ERROR));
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

    /** @return array{name: string, asn: ?int, datacenter: bool}|null */
    private function network(string $ip): ?array
    {
        return $this->app()->container()->get(AnalyticsStore::class)->network(NetworkLists::hex($ip));
    }

    private function lists(): NetworkLists
    {
        return new NetworkLists(
            $this->app()->container()->get(AnalyticsStore::class),
            $this->dir . '/storage/analytics/lists',
            ['Example Hosting'],
            $this->fetch([]),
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
