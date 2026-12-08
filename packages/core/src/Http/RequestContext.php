<?php

declare(strict_types=1);

namespace Preflow\Core\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The request being handled: the render context's request part (Contexts::current()->request).
 * Since 0.81 the container gives the current render frame's, and null outside every render or
 * in a render without a request (a console command, a mail).
 *
 * $request is the visitor's request as it reached the application (cookies, server params), so
 * code that has no request handed to it can read it: a live part of a cached page, rendered when
 * the page is served, reads the visitor's cookie from here. In an internal render (the SEO
 * audit, GEO) it is null or the render's own request: a clean anonymous GET without cookies,
 * credentials or query, so code reading it sees an anonymous visitor.
 *
 * With URL locales ('/de/jobs'), $path and $request's URI are the path without the prefix
 * ('/jobs') once the locale middleware has run (since 0.63.2), as routes and pages see it.
 * $localePrefix (since 0.81.0) is the prefix that URL carried ('/de'; '/en' when the default
 * locale was written into it, also with prefix_default off), '' when it carried none. The locale
 * middleware sets it (RenderContext::prefixed()); it is not derived from the locale, so the page
 * cache key, component URLs and the redirect check see the address as the visitor wrote it.
 *
 * $scopePrefix (since 0.104.0) is the prefix of the app path scope the path is under ('/t/acme'
 * for '/t/{tenant}' in config/scopes.php), '' when it is under none. The kernel sets it
 * (RenderContext::scoped()) when a scope matches. Unlike the locale prefix it stays in $path for
 * pages ('/t/acme/board'); only a component call reaches the endpoint without it.
 */
final readonly class RequestContext
{
    public function __construct(
        public string $path,
        public string $method,
        public ?ServerRequestInterface $request = null,
        /** @since 0.81.0 the locale prefix the URL carried ('/de'), '' for none */
        public string $localePrefix = '',
        /** @since 0.104.0 the prefix of the app path scope the path is under ('/t/acme'), '' for none */
        public string $scopePrefix = '',
    ) {}
}
