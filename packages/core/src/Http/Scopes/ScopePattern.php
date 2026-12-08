<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Scopes;

use Preflow\Core\Http\ComponentPath;

/**
 * One scope's path pattern from config/scopes.php: literal segments and `{name}` placeholders
 * ('/t/{tenant}', '/w/{workspace}/p/{project}'). A path is under it when its first segments match
 * the pattern's, followed by '/' or the end: '/t/{tenant}' covers '/t/acme' and '/t/acme/board',
 * not '/t' or '/tenants'. A placeholder takes one whole, non-empty segment, never the component
 * endpoint's reserved '--component' (else '/{workspace}' would take every plain component call).
 *
 * @since 0.104.0
 */
final class ScopePattern
{
    /** @param list<array{bool, string}> $segments [is placeholder, literal or placeholder name] */
    private function __construct(
        private readonly string $pattern,
        private readonly array $segments,
    ) {}

    /**
     * @throws \InvalidArgumentException naming $pattern: not starting with '/', ending in '/', an
     *         empty segment, a placeholder that is not a whole segment, a placeholder name used
     *         twice or not of [a-z_][a-z0-9_]*, or the reserved '--component' segment
     */
    public static function parse(string $pattern): self
    {
        $refuse = static fn (string $why): \InvalidArgumentException => new \InvalidArgumentException("The scope pattern '{$pattern}' {$why}.");
        if (!str_starts_with($pattern, '/')) {
            throw $refuse("must start with '/'");
        }
        if (str_ends_with($pattern, '/')) {
            throw $refuse("must not end with '/'");
        }
        $segments = [];
        $names = [];
        foreach (explode('/', substr($pattern, 1)) as $segment) {
            if ($segment === '') {
                throw $refuse('has an empty segment');
            }
            if ($segment === ComponentPath::SEGMENT) {
                throw $refuse("uses the component endpoint's reserved segment '" . ComponentPath::SEGMENT . "'");
            }
            if (!str_contains($segment, '{') && !str_contains($segment, '}')) {
                $segments[] = [false, $segment];
                continue;
            }
            if (preg_match('/^\{([^{}]*)\}$/', $segment, $m) !== 1) {
                throw $refuse("has a placeholder that is not a whole segment ('{$segment}')");
            }
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $m[1]) !== 1) {
                throw $refuse("has a placeholder name that is not of a-z, 0-9 and _ starting with a letter or _ ('{$segment}')");
            }
            if (isset($names[$m[1]])) {
                throw $refuse("uses the placeholder '{$m[1]}' twice");
            }
            $names[$m[1]] = true;
            $segments[] = [true, $m[1]];
        }

        return new self($pattern, $segments);
    }

    /** The pattern as written. */
    public function pattern(): string
    {
        return $this->pattern;
    }

    /** $path under this pattern: the prefix it matched and the placeholders' values (no middleware); null when not under it. */
    public function match(string $path): ?ScopeMatch
    {
        if (!str_starts_with($path, '/')) {
            return null;
        }
        $parts = explode('/', substr($path, 1), count($this->segments) + 1);
        if (count($parts) < count($this->segments)) {
            return null;
        }
        $parameters = [];
        foreach ($this->segments as $i => [$placeholder, $text]) {
            $part = $parts[$i];
            if ($placeholder) {
                if ($part === '' || $part === ComponentPath::SEGMENT) {
                    return null;
                }
                $parameters[$text] = $part;
            } elseif ($part !== $text) {
                return null;
            }
        }

        return new ScopeMatch('/' . implode('/', array_slice($parts, 0, count($this->segments))), $parameters);
    }
}
