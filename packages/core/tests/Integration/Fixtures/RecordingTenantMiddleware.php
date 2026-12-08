<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration\Fixtures;

use Nyholm\Psr7\Response;
use Preflow\Core\Context\Contexts;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A scope's middleware for the path scope tests: records what it saw, refuses the tenant 'nope'. */
final class RecordingTenantMiddleware implements MiddlewareInterface
{
    /** @var list<string> what ran, in order (shared with ScopeProbe) */
    public static array $log = [];

    /** @var list<array{tenant: mixed, scopePrefix: string, localePrefix: string, locale: string, path: string, label: string}> */
    public static array $seen = [];

    public function __construct(private readonly string $label = 'plain') {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $ctx = Contexts::current();
        self::$log[] = 'middleware';
        self::$seen[] = [
            'tenant' => $request->getAttribute('tenant'),
            'scopePrefix' => $ctx->request->scopePrefix ?? '',
            'localePrefix' => $ctx->request->localePrefix ?? '',
            'locale' => $ctx->locale,
            'path' => $request->getUri()->getPath(),
            'label' => $this->label,
        ];
        if ($request->getAttribute('tenant') === 'nope') {
            return new Response(404, ['Content-Type' => 'text/plain'], 'No such tenant.');
        }

        return $handler->handle($request);
    }
}
