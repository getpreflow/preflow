<?php

declare(strict_types=1);

namespace Preflow\Core;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\Exceptions\ContainerException;
use Preflow\Core\Debug\DebugCollector;
use Preflow\Core\Error\ErrorHandler;
use Preflow\Core\Http\MiddlewarePipeline;
use Preflow\Core\Routing\ConfiguredMiddleware;
use Preflow\Core\Routing\Route;
use Preflow\Core\Routing\RouteMode;
use Preflow\Core\Routing\RouterInterface;

final class Kernel
{
    /** @var callable(Route, ServerRequestInterface): ResponseInterface */
    private $actionDispatcher;

    /** @var callable(Route, ServerRequestInterface): ResponseInterface */
    private $componentRenderer;

    /**
     * Whether the current frame's response takes the queued cookies: $setsQueuedCookies when
     * given, else core's rule for a frame-bound queue (CookieQueue::reachesResponse()); null for a
     * queue of its own without a rule (only the error response takes it, as before 0.82).
     *
     * @var (\Closure(): bool)|null
     */
    private readonly ?\Closure $rule;

    /**
     * @param callable(Route, ServerRequestInterface): ResponseInterface $actionDispatcher
     * @param callable(Route, ServerRequestInterface): ResponseInterface $componentRenderer
     */
    public function __construct(
        private readonly Container $container,
        private readonly RouterInterface $router,
        private readonly MiddlewarePipeline $pipeline,
        private readonly ErrorHandler $errorHandler,
        callable $actionDispatcher,
        callable $componentRenderer,
        private readonly ?DebugCollector $collector = null,
        private readonly ?\Preflow\Core\Http\SecurityHeadersMiddleware $securityHeaders = null,
        /** @var (\Closure(ServerRequestInterface): ResponseInterface)|null the /--component endpoint */
        private readonly ?\Closure $componentEndpoint = null,
        /**
         * cookies queued before an exception (a rotated remember-me cookie) still reach the error
         * response: those of the current render frame only (CookieQueue::ofCurrentFrame()), never
         * those of a request around a failed internal render; since 0.81.1 also the response of a
         * frame that sets them ($setsQueuedCookies), and since 0.82.0 the error response too only
         * where that frame sets them
         */
        private readonly ?\Preflow\Core\Http\CookieQueue $cookies = null,
        /** a cross-origin API call must be able to read its error (a 401, a 422) */
        private readonly ?\Preflow\Core\Http\Api\CorsMiddleware $cors = null,
        /**
         * since 0.81.0: the headers the current render frame's page or components added
         * (ResponseHeaderHints::ofCurrentFrame()), put on the route's response inside the pipeline,
         * so the page cache and every other middleware see them, and the restrictive ones on the error page
         */
        private readonly ?\Preflow\Core\Http\ResponseHeaderHints $hints = null,
        /**
         * since 0.81.1: whether the current render frame's response takes the cookies it queued
         * ($cookies): when it does, they go on the route's response inside the pipeline (so the
         * page cache and every other middleware see them) and what middleware queued on the way
         * out on the pipeline's answer; since 0.82.0 it decides for the error response as well,
         * so the cookies of a failing render follow its outbox policy (core's rule:
         * CookieQueue::reachesResponse()). Null: core's rule when $cookies is frame-bound
         * (CookieQueue::ofCurrentFrame(), since 0.82.0); with a queue of its own only the error
         * response takes them, as before.
         *
         * @var (\Closure(): bool)|null
         */
        private readonly ?\Closure $setsQueuedCookies = null,
        /**
         * Called with the final response of each request from outside (handle() in the outermost
         * frame, not an internal render: observe()). Null when no observer was added (since 0.98.0).
         */
        private readonly ?\Preflow\Core\Http\ResponseObservers $observers = null,
        /**
         * The app's path scopes (config/scopes.php). A request under one gets its placeholders as
         * request attributes (a placeholder named like an attribute set earlier, 'locale' say,
         * overwrites it), the scope prefix on its render context and the scope's middleware
         * around the rest of dispatch(), a component call under that prefix included. A Kernel
         * with scopes needs a render frame: it narrows the frame's context for the scope (outside
         * every render that throws NoRenderContext). Null: no scopes.
         *
         * @since 0.104.0
         */
        private readonly ?\Preflow\Core\Http\Scopes\PathScopes $scopes = null,
        /**
         * Headers the final response gets unless it sets that header itself (the session's
         * cache-limiter headers): added after the whole pipeline, to the route's answer and to an
         * error page, as PHP merged the headers it sent natively. Null: none.
         *
         * @since 0.105.0
         */
        private readonly ?\Preflow\Core\Http\ResponseHeaderDefaults $headerDefaults = null,
    ) {
        $this->actionDispatcher = $actionDispatcher;
        $this->componentRenderer = $componentRenderer;
        // Without a rule given, a frame-bound queue brings core's (since 0.82.0): a runtime that
        // opens its render frames with Contexts::runRender() needs nothing more.
        $this->rule = $setsQueuedCookies ?? ($cookies?->isFrameBound() === true ? $cookies->reachesResponse(...) : null);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Every answer to a request that carries a preview token, whichever middleware gives it (a
        // redirect of the locale or the clean-path middleware, which run before the token is read),
        // is private, no-store, no-referrer and noindex (since 0.81.0).
        $plain = \Preflow\Core\Context\Preview\PreviewToken::strip($request);
        $response = $this->answer($request, $plain);
        if ($plain !== $request) {
            foreach (\Preflow\Core\Context\Preview\PreviewToken::RESPONSE_HEADERS as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }
        // After every middleware: only where the response has no such header of its own.
        $response = $this->headerDefaults?->applyTo($response) ?? $response;
        if ($this->observers !== null) {
            $this->observe($request, $response);
        }

        return $response;
    }

    /**
     * Shows $response to the observers when $request came from outside: handle() runs in the
     * outermost frame (a request handle() or run() opened, not one asked for in-process) and the
     * frame's purpose is not internal (a page cache rebuild, the audit, GEO, a preview, a check:
     * Purpose::isInternal()). An observer that throws is logged as a warning; the others still
     * run and the response is unchanged.
     */
    private function observe(ServerRequestInterface $request, ResponseInterface $response): void
    {
        if (\Preflow\Core\Context\Contexts::depth() !== 1 || \Preflow\Core\Context\Contexts::current()->purpose->isInternal()) {
            return;
        }
        foreach ($this->observers?->all() ?? [] as $observer) {
            try {
                $observer->observe($request, $response);
            } catch (\Throwable $e) {
                // An anonymous class's name holds a NUL byte, which would cut PHP's error log line.
                $message = sprintf('Response observer %s failed: %s', explode("\0", $observer::class)[0], $e->getMessage());
                // A logger that throws must not change the response either: PHP's error log then.
                try {
                    if (interface_exists(\Psr\Log\LoggerInterface::class) && $this->container->has(\Psr\Log\LoggerInterface::class)) {
                        $this->container->get(\Psr\Log\LoggerInterface::class)->warning($message, ['exception' => $e]);
                    } else {
                        error_log($message);
                    }
                } catch (\Throwable) {
                    error_log($message);
                }
            }
        }
    }

    /** The pipeline's answer, or the error page for what it threw ($plain: the request without a preview token). */
    private function answer(ServerRequestInterface $request, ServerRequestInterface $plain): ResponseInterface
    {
        // The cookies set on the route's response so far: a middleware further out that throws
        // drops that response, so the error page sets them instead (since 0.82.0). A local, not a
        // property: a request asked for in-process enters answer() again.
        $applied = [];
        try {
            $response = $this->pipeline->process($request, function (ServerRequestInterface $req) use (&$applied): ResponseInterface {
                return $this->withQueuedCookies($this->withHints($this->dispatch($req)), $applied);
            });

            // What middleware queued after the route answered (or instead of it).
            return $this->withQueuedCookies($response, $applied);
        } catch (\Throwable $e) {
            // The render answers with the error page; who asked for it (Application::render()) still learns why.
            if (\Preflow\Core\Context\Contexts::depth() > 0) {
                \Preflow\Core\Context\Contexts::frame()->recordFailure($e);
            }
            // Error responses bypass the pipeline, so add the queued cookies (this frame's, where its
            // response takes them), its restrictive header hints, CORS and the security headers here.
            // A preview token is never shown on an error page (the debug page prints the request): it
            // gets the request without it (handle() makes the answer no-store, no-referrer, noindex).
            $response = $this->errorHandler->handleException($e, $plain);
            // After the error page rendered: what it queued follows the same rule.
            if ($this->rule === null) {
                $response = $this->cookies?->apply($response) ?? $response;
            } elseif (($this->rule)()) {
                foreach ($applied as $cookie) {
                    $response = $response->withAddedHeader('Set-Cookie', $cookie);
                }
                $response = $this->withQueuedCookies($response, $applied);
            }
            // Only hints that make the error less cacheable: a failure is never made cacheable.
            $response = $this->hints?->applyRestrictiveTo($response) ?? $response;
            $response = $this->cors?->decorate($request, $response) ?? $response;
            return $this->securityHeaders?->decorate($request, $response) ?? $response;
        }
    }

    /**
     * The route's response for $req, after the pipeline. Under a path scope (config/scopes.php)
     * the scope's placeholders become request attributes, its prefix the render context's scope
     * prefix, and its middleware runs around the rest: the component endpoint for a component call
     * under the scope's prefix (with that prefix taken off its path), else the route. A component
     * call under any other prefix is not found: it never reaches the endpoint past a scope's middleware.
     */
    private function dispatch(ServerRequestInterface $req): ResponseInterface
    {
        $path = $req->getUri()->getPath();
        $scope = $this->scopes?->match($path);
        $endpointPath = null;
        if ($this->componentEndpoint !== null) {
            $endpointPath = ($this->scopes ?? new \Preflow\Core\Http\Scopes\PathScopes())->endpointPath($path);
            if ($endpointPath === null && \Preflow\Core\Http\ComponentPath::isComponentCall($path)) {
                throw new \Preflow\Core\Exceptions\NotFoundHttpException();
            }
        }
        if ($scope === null) {
            // Component requests get the same middleware (headers, session, auth) as pages.
            return $endpointPath !== null ? ($this->componentEndpoint)($req) : $this->route($req);
        }

        foreach ($scope->parameters as $name => $value) {
            $req = $req->withAttribute($name, $value);
        }
        $scoped = $req;
        \Preflow\Core\Context\Contexts::narrow(static fn (\Preflow\Core\Context\RenderContext $ctx): \Preflow\Core\Context\RenderContext => $ctx->for($scoped)->scoped($scope->prefix));
        $inner = function (ServerRequestInterface $r) use ($endpointPath): ResponseInterface {
            if ($endpointPath === null || $this->componentEndpoint === null) {
                return $this->route($r);
            }
            // The endpoint's own path, as a plain component call has it; the render context's
            // request follows (scoped() keeps the prefix), as the locale middleware's does.
            $call = $r->withUri($r->getUri()->withPath($endpointPath));
            \Preflow\Core\Context\Contexts::narrow(static fn (\Preflow\Core\Context\RenderContext $ctx): \Preflow\Core\Context\RenderContext => $ctx->for($call));

            return ($this->componentEndpoint)($call);
        };

        return $this->throughMiddleware($scope->middleware, $req, $inner);
    }

    /** The matched route's response for $req, through the route's own middleware. */
    private function route(ServerRequestInterface $req): ResponseInterface
    {
        // Middleware that already matched (CSRF) leaves the route on the request.
        $route = $req->getAttribute(Route::class);
        if (!$route instanceof Route) {
            $route = $this->router->match($req);
        }
        // Route middleware (e.g. permission checks) can read the matched handler and parameters.
        $req = $req->withAttribute(Route::class, $route);
        $this->collector?->setRoute($route->mode->value, $route->handler, $route->parameters);

        $dispatch = fn(ServerRequestInterface $r): ResponseInterface => match ($route->mode) {
            RouteMode::Component => ($this->componentRenderer)($route, $r),
            RouteMode::Action => ($this->actionDispatcher)($route, $r),
        };

        return $this->throughMiddleware($route->middleware, $req, $dispatch);
    }

    /**
     * $handler's response for $req through $middleware (route or scope middleware: class names or
     * ConfiguredMiddleware, built by routeMiddleware()); $handler alone for none.
     *
     * @param list<string|ConfiguredMiddleware> $middleware
     * @param callable(ServerRequestInterface): ResponseInterface $handler
     */
    private function throughMiddleware(array $middleware, ServerRequestInterface $req, callable $handler): ResponseInterface
    {
        if ($middleware === []) {
            return $handler($req);
        }
        $pipeline = new MiddlewarePipeline();
        foreach ($middleware as $mw) {
            $pipeline->pipe($this->routeMiddleware($mw));
        }

        return $pipeline->process($req, $handler);
    }

    /** $response with the headers the current frame's page or components added (ResponseHeaderHints). */
    private function withHints(ResponseInterface $response): ResponseInterface
    {
        return $this->hints?->applyTo($response) ?? $response;
    }

    /**
     * $response with the cookies the current frame queued, where its response takes them (the
     * rule); applying empties the queue, and what it set is added to $applied.
     *
     * @param list<string> $applied
     */
    private function withQueuedCookies(ResponseInterface $response, array &$applied): ResponseInterface
    {
        if ($this->cookies === null || $this->rule === null || !($this->rule)()) {
            return $response;
        }
        foreach ($this->cookies->pull() as $cookie) {
            $response = $response->withAddedHeader('Set-Cookie', $cookie);
            $applied[] = $cookie;
        }

        return $response;
    }

    /** A class name: the container's instance, else autowired. With arguments: a new instance, the arguments winning over autowiring. */
    private function routeMiddleware(string|ConfiguredMiddleware $mw): MiddlewareInterface
    {
        if (!$mw instanceof ConfiguredMiddleware) {
            return $this->container->has($mw) ? $this->container->get($mw) : $this->container->make($mw);
        }
        $class = $mw->middlewareClass();
        try {
            $built = $this->container->make($class, $mw->arguments());
        } catch (\TypeError $e) {
            throw new ContainerException("Route middleware [{$class}] cannot be built with the arguments ["
                . implode(', ', array_keys($mw->arguments())) . ']: ' . $e->getMessage(), 0, $e);
        }
        if (!$built instanceof MiddlewareInterface) {
            throw new ContainerException("Route middleware [{$class}] is not a middleware (" . MiddlewareInterface::class . ').');
        }

        return $built;
    }
}
