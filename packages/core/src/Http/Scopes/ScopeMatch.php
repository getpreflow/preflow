<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Scopes;

/**
 * A request path under a configured scope (PathScopes::match()): the prefix it matched
 * ('/t/acme'), the values of the pattern's placeholders (['tenant' => 'acme'], set as request
 * attributes by the kernel) and the scope's middleware, as route middleware takes it (a class
 * name, or routing's MiddlewareWith for one with constructor arguments).
 *
 * @since 0.104.0
 */
final readonly class ScopeMatch
{
    /**
     * @param array<string, string> $parameters placeholder name => the segment it matched
     * @param list<class-string|\Preflow\Core\Routing\ConfiguredMiddleware> $middleware
     */
    public function __construct(
        public string $prefix,
        public array $parameters,
        public array $middleware = [],
    ) {}
}
