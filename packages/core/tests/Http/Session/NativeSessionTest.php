<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http\Session;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\Session\NativeSession;
use Preflow\Core\Http\Session\FlashType;
use Preflow\Core\Http\Session\RequestSession;
use Preflow\Testing\ChecksFrameBalance;

final class NativeSessionTest extends TestCase
{
    use ChecksFrameBalance;

    #[RunInSeparateProcess]
    public function test_start_and_get_set(): void
    {
        $session = new NativeSession();
        $session->start();

        $this->assertTrue($session->isStarted());

        $session->set('user', 'alice');
        $this->assertSame('alice', $session->get('user'));
        $this->assertNull($session->get('missing'));
        $this->assertSame('default', $session->get('missing', 'default'));
    }

    #[RunInSeparateProcess]
    public function test_has_and_remove(): void
    {
        $session = new NativeSession();
        $session->start();

        $session->set('key', 'value');
        $this->assertTrue($session->has('key'));

        $session->remove('key');
        $this->assertFalse($session->has('key'));
        $this->assertNull($session->get('key'));
    }

    #[RunInSeparateProcess]
    public function test_regenerate_changes_id_but_keeps_data(): void
    {
        $session = new NativeSession();
        $session->start();

        $session->set('role', 'admin');
        $oldId = $session->getId();

        $session->regenerate();

        $this->assertNotSame($oldId, $session->getId());
        $this->assertSame('admin', $session->get('role'));
    }

    #[RunInSeparateProcess]
    public function test_invalidate_clears_data_and_changes_id(): void
    {
        $session = new NativeSession();
        $session->start();

        $session->set('secret', 'value');
        $oldId = $session->getId();

        $session->invalidate();

        $this->assertNotSame($oldId, $session->getId());
        $this->assertNull($session->get('secret'));
        $this->assertFalse($session->has('secret'));
    }

    #[RunInSeparateProcess]
    public function test_flash_data_readable_in_same_request(): void
    {
        $session = new NativeSession();
        $session->start();

        $session->flash('notice', 'Saved successfully');

        $this->assertSame('Saved successfully', $session->getFlash('notice'));
        $this->assertNull($session->getFlash('missing'));
        $this->assertSame('nope', $session->getFlash('missing', 'nope'));
    }

    #[RunInSeparateProcess]
    public function test_typed_flash_helpers_set_and_retrieve(): void
    {
        $session = new NativeSession();
        $session->start();

        $session->flashSuccess('Record saved.');
        $session->flashError('Something went wrong.');
        $session->flashInfo('Note this.');
        $session->flashWarning('Be careful.');

        $this->assertSame('Record saved.', $session->getFlash('success'));
        $this->assertSame('Something went wrong.', $session->getFlash('error'));
        $this->assertSame('Note this.', $session->getFlash('info'));
        $this->assertSame('Be careful.', $session->getFlash('warning'));
    }

    #[RunInSeparateProcess]
    public function test_get_flashes_returns_all_standard_types(): void
    {
        $session = new NativeSession();
        $session->start();

        $session->flashSuccess('All good.');
        $session->flashError('Failure.');
        $session->flashInfo('FYI.');
        $session->flashWarning('Watch out.');

        $flashes = $session->getFlashes();

        $this->assertSame([
            'success' => 'All good.',
            'error'   => 'Failure.',
            'info'    => 'FYI.',
            'warning' => 'Watch out.',
        ], $flashes);
    }

    #[RunInSeparateProcess]
    public function test_get_flashes_omits_unset_types(): void
    {
        $session = new NativeSession();
        $session->start();

        $session->flashSuccess('Only success set.');

        $flashes = $session->getFlashes();

        $this->assertArrayHasKey('success', $flashes);
        $this->assertArrayNotHasKey('error', $flashes);
        $this->assertArrayNotHasKey('info', $flashes);
        $this->assertArrayNotHasKey('warning', $flashes);
    }

    // -----------------------------------------------------------------------
    // The id from the request's cookie, the cookie and cache headers as an answer (0.105)
    // -----------------------------------------------------------------------

    #[RunInSeparateProcess]
    public function test_a_request_without_the_cookie_never_resumes_the_previous_session(): void
    {
        $session = new NativeSession(['cookie' => 'sess']);
        $this->assertInstanceOf(RequestSession::class, $session);

        $session->startWithCookie(null);
        $session->set('user', 'alice');
        $first = $session->getId();
        $session->close();

        // The same instance, the same process: the next request brings no cookie.
        $session->startWithCookie(null);
        $this->assertNotSame($first, $session->getId(), 'a new id, never the previous one');
        $this->assertNull($session->get('user'), 'a new, empty session');
        $this->assertSame('sess=' . $session->getId() . '; path=/; HttpOnly; SameSite=Lax', $session->responseHeaders()['Set-Cookie'][0] ?? null);
        $session->close();

        // With the first request's cookie, its session again.
        $session->startWithCookie($first);
        $this->assertSame($first, $session->getId());
        $this->assertSame('alice', $session->get('user'));
        $session->close();
    }

