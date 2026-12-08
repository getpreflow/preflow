<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Scopes;

use Preflow\Core\Http\ComponentPath;
use Preflow\Core\Routing\ConfiguredMiddleware;

/**
 * The app's path scopes, from config/scopes.php: a path pattern => the middleware every request
 * under it runs through, pages, actions, API routes and component calls alike.
 *
 *     return [
 *         '/t/{tenant}' => [App\Http\TenantMiddleware::class],
 *     ];
 *
 * The kernel asks match() with the request's path (after the locale middleware took a locale
 * prefix off): the first scope that matches, in config order, wins. Its placeholders become
 * request attributes, its prefix ('/t/acme') the render context's scope prefix
 * (RenderContext::scoped()), and its middleware runs after the global pipeline and before the
 * route's own. A component call under that prefix ('/t/acme/--component/action') reaches the
 * component endpoint as '/--component/action', inside the scope's middleware; one under any other
 * prefix is not found. No scopes (no file) changes nothing.
 *
 * @since 0.104.0
 */
final class PathScopes
{
    /** @var list<array{ScopePattern, list<class-string|ConfiguredMiddleware>}> */
    private array $scopes = [];

    /**
     * @param array<mixed> $scopes pattern => list of middleware (class names or ConfiguredMiddleware), in
     *        match order; checked here, as config/scopes.php may hold anything
     *
     * @throws \InvalidArgumentException naming config/scopes.php for a pattern that is not a valid
     *         ScopePattern or middleware that is not a list of class names or ConfiguredMiddleware
     */
    public function __construct(array $scopes = [])
    {
        foreach ($scopes as $pattern => $middleware) {
            if (!is_string($pattern)) {
                throw new \InvalidArgumentException("config/scopes.php: every scope is a path pattern => a list of middleware, got the key {$pattern}.");
            }
            try {
                $parsed = ScopePattern::parse($pattern);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException('config/scopes.php: ' . $e->getMessage(), 0, $e);
            }
            if (!is_array($middleware) || !array_is_list($middleware)) {
                throw new \InvalidArgumentException("config/scopes.php: the scope '{$pattern}' needs a list of middleware (class names or MiddlewareWith), got " . get_debug_type($middleware) . '.');
            }
            foreach ($middleware as $entry) {
                if (!($entry instanceof ConfiguredMiddleware) && (!is_string($entry) || $entry === '')) {
                    throw new \InvalidArgumentException("config/scopes.php: the scope '{$pattern}' lists middleware that is neither a class name nor a MiddlewareWith (" . get_debug_type($entry) . ').');
                }
            }
            /** @var list<class-string|ConfiguredMiddleware> $middleware */
            $this->scopes[] = [$parsed, $middleware];
        }
    }

    /**
     * The scopes in $path (config/scopes.php); none when there is no such file.
     *
     * @throws \InvalidArgumentException naming config/scopes.php when the file holds no valid scopes
     */
    public static function fromFile(string $path): self
    {
        return self::fromConfig(is_file($path) ? require $path : null);
    }

    /**
     * The scopes in what config/scopes.php returned; none for null (no file).
     *
     * @throws \InvalidArgumentException naming config/scopes.php when $config holds no valid scopes
     */
    public static function fromConfig(mixed $config): self
    {
        if ($config === null) {
            return new self();
        }
        if (!is_array($config)) {
            throw new \InvalidArgumentException('config/scopes.php must return an array of path pattern => list of middleware, got ' . get_debug_type($config) . '.');
        }

        return new self($config);
    }

    /** The first scope $path is under, in config order; null for none. */
    public function match(string $path): ?ScopeMatch
    {
        foreach ($this->scopes as [$pattern, $middleware]) {
            $match = $pattern->match($path);
            if ($match !== null) {
                return new ScopeMatch($match->prefix, $match->parameters, $middleware);
            }
        }

        return null;
    }

    /**
     * The component endpoint's own path when $path is a component call the kernel hands to the
     * endpoint: the plain '/--component/…', or one under the prefix of the scope $path is under
     * ('/t/acme/--component/action' gives '/--component/action'). Null for any other path: a
     * page, or a component call under a prefix no scope matched (the kernel answers it 404). The
     * path is the one after the locale middleware.
     */
    public function endpointPath(string $path): ?string
    {
        $split = ComponentPath::split($path);
        if ($split === null) {
            return null;
        }
        if ($split[0] === '') {
            return $split[1];
        }

        return $this->scopes !== [] && $this->match($path)?->prefix === $split[0] ? $split[1] : null;
    }

    public function isEmpty(): bool
    {
        return $this->scopes === [];
    }
}
