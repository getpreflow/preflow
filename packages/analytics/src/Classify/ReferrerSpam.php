<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

/**
 * Hosts that fake a referrer to get a link into a site's statistics. A request whose referrer is
 * one of them, or a subdomain of one, is a bot (Classifier: ref:spam). The list is a file with one
 * host per line (blank lines and lines starting with # are skipped), kept in lists_dir as
 * referrer-spam.txt. A missing or unreadable file is an empty list: the list is optional and
 * nothing is matched without it.
 *
 * @since 0.107.0
 */
final class ReferrerSpam
{
    /** @param array<string, true> $hosts lowercase host => true (fromFile() builds it; none matches nothing) */
    public function __construct(private readonly array $hosts = [])
    {
    }

    /** @param string|null $path the list file; null, missing or unreadable matches nothing */
    public static function fromFile(?string $path): self
    {
        $lines = $path !== null && is_file($path) && is_readable($path) ? @file($path, FILE_IGNORE_NEW_LINES) : false;
        $hosts = [];
        foreach ($lines === false ? [] : $lines as $line) {
            $host = strtolower(trim($line));
            if ($host !== '' && !str_starts_with($host, '#')) {
                $hosts[$host] = true;
            }
        }

        return new self($hosts);
    }

    /** @param string|null $referrer host and path as stored */
    public function matches(?string $referrer): bool
    {
        if ($this->hosts === [] || $referrer === null) {
            return false;
        }
        $host = strtolower(explode('/', trim($referrer), 2)[0]);
        $host = rtrim(preg_replace('/:\d+$/', '', $host) ?? $host, '.');
        // The host, then each parent domain: sub.spam.example matches spam.example.
        while ($host !== '') {
            if (isset($this->hosts[$host])) {
                return true;
            }
            $dot = strpos($host, '.');
            if ($dot === false) {
                return false;
            }
            $host = substr($host, $dot + 1);
        }

        return false;
    }
}