    #[RunInSeparateProcess]
    public function test_a_resumed_session_is_never_shared_with_the_next_request_without_a_cookie(): void
    {
        $a = (new \Preflow\Testing\CookieJar())->storeSession('sess', ['user' => 'alice']);
        $session = new NativeSession(['cookie' => 'sess']);

        // Request 1 brings cookie A.
        $session->startWithCookie($a);
        $this->assertSame($a, $session->getId());
        $this->assertSame('alice', $session->get('user'));
        $session->set('seen', true);
        $session->close();

        // Request 2 brings none: it starts afresh, never A's id or data.
        $session->startWithCookie(null);
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertNotSame($a, $session->getId());
        $this->assertNull($session->get('user'));
        $this->assertNull($session->get('seen'));
        $session->close();
    }

    #[RunInSeparateProcess]
    public function test_an_invalid_or_unknown_id_gets_a_new_session(): void
    {
        $session = new NativeSession(['cookie' => 'sess']);
        foreach (['../x', str_repeat('a', 300), '', 'a b', "a\0b"] as $bad) {
            $session->startWithCookie($bad);
            $id = $session->getId();
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9,-]{1,256}$/', $id, var_export($bad, true));
            $this->assertNotSame($bad, $id);
            $this->assertSame('sess=' . urlencode($id) . '; path=/; HttpOnly; SameSite=Lax', $session->responseHeaders()['Set-Cookie'][0] ?? null, 'the new id is sent');
            $session->close();
        }

        // Without strict mode PHP accepts an unknown id that looks valid (as it did from $_COOKIE): no cookie.
        ini_set('session.use_strict_mode', '0');
        $unknown = 'abcdef0123456789abcdef0123456789';
        $session->startWithCookie($unknown);
        $this->assertSame($unknown, $session->getId());
        $this->assertArrayNotHasKey('Set-Cookie', $session->responseHeaders());
        $session->close();

