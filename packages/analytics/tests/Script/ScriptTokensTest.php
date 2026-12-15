<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Script;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Script\ScriptTokens;

final class ScriptTokensTest extends TestCase
{
    private const string KEY = 'script-tokens-test-key-0123456789abcdef';

    private int $now = 1_765_000_000;

    private function tokens(string $key = self::KEY): ScriptTokens
    {
        return new ScriptTokens($key, fn (): int => $this->now);
    }

    public function test_token_round_trips_to_its_id(): void
    {
        $tokens = $this->tokens();
        $this->assertTrue($tokens->canSign());
        $token = $tokens->issue();

        $this->assertIsString($token);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{27}\.[A-Za-z0-9_-]{22}$/', $token);
        $this->assertSame($token, $tokens->issue(), 'one token per request');
        $this->assertSame($token, $tokens->current());
        $id = $tokens->verify($token);
        $this->assertIsString($id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        $this->assertSame(bin2hex(substr(self::decode(explode('.', $token)[0]), 0, 16)), $id);
        $this->assertSame($id, $this->tokens()->verify($token), 'another instance with the same key verifies it');
        $this->assertSame($id, $this->tokens()->verify($token), 'verify does not consume (the store refuses a second beacon)');
    }

    public function test_tampered_or_foreign_token_is_refused(): void
    {
        $tokens = $this->tokens();
        $token = (string) $tokens->issue();

        for ($i = 0; $i < strlen($token); $i++) {
            if ($token[$i] === '.') {
                continue;
            }
            $flipped = $token;
            $flipped[$i] = $token[$i] === 'A' ? 'B' : 'A';
            $this->assertNull($tokens->verify($flipped), "char {$i} flipped");
        }
        $this->assertNull($this->tokens('another-key-for-another-site-0123456789')->verify($token), 'another secret');
        $foreign = (string) $this->tokens('another-key-for-another-site-0123456789')->issue();
        $this->assertNull($tokens->verify($foreign));
        foreach (['', '.', 'abc', $token . 'x', ' ' . $token, explode('.', $token)[0], str_replace('.', '', $token), $token . '.' . explode('.', $token)[1], "\0" . $token] as $bad) {
            $this->assertNull($tokens->verify($bad), var_export($bad, true));
        }
    }

    public function test_expired_token_is_refused(): void
    {
        $tokens = $this->tokens();
        $token = (string) $tokens->issue();

        $this->now += ScriptTokens::TTL - 1;
        $this->assertNotNull($tokens->verify($token));
        $this->now += 2; // 7201 s after issue
        $this->assertNull($tokens->verify($token));
        $this->assertSame(7200, ScriptTokens::TTL);
    }

    public function test_take_forgets_the_token(): void
    {
        $tokens = $this->tokens();
        $this->assertNull($tokens->take(), 'nothing issued yet');
        $token = (string) $tokens->issue();

        $taken = $tokens->take();
        $this->assertSame(['id' => $tokens->verify($token), 'token' => $token], $taken);
        $this->assertNull($tokens->current());
        $this->assertNull($tokens->take());
        $next = $tokens->issue();
        $this->assertNotSame($token, $next, 'the next request gets a new one');
    }

    public function test_default_or_empty_key_cannot_sign(): void
    {
        foreach (['', '   ', 'preflow-default-key-change-me!!', 'change-this-to-a-random-32-char-string!', 'short-key'] as $key) {
            $tokens = $this->tokens($key);
            $this->assertFalse($tokens->canSign(), var_export($key, true));
            $this->assertNull($tokens->issue());
            $this->assertNull($tokens->current());
            $this->assertNull($tokens->take());
        }
        // A token signed with a public key is refused too (anyone could make one).
        $forged = self::encode(random_bytes(16) . pack('N', $this->now + 100));
        $forged .= '.' . self::encode(substr(hash_hmac('sha256', 'analytics-script' . self::decode($forged), '', true), 0, 16));
        $this->assertNull($this->tokens('')->verify($forged));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
