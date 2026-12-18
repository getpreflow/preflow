<?php

declare(strict_types=1);

namespace Preflow\Analytics\Lists;

use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\Countries;

/**
 * The network lists analytics:lists downloads into lists_dir and imports into the store
 * (AnalyticsStore::replaceNetworks()), one source each:
 *
 * - dbip-asn: DB-IP's free ASN list (CSV, monthly: this month's file, or last month's while this
 *   month's is not out yet). A range is a datacenter when its name matches a datacenter name
 *   (DatacenterNames: the shipped names plus the site's datacenter_names);
 * - dbip-country (geo on, the store keeps countries: Store\Countries): DB-IP's free country list,
 *   the same monthly file scheme; each range is a country's two letters, kept apart from the
 *   networks;
 * - aws, google-cloud, oracle-cloud, digitalocean: the clouds' published ranges, each a
 *   datacenter, named after the cloud;
 * - referrer-spam: a public list of hosts that fake a referrer, saved as referrer-spam.txt for
 *   the classifier (ReferrerSpam). It is only a file: nothing is imported, and a download that
 *   holds no host leaves the last file as it was.
 *
 * Each source is downloaded, kept as a file in lists_dir and imported, on its own: a source that
 * fails to download, or whose file has no range in it, keeps its last import and its last file,
 * and the result says why. A download is held in memory once (the largest, DB-IP's, is a few
 * megabytes compressed). The DB-IP lists are parsed from the file a line at a time; a cloud's list
 * (well under a megabyte) is read whole. Importing takes the ranges one at a time either way. HTTP goes through the $fetch closure (url → body; it throws on a
 * failure, with the HTTP status as the code), so tests never reach the network; get() is the
 * production fetch.
 *
 * @since 0.98.0
 */
final class NetworkLists
{
    /** The DB-IP list's URL; %s is the month (YYYY-MM). */
    public const string DBIP_URL = 'https://download.db-ip.com/free/dbip-asn-lite-%s.csv.gz';

    /** The DB-IP country list's URL; %s is the month (YYYY-MM). */
    public const string DBIP_COUNTRY_URL = 'https://download.db-ip.com/free/dbip-country-lite-%s.csv.gz';

    /** The referrer spam list (hosts, one per line). */
    public const string SPAM_URL = 'https://raw.githubusercontent.com/matomo-org/referrer-spam-list/master/spammers.txt';

    /** The clouds' lists: source => [url, file in lists_dir, the name their ranges get]. */
    public const array CLOUDS = [
        'aws' => ['https://ip-ranges.amazonaws.com/ip-ranges.json', 'aws.json', 'Amazon Web Services'],
        'google-cloud' => ['https://www.gstatic.com/ipranges/cloud.json', 'google-cloud.json', 'Google Cloud'],
        'oracle-cloud' => ['https://docs.oracle.com/en-us/iaas/tools/public_ip_ranges.json', 'oracle.json', 'Oracle Cloud'],
        'digitalocean' => ['https://digitalocean.com/geo/google.csv', 'digitalocean.csv', 'DigitalOcean'],
    ];

    /** The file the DB-IP list is kept as. */
    private const string DBIP_FILE = 'dbip-asn-lite.csv.gz';

    private const string COUNTRY_FILE = 'dbip-country-lite.csv.gz';

    /** The file the classifier reads (Classify\ReferrerSpam::fromFile()). */
    private const string SPAM_FILE = 'referrer-spam.txt';

    private readonly \Closure $fetch;

    private readonly DatacenterNames $datacenters;

    /**
     * @param list<string> $datacenterNames the site's datacenter_names
     * @param (\Closure(string): string)|null $fetch url → body, throwing on a failure (default: get())
     * @param bool $geo download and import the country list (config geo)
     */
    public function __construct(
        private readonly AnalyticsStore $store,
        private readonly string $dir,
        array $datacenterNames = [],
        ?\Closure $fetch = null,
        private readonly bool $geo = true,
    ) {
        $this->fetch = $fetch ?? self::get(...);
        $this->datacenters = new DatacenterNames($datacenterNames);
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
        $results[] = $this->source(
            'dbip-asn',
            self::DBIP_FILE,
            fn (): array => $this->monthly(self::DBIP_URL, $month),
            fn (string $path): \Generator => $this->dbip($path),
            fn (\Generator $ranges): int => $this->store->replaceNetworks('dbip-asn', $ranges),
        );
        if ($this->geo && $this->store instanceof Countries) {
            $countries = $this->store;
            $results[] = $this->source(
                'dbip-country',
                self::COUNTRY_FILE,
                fn (): array => $this->monthly(self::DBIP_COUNTRY_URL, $month),
                fn (string $path): \Generator => $this->country($path),
                static fn (\Generator $ranges): int => $countries->replaceCountries($ranges),
            );
        }
        foreach (self::CLOUDS as $source => [$url, $file, $name]) {
            $results[] = $this->source(
                $source,
                $file,
                fn (): array => [$url, ($this->fetch)($url)],
                static fn (string $path): \Generator => self::cloud($path, $name, str_ends_with($file, '.json')),
                fn (\Generator $ranges): int => $this->store->replaceNetworks($source, $ranges),
            );
        }
        $results[] = $this->spam();

        return $results;
    }

