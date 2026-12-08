<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration\Fixtures;

use Preflow\Components\Component;
use Preflow\Core\Context\Contexts;
use Preflow\Htmx\Guarded;
use Psr\Http\Message\ServerRequestInterface;

/** A component for the path scope tests: one action; records the render context it rendered in and the request authorize() saw. */
final class ScopeProbe extends Component implements Guarded
{
    /** @var array{scopePrefix: string, localePrefix: string, locale: string}|null */
    public static ?array $rendered = null;

    public static ?string $endpointPath = null;

    public int $count = 0;

    public function resolveState(): void
    {
        $this->count = (int) ($this->props['count'] ?? 0);
        $ctx = Contexts::current();
        self::$rendered = ['scopePrefix' => $ctx->request->scopePrefix ?? '', 'localePrefix' => $ctx->request->localePrefix ?? '', 'locale' => $ctx->locale];
    }

    public function actions(): array
    {
        return ['bump'];
    }

    public function actionBump(array $params = []): void
    {
        RecordingTenantMiddleware::$log[] = 'action';
        $this->count++;
    }

    public function authorize(string $action, ServerRequestInterface $request): void
    {
        RecordingTenantMiddleware::$log[] = 'authorize';
        self::$endpointPath = $request->getUri()->getPath();
    }
}
