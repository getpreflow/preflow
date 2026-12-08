<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests\Fixtures\State;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A path scope's middleware that records the tenant it saw on each request. */
final class TenantMarker implements MiddlewareInterface
{
    /** @var list<mixed> */
    public static array $seen = [];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        self::$seen[] = $request->getAttribute('tenant');

        return $handler->handle($request);
    }
}
