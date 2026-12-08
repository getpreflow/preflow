<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration\Fixtures;

use Preflow\Core\Context\Contexts;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A scope's middleware that adds the tenant from the path as a facet to the render context. */
final class TenantFacetMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        Contexts::narrow(static fn ($ctx) => $ctx->with(new TenantFacet((string) $request->getAttribute('tenant'))));

        return $handler->handle($request);
    }
}
