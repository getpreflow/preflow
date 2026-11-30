<?php

declare(strict_types=1);

namespace Preflow\Analytics\Lists;

use Preflow\Analytics\Store\AnalyticsStore;

/**
 * The network lists analytics:lists downloads into lists_dir and imports into the store
 * (AnalyticsStore::replaceNetworks()), one source each:
 *
 * - dbip-asn: DB-IP's free ASN list (CSV, monthly: this month's file, or last month's while this
 *   month's is not out yet). A range is a datacenter when its name matches a datacenter name:
 *   the shipped DATACENTER_NAMES plus the site's datacenter_names;
 * - aws, google-cloud, oracle-cloud, digitalocean: the clouds' published ranges, each a
 *   datacenter, named after the cloud.
 *
 * Each source is downloaded, kept as a file in lists_dir and imported, on its own: a source that
 * fails to download, or whose file has no range in it, keeps its last import and its last file,
 * and the result says why. HTTP goes through the $fetch closure (url → body; it throws on a
 * failure, with the HTTP status as the code), so tests never reach the network; get() is the
 * production fetch.
 *
 * @since 0.98.0
 */
final class NetworkLists
{
    /** Network names that mark a datacenter, matched in a range's name without case, spaces or punctuation. */
    public const array DATACENTER_NAMES = [
        'Amazon', 'Google', 'Microsoft', 'Oracle', 'DigitalOcean', 'Hetzner', 'OVH', 'Linode', 'Akamai', 'Contabo',
        'Tencent', 'Alibaba', 'Huawei Cloud', 'Scaleway', 'Vultr', 'Leaseweb', 'M247', 'Choopa', 'Hostinger', 'IONOS',
    ];

    /** The DB-IP list's URL; %s is the month (YYYY-MM). */
    public const string DBIP_URL = 'https://download.db-ip.com/free/dbip-asn-lite-%s.csv.gz';

    /** The clouds' lists: source => [url, file in lists_dir, the name their ranges get]. */
    public const array CLOUDS = [
        'aws' => ['https://ip-ranges.amazonaws.com/ip-ranges.json', 'aws.json', 'Amazon Web Services'],
        'google-cloud' => ['https://www.gstatic.com/ipranges/cloud.json', 'google-cloud.json', 'Google Cloud'],
        'oracle-cloud' => ['https://docs.oracle.com/en-us/iaas/tools/public_ip_ranges.json', 'oracle.json', 'Oracle Cloud'],
        'digitalocean' => ['https://digitalocean.com/geo/google.csv', 'digitalocean.csv', 'DigitalOcean'],
    ];

    /** The file the DB-IP list is kept as. */
    private const string DBIP_FILE = 'dbip-asn-lite.csv.gz';

    private readonly \Closure $fetch;

    /**
     * @param list<string> $datacenterNames the site's datacenter_names
     * @param (\Closure(string): string)|null $fetch url → body, throwing on a failure (default: get())
     */
    public function __construct(
        private readonly AnalyticsStore $store,
        private readonly string $dir,
        private readonly array $datacenterNames = [],
        ?\Closure $fetch = null,
    ) {
        $this->fetch = $fetch ?? self::get(...);
    }

    /**
     * Downloads and imports every source; $now picks DB-IP's month (in UTC).
     *
     * @return list<array{source: string, ok: bool, segments: int, detail: string}>
     */
    public function update(\DateTimeImmutable $now): array
    {
        $month = $now->setTimezone(new \DateTimeZone('UTC'));
        $results = [];
        $results[] = $this->source('dbip-asn', self::DBIP_FILE, function () use ($month): array {
            $url = sprintf(self::DBIP_URL, $month->format('Y-m'));
            try {
                return [$url, ($this->fetch)($url)];
            } catch (\Throwable $e) {
                if ($e->getCode() !== 404) {
                    throw $e;
                }
                // Not out yet this month: last month's.
                $url = sprintf(self::DBIP_URL, $month->modify('first day of last month')->format('Y-m'));

                return [$url, ($this->fetch)($url)];
            }
        }, fn (string $path): \Generator => $this->dbip($path));
        foreach (self::CLOUDS as $source => [$url, $file, $name]) {
            $results[] = $this->source(
                $source,
                $file,
                fn (): array => [$url, ($this->fetch)($url)],
                static fn (string $path): \Generator => self::cloud($path, $name),
            );
        }

        return $results;
    }

    /**
     * Whether a network's name matches a datacenter name (the shipped ones and $extra).
     *
     * @param list<string> $extra the site's datacenter_names
     */
    public static function isDatacenter(string $name, array $extra): bool
    {
        $name = self::squash($name);
        if ($name === '') {
            return false;
        }
        foreach ([...self::DATACENTER_NAMES, ...$extra] as $datacenter) {
            $datacenter = self::squash($datacenter);
            if ($datacenter !== '' && str_contains($name, $datacenter)) {
                return true;
            }
        }

        return false;
    }

