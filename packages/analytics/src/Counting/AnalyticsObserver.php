<?php

declare(strict_types=1);

namespace Preflow\Analytics\Counting;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Script\ScriptTokens;
use Preflow\Core\Application;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Http\Api\ApiConfig;
use Preflow\Core\Http\ClientIp;
use Preflow\Core\Http\NonPublicPaths;
use Preflow\Core\Http\ResponseObserver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Decides from the request and the final response alone whether a request is counted, and as
 * what kind; the Recorder does the rest after the response has gone out.
 *
 * Counted: a GET answered 200 with text/html (html), text/markdown (markdown), text/plain on a
 * path ending /llms.txt or /llms-full.txt (llms), or an RSS, Atom or JSON feed (feed); and a GET
 * answered 404 with text/html (not_found: counted apart, never a page view). Whoever answered
 * counts the same: a route, the page cache, GEO. Never counted: other methods and answers, the
 * paths of NonPublicPaths (admin, the component endpoint, …), the API prefixes and
 * exclude_paths. A prefix covers whole path segments: /intern covers /intern/x, not /internal;
 * it is trimmed and gets its leading slash, so "intern/" means /intern too.
 *
 * What the Recorder needs is copied into a plain array: the client's address, the user agent,
 * Accept and Accept-Language, the host, the path, the allowlisted query parameters (utm_*, ref
 * and query_allowlist, sorted by name), another site's referrer as host and path, the kind and
 * the time. The address lives only in the closure handed to Application::afterResponse().
 *
 * Since 0.106.0 also whether the referrer is this site (sameSite: its host is the request's host
 * or the site URL's, app.url; false for another site or none), and, with the page script on,
 * the script token: observe() first takes the request's token from ScriptTokens on every
 * request, counted or not, so it can never reach the next one. The hit is marked as sent with
 * the script, and takes the token's id as its row id, only when the response body holds that
 * token: a token the page cache issued for a page without the script is dropped.
 *
 * @since 0.98.0
 */
final readonly class AnalyticsObserver implements ResponseObserver
{
    /** Query parameters always kept. */
    public const array QUERY_ALLOWLIST = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'ref'];

    /** The longest user agent, path or referrer kept (longer ones are cut). */
    private const int MAX_TEXT = 1000;

    private const array FEEDS = ['application/rss+xml', 'application/atom+xml', 'application/feed+json'];

    /**
     * @param \Closure(): Recorder $recorder the Recorder, made when the first counted request has been answered
     * @param ScriptTokens|null $tokens the page script's tokens; null while the script is off
     * @param string|null $siteHost the host of the site URL (app.url), lower case; null when it has none
     */
    public function __construct(
        private AnalyticsConfig $config,
        private NonPublicPaths $nonPublic,
        private ApiConfig $api,
        private Application $app,
        private \Closure $recorder,
        private ?ScriptTokens $tokens = null,
        private ?string $siteHost = null,
    ) {
    }

    public function observe(ServerRequestInterface $request, ResponseInterface $response): void
    {
        // First, on every request: the token belongs to this request only.
        $token = $this->tokens?->take();
        if ($request->getMethod() !== 'GET') {
            return;
        }
        $path = $request->getUri()->getPath();
        $path = $path === '' ? '/' : $path;
        $kind = self::kind($path, $response);
        if ($kind === null || $this->excluded($path)) {
            return;
        }
        $host = strtolower($request->getUri()->getHost());
        $fields = [
            'ip' => ClientIp::of($request),
            'userAgent' => self::cut($request->getHeaderLine('User-Agent')),
            'accept' => self::cut($request->getHeaderLine('Accept')),
            'acceptLanguage' => self::cut($request->getHeaderLine('Accept-Language')),
            'host' => $host,
            'path' => self::cut($path),
            'query' => $this->query($request->getUri()->getQuery()),
            'referrer' => self::referrer($request->getHeaderLine('Referer'), $host),
            'sameSite' => $this->sameSite($request->getHeaderLine('Referer'), $host),
            'kind' => $kind,
            'at' => Contexts::clock()->now()->getTimestamp(),
            'id' => null,
            'script' => false,
        ];
        if ($token !== null && self::bodyHolds($response, $token['token'])) {
            $fields['id'] = $token['id'];
            $fields['script'] = true;
        }
        $recorder = $this->recorder;
        $this->app->afterResponse(static function () use ($recorder, $fields): void {
            $recorder()->record($fields);
        });
    }

    /** The kind a response is counted as, or null when it is not counted. */
    private static function kind(string $path, ResponseInterface $response): ?string
    {
        $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));

        return match ($response->getStatusCode()) {
            200 => match (true) {
                $type === 'text/html' => 'html',
                $type === 'text/markdown' => 'markdown',
                $type === 'text/plain' && (str_ends_with($path, '/llms.txt') || str_ends_with($path, '/llms-full.txt')) => 'llms',
                in_array($type, self::FEEDS, true) => 'feed',
                default => null,
            },
            404 => $type === 'text/html' ? 'not_found' : null,
            default => null,
        };
    }

    private function excluded(string $path): bool
    {
        if ($this->nonPublic->matches($path)) {
            return true;
        }
        foreach ([...$this->api->prefixes, ...$this->config->excludePaths] as $prefix) {
            // ' intern/' and 'intern' mean /intern, as a site writes them in its config.
            $prefix = '/' . trim(trim($prefix), '/');
            if ($prefix !== '/' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
                return true;
            }
        }

        return false;
    }

    /** The allowlisted parameters of a query string, sorted by name, as a query string ('' for none). */
    private function query(string $query): string
    {
        if ($query === '') {
            return '';
        }
        $allowed = array_flip([...self::QUERY_ALLOWLIST, ...$this->config->queryAllowlist]);
        $kept = [];
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = rawurldecode(str_replace('+', ' ', $name));
            if (isset($allowed[$name])) {
                $kept[$name] = rawurldecode(str_replace('+', ' ', $value));
            }
        }
        ksort($kept, SORT_STRING);

        return self::cut(http_build_query($kept, '', '&', PHP_QUERY_RFC3986));
    }

    /** Another site's page that linked here, as host and path; null for none, this host or anything but http(s). */
    private static function referrer(string $referrer, string $host): ?string
    {
        if ($referrer === '') {
            return null;
        }
        $parts = parse_url($referrer);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $from = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $from === '' || $from === $host) {
            return null;
        }

        return self::cut($from . ($parts['path'] ?? '/'));
    }

    /** Whether the referrer is a page of this site: its host is the request's or the site URL's, over http(s). */
    private function sameSite(string $referrer, string $host): bool
    {
        if ($referrer === '') {
            return false;
        }
        $parts = parse_url($referrer);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $from = strtolower((string) ($parts['host'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && $from !== '' && ($from === $host || $from === $this->siteHost);
    }

    /** Whether the response body holds $token (a body that can't be read again is not looked at). */
    private static function bodyHolds(ResponseInterface $response, string $token): bool
    {
        $body = $response->getBody();
        if (!$body->isSeekable()) {
            return false;
        }
        $at = $body->tell();
        try {
            $body->rewind();

            return str_contains($body->getContents(), $token);
        } finally {
            $body->seek($at);
        }
    }

    /** At most MAX_TEXT characters of valid UTF-8 (a byte that is not valid UTF-8 becomes '?'). */
    private static function cut(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            $text = (string) preg_replace('/[\x80-\xFF]/', '?', $text);
        }

        return preg_match('/^.{0,' . self::MAX_TEXT . '}/su', $text, $m) === 1 ? $m[0] : '';
    }
}
