<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Session;

/**
 * A session that takes its id from the request and answers with headers, instead of reading
 * $_COOKIE and sending header() itself. SessionMiddleware uses it when its session has it: it
 * hands the session the value of the session cookie the PSR-7 request carries
 * (getCookieParams()), and after the handler puts responseHeaders() on the PSR-7 response (the
 * cache headers after the whole pipeline, through ResponseHeaderDefaults). So
 * one session object serves request after request (a whole-request test, a long-running
 * server), and a request without the cookie never gets the session of the request before it.
 *
 * NativeSession has it. A session without it is started with start() and sends its cookie its
 * own way, as before 0.105.
 *
 * @since 0.105.0
 */
interface RequestSession
{
    /**
     * Starts the session for a request whose session cookie holds $id: it resumes that session
     * when the id is acceptable (the store may still replace an unknown one, as PHP's
     * session.use_strict_mode does), else starts a new one; null (no cookie) always a new one.
     * Does nothing while the session is open; close() ends it, so the next call starts again.
     */
    public function startWithCookie(?string $id): void;

    /**
     * The headers this session adds to the response of the request it was started for: the
     * session cookie (Set-Cookie) when it must be sent (a new or changed id, or a cookie with a
     * lifetime, which every response refreshes), and the cache headers of the session's cache
     * policy. Empty when the session was never started this way. SessionMiddleware puts
     * Set-Cookie next to the response's own cookies; the others go to the header defaults
     * (ResponseHeaderDefaults), which the kernel adds after the whole pipeline only where the final
     * response has no header of that name (its own wins), as PHP merged its native headers.
     *
     * @return array<string, list<string>> name => values
     */
    public function responseHeaders(): array;
}
