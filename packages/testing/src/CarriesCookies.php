<?php

declare(strict_types=1);

namespace Preflow\Testing;

/**
 * One CookieJar per test: the browser a test's requests share. Send each request through it,
 * `$this->cookieJar()->send($app, $request)`, and the cookies a response sets (the session's
 * among them) come back with the next request, as in a browser.
 *
 * @since 0.105.0
 */
trait CarriesCookies
{
    private ?CookieJar $cookieJar = null;

    protected function cookieJar(): CookieJar
    {
        return $this->cookieJar ??= new CookieJar();
    }
}