    /** An address as the 32 hex characters of its 16 bytes (IPv4 as IPv4-mapped IPv6); null if it is none. */
    public static function hex(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));
        if ($packed === false) {
            return null;
        }

        return bin2hex(strlen($packed) === 4 ? str_repeat("\0", 10) . "\xff\xff" . $packed : $packed);
    }

    /**
     * A CIDR block's first and last address, as hex() gives them; null if it is none.
     *
     * @return array{string, string}|null
     */
    public static function cidr(string $cidr): ?array
    {
        $parts = explode('/', trim($cidr));
        if (count($parts) !== 2 || preg_match('/^\d{1,3}$/', $parts[1]) !== 1) {
            return null;
        }
        $packed = @inet_pton($parts[0]);
        if ($packed === false) {
            return null;
        }
        $bits = (int) $parts[1];
        if (strlen($packed) === 4) {
            if ($bits > 32) {
                return null;
            }
            $packed = str_repeat("\0", 10) . "\xff\xff" . $packed;
            $bits += 96;
        } elseif ($bits > 128) {
            return null;
        }
        $mask = '';
        for ($i = 0; $i < 16; $i++) {
            $take = max(0, min(8, $bits - 8 * $i));
            $mask .= chr((0xFF << (8 - $take)) & 0xFF);
        }

        return [bin2hex($packed & $mask), bin2hex($packed | ~$mask)];
    }

    /**
     * The production fetch: a plain GET with a timeout and a generic user agent.
     *
     * @throws \RuntimeException naming the URL, with the HTTP status as the code when there was one
     */
    public static function get(string $url): string
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 60,
            'user_agent' => 'Preflow analytics lists',
            'follow_location' => 1,
            'max_redirects' => 5,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $context);
        $status = null;
        foreach (http_get_last_response_headers() ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        if ($body === false || $status === null) {
            throw new \RuntimeException("{$url} could not be reached.");
        }
        if ($status !== 200) {
            throw new \RuntimeException("{$url} answered HTTP {$status}.", $status);
        }

        return $body;
    }

    /**
     * Downloads one source into a part file, imports it and keeps it as $file. On any failure
     * the store and the last file stay as they were.
     *
     * @param \Closure(): array{string, string} $download [url, body]
     * @param \Closure(string): \Generator<int, array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}> $parse
     * @return array{source: string, ok: bool, segments: int, detail: string}
     */
    private function source(string $source, string $file, \Closure $download, \Closure $parse): array
    {
        $part = $this->dir . '/' . $file . '.part';
        try {
            [$url, $body] = $download();
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
                throw new \RuntimeException("lists_dir {$this->dir} could not be created.");
            }
            if (@file_put_contents($part, $body) === false) {
                throw new \RuntimeException("{$part} could not be written.");
            }
            $ranges = $parse($part);
            if (!$ranges->valid()) {
                throw new \RuntimeException("{$url} held no network range.");
            }
            $segments = $this->store->replaceNetworks($source, $ranges);
            rename($part, $this->dir . '/' . $file);

            return ['source' => $source, 'ok' => true, 'segments' => $segments, 'detail' => $url];
        } catch (\Throwable $e) {
            if (is_file($part)) {
                @unlink($part);
            }

            return ['source' => $source, 'ok' => false, 'segments' => 0, 'detail' => $e->getMessage()];
        }
    }

    /**
     * DB-IP's CSV (gzip): start, end, ASN, name. Lines that are no range are passed over.
     *
     * @return \Generator<int, array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}>
     */
    private function dbip(string $path): \Generator
    {
        $handle = @fopen('compress.zlib://' . $path, 'r');
        if ($handle === false) {
            throw new \RuntimeException('The DB-IP file could not be opened.');
        }
        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if (count($row) < 4 || !is_string($row[0]) || !is_string($row[1])) {
                    continue;
                }
                $start = self::hex($row[0]);
                $end = self::hex($row[1]);
                if ($start === null || $end === null || strcmp($start, $end) > 0) {
                    continue;
                }
                $name = trim((string) $row[3]);
                $asn = ctype_digit((string) $row[2]) ? (int) $row[2] : null;
                yield [
                    'start_hex' => $start,
                    'end_hex' => $end,
                    'asn' => $asn === 0 ? null : $asn,
                    'name' => $name === '' ? ($asn !== null ? 'AS' . $asn : 'unknown') : $name,
                    'datacenter' => self::isDatacenter($name, $this->datacenterNames),
                ];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * A cloud's list: JSON (AWS, Google Cloud, Oracle) or CSV with the CIDR first (DigitalOcean).
     *
     * @return \Generator<int, array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}>
     */
    private static function cloud(string $path, string $name): \Generator
    {
        $content = (string) file_get_contents($path);
        $blocks = [];
        if (str_ends_with($path, '.json.part')) {
            $data = json_decode($content, true);
            if (!is_array($data)) {
                throw new \RuntimeException('The file is no JSON.');
            }
            array_walk_recursive($data, static function (mixed $value, int|string $key) use (&$blocks): void {
                if (is_string($value) && in_array($key, ['ip_prefix', 'ipv6_prefix', 'ipv4Prefix', 'ipv6Prefix', 'cidr'], true)) {
                    $blocks[] = $value;
                }
            });
        } else {
            foreach (preg_split('/\R/', $content) ?: [] as $line) {
                $blocks[] = explode(',', $line, 2)[0];
            }
        }
        foreach ($blocks as $block) {
            $range = self::cidr($block);
            if ($range !== null) {
                yield ['start_hex' => $range[0], 'end_hex' => $range[1], 'asn' => null, 'name' => $name, 'datacenter' => true];
            }
        }
    }

    /** Lowercase letters and digits only: "Huawei Cloud" matches "HUAWEI-CLOUDS". */
    private static function squash(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }
}
