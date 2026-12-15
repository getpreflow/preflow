<?php

declare(strict_types=1);

namespace Preflow\Analytics\Counting;

use Preflow\Core\Context\Contexts;

/**
 * Whether the request being rendered would be counted, as far as a page can know while it
 * renders: a GET, on a path ExcludedPaths does not name, by a viewer LeftOut does not leave out.
 * The answer is not known yet (a 404, the content type) and is left to AnalyticsObserver.
 *
 * The page script asks it before it prints its tag or fills in a token, so a form post's
 * re-render, an admin page, an excluded path or a staff member's page view carries no token
 * (there would be no row for it). It uses the same two rules as the counting itself, so the two
 * never disagree. Outside every render (no request) the answer is no.
 *
 * @since 0.106.0
 */
final readonly class WouldCount
{
    public function __construct(
        private ExcludedPaths $excluded,
        private LeftOut $leftOut,
    ) {
    }

    public function current(): bool
    {
        $request = Contexts::peek()?->request;
        if ($request === null || $request->method !== 'GET') {
            return false;
        }
        // The path as the visitor asked for it: the context's path is without the URL's locale prefix.
        $path = $request->localePrefix !== '' && $request->path === '/' ? $request->localePrefix : $request->localePrefix . $request->path;

        return !$this->excluded->matches($path === '' ? '/' : $path) && !$this->leftOut->current();
    }
}
