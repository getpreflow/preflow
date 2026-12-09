<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Session;

/**
 * PHP's own session (session_start(), $_SESSION, the configured save handler).
 *
 * Since 0.105.0 it is a RequestSession: SessionMiddleware starts it with the id the request's
 * session cookie holds (startWithCookie()) and puts its cookie and cache headers on the response
 * (responseHeaders()); PHP neither reads $_COOKIE nor sends a header itself for it. The cookie and
 * the cache headers are the ones PHP sent: the cookie with `expires` and `Max-Age` when `lifetime`
 * > 0, `path` (default `/`), `domain`, `secure`, `HttpOnly` (default on), `SameSite` (default
 * `Lax`); the headers of session.cache_limiter (by default `nocache`). start() (no request) still
 * lets PHP do both, as before. close() ends the request's session, so the next start begins again.
 */
final class NativeSession implements SessionInterface, CurrentFlashes, RequestSession
{
    /** The Expires header PHP's nocache and private cache limiters send. */
    private const string PAST = 'Thu, 19 Nov 1981 08:52:00 GMT';

    /** An HTTP date (RFC 7231 IMF-fixdate) for gmdate(), as PHP writes it in the cookie and cache headers. */
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    /** Whether the session was started (it stays so after close(), until the next start). */
    private bool $started = false;

    /** Whether the session is open: started and not closed since. */
    private bool $open = false;

    /** Whether the open (or last) session was started from the request: startWithCookie(). */
    private bool $fromRequest = false;

    /** Whether the session cookie must be sent: a new or changed id. */
    private bool $cookieDue = false;

    /** session.cache_limiter when the session started from the request. */
    private string $cacheLimiter = '';

    /** @var array<string, string> the ini values startWithCookie() changed, restored by close() */
    private array $ini = [];

    /**
     * @param array{
     *   lifetime?: int,
     *   path?: string,
     *   domain?: string,
     *   secure?: bool,
     *   httponly?: bool,
     *   samesite?: string,
     *   cookie?: string,
     * } $config
     */
    public function __construct(private readonly array $config = []) {}

    public function start(): void
    {
        if ($this->open) {
            return;
        }

        $options = [];

        if (isset($this->config['lifetime'])) {
            $options['cookie_lifetime'] = $this->config['lifetime'];
        }
        if (isset($this->config['path'])) {
            $options['cookie_path'] = $this->config['path'];
        }
        if (isset($this->config['domain'])) {
            $options['cookie_domain'] = $this->config['domain'];
        }
        if (isset($this->config['secure'])) {
            $options['cookie_secure'] = $this->config['secure'];
        }
        if (isset($this->config['httponly'])) {
            $options['cookie_httponly'] = $this->config['httponly'];
        }
        if (isset($this->config['samesite'])) {
            $options['cookie_samesite'] = $this->config['samesite'];
        }

        if (isset($this->config['cookie'])) {
            session_name($this->config['cookie']);
        }

        // Set cookie params at INI level so session_regenerate_id() uses them too
        // (session_start options only apply to the initial cookie, not regenerated ones)
        session_set_cookie_params([
            'lifetime' => $this->config['lifetime'] ?? 0,
            'path' => $this->config['path'] ?? '/',
            'domain' => $this->config['domain'] ?? '',
            'secure' => $this->config['secure'] ?? false,
            'httponly' => $this->config['httponly'] ?? true,
            'samesite' => $this->config['samesite'] ?? 'Lax',
        ]);

        session_start($options);

        if (!isset($_SESSION['_flash'])) {
            $_SESSION['_flash'] = ['current' => [], 'previous' => []];
        }

        $this->started = $this->open = true;
        $this->fromRequest = $this->cookieDue = false;
    }

    /**
     * Starts the session with the id of the request's session cookie: PHP's cookie and cache
     * limiter output are off for it (session.use_cookies 0, session.cache_limiter ''), and so is
     * session.use_trans_sid (with cookies off it would write the id into the page's links);
     * close() restores the three. responseHeaders() gives what PHP would have sent. An id PHP would not accept (characters
     * other than a-z, A-Z, 0-9, ',' and '-', or longer than 256), and no id, start a new session;
     * session.use_strict_mode still replaces an unknown one.
     *
     * @since 0.105.0
     */
    public function startWithCookie(?string $id): void
    {
        if ($this->open) {
            return;
        }
        // A session left open (by code that started one itself) would be resumed: end it first.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $this->cacheLimiter = (string) ini_get('session.cache_limiter');
        foreach (['session.use_cookies' => '0', 'session.cache_limiter' => '', 'session.use_trans_sid' => '0'] as $name => $value) {
            $before = ini_get($name);
            if ($before !== false && $before !== $value && ini_set($name, $value) !== false) {
                $this->ini[$name] = $before;
            }
        }
        if (isset($this->config['cookie'])) {
            session_name($this->config['cookie']);
        }

        $valid = $id !== null && preg_match('/^[a-zA-Z0-9,-]{1,256}$/D', $id) === 1;
        // Never the id of an earlier request in this process (PHP keeps it after session_write_close()).
        session_id($valid ? $id : (string) session_create_id());
        session_start();

        if (!isset($_SESSION['_flash'])) {
            $_SESSION['_flash'] = ['current' => [], 'previous' => []];
        }

        $this->started = $this->open = $this->fromRequest = true;
        $this->cookieDue = !$valid || session_id() !== $id;
    }

