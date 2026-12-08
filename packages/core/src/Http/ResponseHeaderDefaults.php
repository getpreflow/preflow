<?php

declare(strict_types=1);

namespace Preflow\Core\Http;

use Preflow\Core\Context\Contexts;
use Psr\Http\Message\ResponseInterface;

/**
 * Headers the final response gets unless it sets a header of that name itself, the way PHP
 * merges the headers it sent natively with the ones a script emits: the session's cache-limiter
 * headers (SessionMiddleware, since 0.105.0). The kernel adds them after the whole pipeline, to
 * the route's answer and to an error page alike, so no middleware sees them and none takes them
 * for the page's own: SEO keeps its cards on a session page, the page cache decides as before.
 *
 * Each render frame has its own (a frame slot): the one the container gives, ofCurrentFrame(),
 * works on the current frame's at each call, so a request asked for in-process sets them on its
 * own response only. Defaults made with `new` are a plain list of their own.
 *
 * @since 0.105.0
 */
final class ResponseHeaderDefaults
{
    /** @var array<string, array{string, list<string>}> lower-case name => [name as given, values] */
    private array $headers = [];

    private bool $frameBound = false;

    /** The defaults that follow the render frames: each call works on the current frame's own. */
    public static function ofCurrentFrame(): self
    {
        $defaults = new self();
        $defaults->frameBound = true;

        return $defaults;
    }

    /**
     * Sets the default for header $name (replacing an earlier default of that name).
     *
     * @param list<string> $values
     */
    public function set(string $name, array $values): void
    {
        $this->target()->headers[strtolower($name)] = [$name, $values];
    }

    /** @return array<string, list<string>> name => values, as set (not applied yet) */
    public function all(): array
    {
        $all = [];
        foreach ($this->target()->headers as [$name, $values]) {
            $all[$name] = $values;
        }

        return $all;
    }

    /** $response with each default whose name it does not set itself; applying empties the defaults. */
    public function applyTo(ResponseInterface $response): ResponseInterface
    {
        $target = $this->target();
        [$headers, $target->headers] = [$target->headers, []];
        foreach ($headers as [$name, $values]) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $values);
            }
        }

        return $response;
    }

    /** The defaults the calls work on: the current frame's for frame-bound ones, else these. */
    private function target(): self
    {
        if (!$this->frameBound) {
            return $this;
        }

        return Contexts::slot(self::class, static fn (): self => new self()) ?? $this;
    }
}
