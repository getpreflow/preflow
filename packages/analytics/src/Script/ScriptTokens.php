<?php

declare(strict_types=1);

namespace Preflow\Analytics\Script;

use Preflow\Core\Security\AppKey;

/**
 * The token the page script sends back with its beacon: it names the one raw row the page's
 * request is stored as, and only the server can make one.
 *
 * A token is `base64url(id . expiry) . '.' . base64url(mac)`: id is 16 random bytes (the row's id,
 * as 32 hex characters), expiry a Unix time as an unsigned 32-bit big-endian number (TTL seconds
 * after it was issued), mac the first 16 bytes of HMAC-SHA256 over 'analytics-script' and those
 * 20 bytes, keyed with app.key. A visitor can neither pick a row nor make a token for one, and a
 * token stops working after two hours. It is single use because the store takes one beacon per
 * row (Store\Beacons), not because anything here remembers it.
 *
 * One instance serves the whole process, so it holds the current request's token: issue() makes
 * it on the first call (analytics_script() printing it, or the page cache filling a stored page),
 * and AnalyticsObserver take()s it when the response is seen, so the next request starts empty.
 * A key that can't sign (AppKey::canSign(): empty, short or public) issues nothing: anyone could
 * forge a token then, so the script stays off.
 *
 * @since 0.106.0
 */
final class ScriptTokens
{
    /** How long a token is accepted, in seconds. */
    public const int TTL = 7200;

    private const string CONTEXT = 'analytics-script';

    /** @var array{id: string, token: string}|null */
    private ?array $current = null;

    /** @param \Closure(): int $now the current Unix time */
    public function __construct(
        #[\SensitiveParameter] private readonly string $secret,
        private readonly \Closure $now,
    ) {
    }

    public function canSign(): bool
    {
        return AppKey::canSign($this->secret);
    }

    /** The current request's token, made on the first call; null when the key can't sign. */
    public function issue(): ?string
    {
        if ($this->current !== null) {
            return $this->current['token'];
        }
        if (!$this->canSign()) {
            return null;
        }
        $id = random_bytes(16);
        $payload = $id . pack('N', ($this->now)() + self::TTL);
        $token = self::encode($payload) . '.' . self::encode($this->mac($payload));
        $this->current = ['id' => bin2hex($id), 'token' => $token];

        return $token;
    }

    /** The token issued for the current request so far, or null. */
    public function current(): ?string
    {
        return $this->current['token'] ?? null;
    }

    /**
     * The current request's token and its row id, forgotten here, so it can never go to the
     * next request; null when none was issued.
     *
     * @return array{id: string, token: string}|null
     */
    public function take(): ?array
    {
        $current = $this->current;
        $this->current = null;

        return $current;
    }

    /** The row id a token names (32 hex), or null: wrong shape, wrong signature, expired, or a key that can't sign. */
    public function verify(string $token): ?string
    {
        // 20 bytes are 27 base64url characters, 16 are 22.
        if (!$this->canSign() || preg_match('/^[A-Za-z0-9_-]{27}\.[A-Za-z0-9_-]{22}$/', $token) !== 1) {
            return null;
        }
        [$payloadText, $macText] = explode('.', $token);
        $payload = self::decode($payloadText);
        $mac = self::decode($macText);
        // Only the canonical spelling: the unused bits of the last character must be zero.
        if ($payload === null || $mac === null || self::encode($payload) !== $payloadText || self::encode($mac) !== $macText) {
            return null;
        }
        if (!hash_equals($this->mac($payload), $mac)) {
            return null;
        }
        $unpacked = unpack('N', substr($payload, 16, 4));
        if ($unpacked === false || !is_int($unpacked[1] ?? null)) {
            return null;
        }
        $expiry = $unpacked[1];
        if ($expiry <= ($this->now)()) {
            return null;
        }

        return bin2hex(substr($payload, 0, 16));
    }

    private function mac(string $payload): string
    {
        return substr(hash_hmac('sha256', self::CONTEXT . $payload, $this->secret, true), 0, 16);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): ?string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