        // With strict mode it is replaced, and the replacement's cookie is sent.
        ini_set('session.use_strict_mode', '1');
        $other = 'fedcba9876543210fedcba9876543210';
        $session->startWithCookie($other);
        $this->assertNotSame($other, $session->getId());
        $this->assertSame('sess=' . $session->getId() . '; path=/; HttpOnly; SameSite=Lax', $session->responseHeaders()['Set-Cookie'][0] ?? null);
        $session->close();
    }

    #[RunInSeparateProcess]
    public function test_regenerate_sends_the_new_id(): void
    {
        $session = new NativeSession(['cookie' => 'sess']);
        $session->startWithCookie(null);
        $session->set('role', 'admin');
        $first = $session->getId();
        $session->close();

        foreach (['regenerate', 'invalidate'] as $method) {
            $session->startWithCookie($first);
            $this->assertArrayNotHasKey('Set-Cookie', $session->responseHeaders(), $method . ': a resumed session sends no cookie (lifetime 0)');
            $session->{$method}();
            $this->assertNotSame($first, $session->getId(), $method);
            $this->assertSame(['sess=' . $session->getId() . '; path=/; HttpOnly; SameSite=Lax'], $session->responseHeaders()['Set-Cookie'] ?? null, $method . ': the new id, once');
            $first = $session->getId();
            $session->close();
        }
        $session->startWithCookie($first);
        $this->assertNull($session->get('role'), 'invalidate() emptied it');
        $session->close();
    }

    #[RunInSeparateProcess]
    public function test_cookie_attributes_match_php(): void
    {
        $session = new NativeSession(['lifetime' => 7200, 'path' => '/folio', 'secure' => true, 'samesite' => 'Lax', 'cookie' => 'sm_admin']);
        $session->startWithCookie(null);
        $id = $session->getId();
        $before = time();
        [$cookie] = $session->responseHeaders()['Set-Cookie'];
        $session->close();

        $this->assertSame(1, preg_match('/^sm_admin=([^;]+); expires=([^;]+); Max-Age=7200; path=\/folio; secure; HttpOnly; SameSite=Lax$/', $cookie, $m), $cookie);
        $this->assertSame($id, $m[1]);
        // RFC 7231 (IMF-fixdate), as PHP writes it: now + lifetime.
        $this->assertMatchesRegularExpression('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{2} (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}:\d{2} GMT$/', $m[2]);
        $expires = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $m[2], new \DateTimeZone('UTC'));
        $this->assertNotFalse($expires);
        $this->assertEqualsWithDelta($before + 7200, $expires->getTimestamp(), 2);

        // A resumed session sends no cookie, with a lifetime too (as PHP 8.4/8.5 do): only the cache headers.
        $session->startWithCookie($id);
        $this->assertSame($id, $session->getId());
        $this->assertArrayNotHasKey('Set-Cookie', $session->responseHeaders());
        $this->assertSame(['Expires', 'Cache-Control', 'Pragma'], array_keys($session->responseHeaders()));
        $session->close();

        // A domain, no HttpOnly, no SameSite.
        $plain = new NativeSession(['domain' => 'example.com', 'httponly' => false, 'samesite' => '', 'cookie' => 'plain']);
        $plain->startWithCookie(null);
        $this->assertSame(['plain=' . $plain->getId() . '; path=/; domain=example.com'], $plain->responseHeaders()['Set-Cookie']);
        $plain->close();
    }

    #[RunInSeparateProcess]
    public function test_cache_headers_follow_the_cache_limiter(): void
    {
        $session = new NativeSession(['cookie' => 'sess']);
        $this->assertSame([], $session->responseHeaders(), 'never started: nothing');

        // nocache (PHP's default): the three headers PHP sent.
        $this->assertSame('nocache', ini_get('session.cache_limiter'));
        $session->startWithCookie(null);
        $headers = $session->responseHeaders();
        $session->close();
        unset($headers['Set-Cookie']);
        $this->assertSame([
            'Expires' => ['Thu, 19 Nov 1981 08:52:00 GMT'],
            'Cache-Control' => ['no-store, no-cache, must-revalidate'],
            'Pragma' => ['no-cache'],
        ], $headers);
        $this->assertSame('nocache', ini_get('session.cache_limiter'), 'the limiter is back after close()');

        ini_set('session.cache_expire', '30');
        $limiters = [
            'private_no_expire' => ['Cache-Control' => ['private, max-age=1800']],
            'private' => ['Expires' => ['Thu, 19 Nov 1981 08:52:00 GMT'], 'Cache-Control' => ['private, max-age=1800']],
            'public' => ['Cache-Control' => ['public, max-age=1800']],
            '' => [],
            'unknown' => [],
        ];
        foreach ($limiters as $limiter => $expected) {
            ini_set('session.cache_limiter', $limiter);
            $session->startWithCookie(null);
            $headers = $session->responseHeaders();
            $session->close();
            unset($headers['Set-Cookie'], $headers['Last-Modified']);
            if ($limiter === 'public') {
                $expires = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $headers['Expires'][0] ?? '', new \DateTimeZone('UTC'));
                $this->assertNotFalse($expires);
                $this->assertEqualsWithDelta(time() + 1800, $expires->getTimestamp(), 2);
                unset($headers['Expires']);
            }
            $this->assertSame($expected, $headers, $limiter);
        }
    }

    #[RunInSeparateProcess]
    public function test_no_php_warning_or_header_under_cli(): void
    {
        $problems = [];
        set_error_handler(static function (int $no, string $message) use (&$problems): bool {
            $problems[] = $message;

            return true;
        });
        try {
            $session = new NativeSession(['lifetime' => 7200, 'path' => '/folio', 'secure' => true, 'cookie' => 'sm_admin']);
            $session->startWithCookie(null);
            $session->set('a', 1);
            $id = $session->getId();
            $session->responseHeaders();
            $session->close();
            $session->startWithCookie($id);
            $session->regenerate();
            $session->invalidate();
            $session->responseHeaders();
            $session->close();
            $session->startWithCookie('../bad');
            $session->close();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $problems);
        $this->assertSame([], headers_list(), 'PHP sends nothing itself');
    }

    #[RunInSeparateProcess]
    public function test_start_after_close_begins_again(): void
    {
        $session = new NativeSession();
        $session->start();
        $session->set('k', 'v');
        $session->close();
        $this->assertTrue($session->isStarted(), 'still reports the request\'s session after close(), as before');
        $this->assertSame(PHP_SESSION_NONE, session_status());

        $session->start();
        $this->assertSame(PHP_SESSION_ACTIVE, session_status(), 'the next start() begins again');
        $this->assertSame('v', $session->get('k'));
        $session->close();
    }
}
