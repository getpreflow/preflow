<?php

declare(strict_types=1);

namespace Preflow\Testing;

use Preflow\Core\Application;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The cookies a browser would keep between requests, for a test that sends several requests to
 * one app. send() gives each request the cookies that match its path (as cookie params, the way
 * the server fills them from $_COOKIE, and as a Cookie header) and keeps every cookie the
 * response sets; a cookie with Max-Age 0 or an expiry in the past is removed.
 *
 *     $jar = new CookieJar();
 *     $jar->send($app, $loginPost);           // the response sets the session cookie
 *     $page = $jar->send($app, $nextRequest); // the next request brings it: the same session
 *
 * Since 0.105 a session takes its id from the request's cookie, so a request without it gets a
 * new session: what a browser does, and what a test does with this jar.
 *
 * @since 0.105.0
 */
final class CookieJar
{
    /** @var array<string, array{name: string, value: string, path: string}> keyed by name and path */
    private array $cookies = [];

    /**
     * Sends $request with the jar's cookies for its path (a cookie the request already carries
     * wins), keeps what the response sets, and returns the response.
     */
    public function send(Application|RequestHandlerInterface $to, ServerRequestInterface $request): ResponseInterface
    {
        $response = $to->handle($this->withCookies($request));
        $this->keep($response, $request->getUri()->getPath());

        return $response;
    }

    /** $request with the jar's cookies for its path; a cookie the request already carries wins. */
    public function withCookies(ServerRequestInterface $request): ServerRequestInterface
    {
        $cookies = $this->for($request->getUri()->getPath());
        if ($cookies === []) {
            return $request;
        }
        $params = $request->getCookieParams() + $cookies;
        $header = implode('; ', array_map(static fn (string $name, string $value): string => $name . '=' . rawurlencode($value), array_keys($params), $params));

        return $request->withCookieParams($params)->withHeader('Cookie', $header);
    }

    /** Keeps the cookies $response sets (for a request to $path) and drops the ones it expires. */
    public function keep(ResponseInterface $response, string $path = '/'): void
    {
        foreach ($response->getHeader('Set-Cookie') as $line) {
            $this->store($line, $path);
        }
    }

    /** Sets a cookie, as a response's Set-Cookie would. */
    public function set(string $name, string $value, string $path = '/'): void
    {
        $this->cookies[$name . ';' . $path] = ['name' => $name, 'value' => $value, 'path' => $path];
    }

    /** Forgets every cookie: a new browser. */
    public function clear(): void
    {
        $this->cookies = [];
    }

    /** The value of the cookie $name a request to $path would bring, null without one. */
    public function value(string $name, string $path = '/'): ?string
    {
        return $this->for($path)[$name] ?? null;
    }

    /**
     * The cookies a request to $path brings: name => value (decoded, as PHP gives $_COOKIE). Of two
     * with one name, the one with the longer path comes first and wins, as in a browser.
     *
     * @return array<string, string>
     */
    public function for(string $path): array
    {
        $matching = array_filter($this->cookies, static fn (array $c): bool => self::pathMatches($path, $c['path']));
        usort($matching, static fn (array $a, array $b): int => strlen($b['path']) <=> strlen($a['path']));
        $cookies = [];
        foreach ($matching as $cookie) {
            $cookies[$cookie['name']] ??= $cookie['value'];
        }

        return $cookies;
    }

    /**
     * Stores a PHP session holding $data (PHP's save handler, as NativeSession uses it), puts its
     * cookie $name into the jar, and returns its id: a test starts signed in without a login
     * request. Leaves no session open.
     *
     * @param array<string, mixed> $data
     */
    public function storeSession(string $name, array $data, string $path = '/'): string
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $cookies = ini_get('session.use_cookies');
        ini_set('session.use_cookies', '0');
        $limiter = session_cache_limiter('');
        $oldName = session_name($name);
        session_id((string) session_create_id());
        session_start();
        $_SESSION = $data + ['_flash' => ['current' => [], 'previous' => []]];
        $id = (string) session_id();
        session_write_close();
        $_SESSION = [];
        session_cache_limiter((string) $limiter);
        ini_set('session.use_cookies', (string) $cookies);
        if (is_string($oldName)) {
            session_name($oldName);
        }
        $this->set($name, $id, $path);

        return $id;
    }

    private function store(string $line, string $requestPath): void
    {
        $parts = array_map('trim', explode(';', $line));
        $pair = array_shift($parts);
        if (!str_contains($pair, '=')) {
            return;
        }
        [$name, $value] = explode('=', $pair, 2);
        $name = trim($name);
        if ($name === '') {
            return;
        }
        $path = null;
        $expired = false;
        $maxAgeSeen = false;
        foreach ($parts as $attribute) {
            [$key, $val] = array_pad(explode('=', $attribute, 2), 2, '');
            $key = strtolower(trim($key));
            $val = trim($val);
            if ($key === 'path' && str_starts_with($val, '/')) {
                $path = $val;
            } elseif ($key === 'max-age' && preg_match('/^-?\d+$/', $val) === 1) {
                $maxAgeSeen = true;
                $expired = (int) $val <= 0;
            } elseif ($key === 'expires' && !$maxAgeSeen) {
                $time = strtotime($val);
                $expired = $time !== false && $time <= time();
            }
        }
        // RFC 6265 default-path: the request path up to its last slash.
        $path ??= ($slash = strrpos($requestPath, '/')) !== false && $slash > 0 ? substr($requestPath, 0, $slash) : '/';
        $key = $name . ';' . $path;
        if ($expired) {
            unset($this->cookies[$key]);

            return;
        }
        $this->cookies[$key] = ['name' => $name, 'value' => urldecode($value), 'path' => $path];
    }

    private static function pathMatches(string $requestPath, string $cookiePath): bool
    {
        $requestPath = $requestPath === '' ? '/' : $requestPath;
        if ($requestPath === $cookiePath) {
            return true;
        }

        return str_starts_with($requestPath, $cookiePath)
            && (str_ends_with($cookiePath, '/') || $requestPath[strlen($cookiePath)] === '/');
    }
}
