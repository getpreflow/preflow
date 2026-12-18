<?php

declare(strict_types=1);

namespace Preflow\Analytics\Script;

use Nyholm\Psr7\Response;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\Beacons;
use Preflow\Analytics\Store\EventStore;
use Preflow\Core\Http\Csrf\CsrfExempt;
use Preflow\Core\Throttle\Throttle;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves the page script (ScriptRoutes) and takes its beacon.
 *
 * script(): resources/script.js, cached by browsers for a day.
 *
 * event(): the form fields t (the token) and either left (milliseconds visible) and engaged ('1'
 * or not), or (since 0.107.0) ev ('outbound' or 'download') and url (host and path of the link
 * clicked; the query is dropped here and the rest cut to 200 characters), which becomes an event
 * on the page view (EventStore::scriptEvent(), at most 20 for one). It counts the attempt against the client (Throttle, 'analytics.beacon', 120 a minute; over
 * it the beacon is dropped), checks the token (ScriptTokens::verify()), cuts left to 0..30
 * minutes and hands the row id to the store (Beacons::beacon()), which writes only left_ms and
 * engaged of that one row, once. It answers 204 with an empty body whatever happened: a valid
 * beacon, a replay, a forged or expired token, garbage, the throttle, a failure. So the answer
 * tells nobody whether a token or a row exists. Nothing of the request is ever logged (not the
 * token, not a value); when beacons can't be taken at all (no usable throttle) or one fails (a
 * missing throttle table, a broken store) it warns once per process, naming the exception's
 * class only, and drops the beacon.
 *
 * No CSRF token: the page is often a cached copy, and the beacon can change nothing but the time
 * on page of the row its own signed token names.
 *
 * @since 0.106.0
 */
#[CsrfExempt('The beacon changes only the time-on-page of the one raw row its signed, single-use token names; it changes nothing a person owns.')]
final class ScriptController
{
    public const string THROTTLE_PURPOSE = 'analytics.beacon';
    public const int THROTTLE_MAX = 120;
    public const int THROTTLE_WINDOW = 60;

    /** The longest time on page kept: 30 minutes, in milliseconds. */
    public const int MAX_LEFT_MS = 1_800_000;

    /** The most script events one page view may carry. */
    public const int MAX_EVENTS = 20;

    /** The longest url kept for an event. */
    public const int MAX_URL = 200;

    /** The largest beacon body read when the request was not parsed. */
    private const int MAX_BODY = 2048;

    private bool $warned = false;

    /** @param \Closure(string): void $warn logs a warning (the app's logger, or PHP's error log) */
    public function __construct(
        private readonly ScriptTokens $tokens,
        private readonly AnalyticsStore $store,
        private readonly ?Throttle $throttle,
        private readonly string $scriptPath,
        private readonly \Closure $warn,
    ) {
    }

    public function script(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=86400',
        ], (string) file_get_contents($this->scriptPath));
    }

    public function event(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->take($request);
        } catch (\Throwable $e) {
            // The class only: a message may quote what it was given (the token, the row id).
            $this->warnOnce(sprintf('Analytics dropped a page script beacon (%s); further beacon failures are not logged.', $e::class));
        }

        return new Response(204, ['Cache-Control' => 'no-store']);
    }

    private function take(ServerRequestInterface $request): void
    {
        if ($this->throttle === null || !$this->throttle->hasKey()) {
            $this->warnOnce('Analytics drops every page script beacon: there is no usable throttle (it needs config/data.php and app.key).');

            return;
        }
        $client = $this->throttle->client($request);
        if ($this->throttle->tooMany(self::THROTTLE_PURPOSE, $client, self::THROTTLE_MAX, self::THROTTLE_WINDOW)) {
            return;
        }
        $this->throttle->hit(self::THROTTLE_PURPOSE, $client, self::THROTTLE_WINDOW);

        $fields = self::fields($request);
        $token = $fields['t'] ?? null;
        if (!is_string($token)) {
            return;
        }
        $event = $fields['ev'] ?? null;
        $left = $fields['left'] ?? null;
        $url = $fields['url'] ?? null;
        if ($event !== null) {
            if (!$this->store instanceof EventStore || !in_array($event, ['outbound', 'download'], true) || !is_string($url)) {
                return;
            }
        } elseif (!$this->store instanceof Beacons || !is_string($left) || !is_numeric($left)) {
            return;
        }
        $id = $this->tokens->verify($token);
        if ($id === null) {
            return;
        }
        if ($event !== null) {
            $this->store->scriptEvent($id, $event, ['url' => self::cutUrl($url)], self::MAX_EVENTS);

            return;
        }
        $leftMs = (int) max(0, min((float) $left, self::MAX_LEFT_MS));
        $this->store->beacon($id, $leftMs, ($fields['engaged'] ?? null) === '1');
    }

    /** host and path only: no query, no fragment, at most MAX_URL characters */
    private static function cutUrl(string $url): string
    {
        // Everything before the first ? or #: the whole URL when it has neither.
        $end = strcspn($url, '?#');
        $url = substr($url, 0, $end);

        return mb_substr($url, 0, self::MAX_URL);
    }

    private function warnOnce(string $message): void
    {
        if ($this->warned) {
            return;
        }
        $this->warned = true;
        try {
            ($this->warn)($message);
        } catch (\Throwable) {
            // A logger that fails must not change the answer.
        }
    }

    /** @return array<mixed> the form fields: the parsed body, else the raw body read as a form */
    private static function fields(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }
        $body = $request->getBody();
        if ($body->getSize() === null || $body->getSize() > self::MAX_BODY) {
            return [];
        }
        $body->rewind();
        parse_str($body->getContents(), $fields);

        return $fields;
    }
}