    /**
     * The session cookie when it must be sent (a new or changed id: a new session, an id the store
     * replaced, regenerate(), invalidate()) and the cache headers of session.cache_limiter, for a
     * session started from the request (startWithCookie()); empty otherwise. A resumed session
     * sends no cookie, with a lifetime too, as PHP does: the cookie's expiry is the one it was
     * set with when the id was new.
     *
     * @since 0.105.0
     *
     * @return array<string, list<string>>
     */
    public function responseHeaders(): array
    {
        if (!$this->fromRequest) {
            return [];
        }
        $headers = [];
        $id = session_id();
        $lifetime = (int) ($this->config['lifetime'] ?? 0);
        if (is_string($id) && $id !== '' && $this->cookieDue) {
            $headers['Set-Cookie'] = [$this->cookie($id, $lifetime)];
        }

        return $headers + self::cacheHeaders($this->cacheLimiter);
    }

    public function getId(): string
    {
        return session_id();
    }

    public function regenerate(): void
    {
        // Only regenerate when a session is actually active. In web SAPI it always
        // is; under CLI (tests) session_start() may not activate, and calling
        // session_regenerate_id() then only emits a "no active session" warning.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            $this->cookieDue = true;
        }
    }

    public function invalidate(): void
    {
        $_SESSION = [];
        $_SESSION['_flash'] = ['current' => [], 'previous' => []];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            $this->cookieDue = true;
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function flash(string $key, mixed $value): void
    {
        $_SESSION['_flash']['current'][$key] = $value;
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return $_SESSION['_flash']['previous'][$key]
            ?? $_SESSION['_flash']['current'][$key]
            ?? $default;
    }

    /** @since 0.102.0 */
    public function currentFlash(string $key, mixed $default = null): mixed
    {
        return $_SESSION['_flash']['current'][$key] ?? $default;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function flashSuccess(string $message): void { $this->flash('success', $message); }

    public function flashError(string $message): void { $this->flash('error', $message); }

    public function flashInfo(string $message): void { $this->flash('info', $message); }

    public function flashWarning(string $message): void { $this->flash('warning', $message); }

    /**
     * Get all flash messages as [type => message] pairs.
     * Checks standard types: success, error, info, warning.
     */
    public function getFlashes(): array
    {
        $flashes = [];
        foreach (FlashType::cases() as $type) {
            $msg = $this->getFlash($type->value);
            if ($msg !== null) {
                $flashes[$type->value] = $msg;
            }
        }
        return $flashes;
    }

    public function ageFlash(): void
    {
        $_SESSION['_flash']['previous'] = $_SESSION['_flash']['current'];
        $_SESSION['_flash']['current'] = [];
    }

    /**
     * Writes and closes the session. Since 0.105.0 the next start() or startWithCookie() starts
     * again (one object serves request after request); isStarted() stays true until then.
     */
    public function close(): void
    {
        if ($this->open && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->open = false;
        foreach ($this->ini as $name => $value) {
            ini_set($name, $value);
        }
        $this->ini = [];
    }

    /** The Set-Cookie value PHP writes for the session cookie (ext/session's php_session_send_cookie()). */
    private function cookie(string $id, int $lifetime): string
    {
        $cookie = session_name() . '=' . urlencode($id);
        if ($lifetime > 0) {
            $cookie .= '; expires=' . gmdate(self::HTTP_DATE, time() + $lifetime) . '; Max-Age=' . $lifetime;
        }
        $path = (string) ($this->config['path'] ?? '/');
        if ($path !== '') {
            $cookie .= '; path=' . $path;
        }
        $domain = (string) ($this->config['domain'] ?? '');
        if ($domain !== '') {
            $cookie .= '; domain=' . $domain;
        }
        if ($this->config['secure'] ?? false) {
            $cookie .= '; secure';
        }
        if ($this->config['httponly'] ?? true) {
            $cookie .= '; HttpOnly';
        }
        $sameSite = (string) ($this->config['samesite'] ?? 'Lax');
        if ($sameSite !== '') {
            $cookie .= '; SameSite=' . $sameSite;
        }

        return $cookie;
    }

    /**
     * The headers PHP's cache limiter $limiter sends (ext/session's cache limiters), with
     * session.cache_expire; none for '' or a limiter PHP does not know.
     *
     * @return array<string, list<string>>
     */
    private static function cacheHeaders(string $limiter): array
    {
        $maxAge = (int) ini_get('session.cache_expire') * 60;
        $private = ['Cache-Control' => ['private, max-age=' . $maxAge]] + self::lastModified();

        return match (strtolower($limiter)) {
            'nocache' => [
                'Expires' => [self::PAST],
                'Cache-Control' => ['no-store, no-cache, must-revalidate'],
                'Pragma' => ['no-cache'],
            ],
            'private' => ['Expires' => [self::PAST]] + $private,
            'private_no_expire' => $private,
            'public' => [
                'Expires' => [gmdate(self::HTTP_DATE, time() + $maxAge)],
                'Cache-Control' => ['public, max-age=' . $maxAge],
            ] + self::lastModified(),
            default => [],
        };
    }

    /**
     * Last-Modified as PHP's public and private cache limiters send it: the running script's
     * modification time.
     *
     * @return array<string, list<string>>
     */
    private static function lastModified(): array
    {
        $script = $_SERVER['SCRIPT_FILENAME'] ?? null;
        $time = is_string($script) && is_file($script) ? filemtime($script) : false;

        return $time === false ? [] : ['Last-Modified' => [gmdate(self::HTTP_DATE, $time)]];
    }
}