    /**
     * A monthly DB-IP file: this month's, or last month's while this month's is not out yet.
     *
     * @return array{string, string} [url, body]
     */
    private function monthly(string $pattern, \DateTimeImmutable $month): array
    {
        $url = sprintf($pattern, $month->format('Y-m'));
        try {
            return [$url, ($this->fetch)($url)];
        } catch (\Throwable $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            $url = sprintf($pattern, $month->modify('first day of last month')->format('Y-m'));

            return [$url, ($this->fetch)($url)];
        }
    }

    /**
     * The referrer spam list into lists_dir: the file only. It is kept when it holds a host
     * (segments is the number of hosts); a download without one leaves the last file.
     *
     * @return array{source: string, ok: bool, segments: int, detail: string}
     */
    private function spam(): array
    {
        $part = $this->dir . '/' . self::SPAM_FILE . '.part';
        try {
            $body = ($this->fetch)(self::SPAM_URL);
            $hosts = 0;
            foreach (preg_split('/\R/', $body) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '' && !str_starts_with($line, '#') && preg_match('/^[a-z0-9.-]+$/i', $line) === 1) {
                    $hosts++;
                }
            }
            if ($hosts === 0) {
                throw new \RuntimeException(self::SPAM_URL . ' held no host.');
            }
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
                throw new \RuntimeException("lists_dir {$this->dir} could not be created.");
            }
            if (@file_put_contents($part, $body) === false) {
                throw new \RuntimeException("{$part} could not be written.");
            }
            if (!@rename($part, $this->dir . '/' . self::SPAM_FILE)) {
                throw new \RuntimeException(self::SPAM_FILE . " could not be replaced in {$this->dir}.");
            }

            return ['source' => 'referrer-spam', 'ok' => true, 'segments' => $hosts, 'detail' => self::SPAM_URL];
        } catch (\Throwable $e) {
            if (is_file($part)) {
                @unlink($part);
            }

            return ['source' => 'referrer-spam', 'ok' => false, 'segments' => 0, 'detail' => $e->getMessage()];
        }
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
     * @param \Closure(string): \Generator<int, array<string, mixed>> $parse the file's ranges, one at a time
     * @param \Closure(\Generator): int $import stores them, returns the count
     * @return array{source: string, ok: bool, segments: int, detail: string}
     */
    private function source(string $source, string $file, \Closure $download, \Closure $parse, \Closure $import): array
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
            $segments = $import($ranges);
            if (!@rename($part, $this->dir . '/' . $file)) {
                // Imported; only the copy kept for the next run is the old one.
                @unlink($part);

                return ['source' => $source, 'ok' => true, 'segments' => $segments, 'detail' => "{$url} (imported; {$file} could not be replaced in {$this->dir})"];
            }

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
                    'datacenter' => $this->datacenters->matches($name),
                ];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * DB-IP's country CSV (gzip): start, end, country code. Lines that are no range are passed over.
     *
     * @return \Generator<int, array{start_hex: string, end_hex: string, code: string}>
     */
    private function country(string $path): \Generator
    {
        $handle = @fopen('compress.zlib://' . $path, 'r');
        if ($handle === false) {
            throw new \RuntimeException('The DB-IP country file could not be opened.');
        }
        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if (count($row) < 3 || !is_string($row[0]) || !is_string($row[1]) || !is_string($row[2])) {
                    continue;
                }
                $start = self::hex($row[0]);
                $end = self::hex($row[1]);
                $code = strtoupper(trim($row[2]));
                if ($start === null || $end === null || strcmp($start, $end) > 0 || preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                    continue;
                }
                yield ['start_hex' => $start, 'end_hex' => $end, 'code' => $code];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * A cloud's list: JSON (AWS, Google Cloud, Oracle) or CSV with the CIDR first (DigitalOcean),
     * as $json says (CLOUDS' file names: .json or .csv).
     *
     * @return \Generator<int, array{start_hex: string, end_hex: string, asn: ?int, name: string, datacenter: bool}>
     */
    private static function cloud(string $path, string $name, bool $json): \Generator
    {
        $content = (string) file_get_contents($path);
        $blocks = [];
        if ($json) {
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
}
