<?php

declare(strict_types=1);

namespace Preflow\Core\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The client's address, as the web server saw it: REMOTE_ADDR from the request's server params,
 * never a forwarded header (X-Forwarded-For, X-Real-IP, Forwarded), which any client can send.
 * A site behind a proxy sets REMOTE_ADDR in its server config. Keep the address in memory only:
 * hash it (with network()) before anything is stored or logged.
 *
 * @since 0.98.0
 */
final class ClientIp
{
    /** REMOTE_ADDR, or null when the request has none (a console render, a test). */
    public static function of(ServerRequestInterface $request): ?string
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    /**
     * The network a client counts as: an IPv6 address by its /64 prefix (one subscriber usually
     * holds a whole /64, "2001:db8:1:2::/64"), an IPv4-mapped IPv6 address as its IPv4 address,
     * IPv4 (and anything that is not IPv6) as it is.
     */
    public static function network(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $packed = (string) inet_pton($ip);
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
