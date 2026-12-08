<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Session;

use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Http\CookieQueue;
use Preflow\Core\Http\ResponseHeaderDefaults;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SessionMiddleware implements MiddlewareInterface
{
    /**
     * Request attribute: true runs the request without a session (no start, no
     * cookie, nobody signed in), as for an internal anonymous render.
     */
    public const string WITHOUT_SESSION = 'preflow.session.without';

    /**
     * Request attribute: true when the session started outside the session paths only because
     * the visitor brought its cookie (a signed-in visitor on a public page).
     */
    public const string RESUMED_BY_COOKIE = 'preflow.session.resumed_by_cookie';

    /**
     * @param list<string>|null $paths path prefixes that get a session; null means every request.
     *                                 Elsewhere a session starts only when the request carries
     *                                 the session cookie (it resumes: a signed-in visitor keeps
     *                                 their session on public pages); a visitor without one gets
     *                                 none: no session start, no cookie.
     * @param string|null $cookie the session cookie's name; session_name() when null. A
     *                            RequestSession (since 0.105.0) is started with this cookie's
     *                            value, so it must be the name the session sets its cookie under.
     * @param ResponseHeaderDefaults|null $headerDefaults since 0.105.0: where a RequestSession's
     *        headers other than its cookie go (its cache headers), for the kernel to add after the
     *        whole pipeline where the final response has no such header, as PHP merged the
     *        headers it sent natively: no middleware takes them for the page's own (SEO keeps its
     *        cards). Null puts them on this middleware's response, where it has no such header.
     */
    public function __construct(
        private readonly SessionInterface $session,
        private readonly ?array $paths = null,
        private readonly ?string $cookie = null,
        private readonly ?ResponseHeaderDefaults $headerDefaults = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // An internal render (audit, GEO, rebuild, verify, preview) is an anonymous visitor's: no session.
        // Nor has a role view (view as role, since 0.81.0), whatever its purpose: the session the
        // request carries is the editor's, never started, aged, read, written or closed by it. A
        // session already on the request (the admin's own request handed to the role view) is
        // taken off it, so nothing downstream (CSRF, a flash) reaches it either.
        $current = Contexts::peek();
        if ($request->getAttribute(self::WITHOUT_SESSION) === true || $current !== null && ($current->purpose->isInternal() || $current->viewer->isSynthetic())) {
            if ($current !== null && $current->viewer->isSynthetic()) {
                $request = $request->withoutAttribute(SessionInterface::class);
            }

            return $handler->handle($request);
        }
        $onPath = $this->applies($request->getUri()->getPath());
        if (!$onPath && !$this->carriesCookie($request)) {
            return $handler->handle($request);
        }

        // A RequestSession (since 0.105.0) takes its id from the request's cookie and answers with
        // headers; any other session starts and sends its cookie its own way, as before.
        $requestSession = $this->session instanceof RequestSession ? $this->session : null;
        if ($requestSession !== null) {
            $requestSession->startWithCookie($this->cookieValue($request));
        } else {
            $this->session->start();
        }
        // A previewed page's follow-up (it carries a preview token) does not use up the editor's
        // flash: it is meant for the editor's next own page (since 0.81.0).
        if (\Preflow\Core\Context\Preview\PreviewToken::strip($request) === $request) {
            $this->session->ageFlash();
        }

        $request = $request->withAttribute(SessionInterface::class, $this->session);
        if (!$onPath) {
            $request = $request->withAttribute(self::RESUMED_BY_COOKIE, true);
        }
        if ($current !== null) {
            // The render's request carries its session from here on (ofCurrentRender()).
            Contexts::narrow(static fn (RenderContext $ctx): RenderContext => $ctx->for($request));
        }

        if ($requestSession === null) {
            $response = $handler->handle($request);

            $this->session->close();

            return $response;
        }

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $e) {
            // The error page the kernel answers with sets the frame's queued cookies: a new
            // session's cookie reaches the browser on it, as header() did.
            // Its cache headers reach it through the header defaults, as on any response.
            $queue = CookieQueue::ofCurrentFrame();
            $headers = $requestSession->responseHeaders();
            foreach ($headers['Set-Cookie'] ?? [] as $cookie) {
                $queue->queue($cookie);
            }
            $this->deferHeaders($headers);
            $this->session->close();

            throw $e;
        }
        $headers = $requestSession->responseHeaders();
        $response = self::withSessionHeaders($response, $this->headerDefaults === null ? $headers : array_intersect_key($headers, ['Set-Cookie' => true]));
        $this->deferHeaders($headers);
        $this->session->close();

        return $response;
    }

    /**
     * The session of the current render: the SessionInterface attribute its request carries once
     * this middleware started the session. Null outside every render, and in a render without a
     * session (an internal render, a public path without the session cookie), and under a role
     * view (view as role), also one narrowed into a role view after its session started. flash(),
     * csrf_token() and old() read it, so a render never reads another render's session.
     *
     * @since 0.81.0
     */
    public static function ofCurrentRender(): ?SessionInterface
    {
        $ctx = Contexts::peek();
        if ($ctx === null || $ctx->viewer->isSynthetic()) {
            return null;
        }
        $session = $ctx->request?->request?->getAttribute(SessionInterface::class);

        return $session instanceof SessionInterface ? $session : null;
    }

    private function carriesCookie(ServerRequestInterface $request): bool
    {
        return $this->cookieValue($request) !== null;
    }

    /** The session cookie's value on $request, null without one (or an empty one). */
    private function cookieValue(ServerRequestInterface $request): ?string
    {
        $name = $this->cookie ?? session_name();
        $value = is_string($name) && $name !== '' ? ($request->getCookieParams()[$name] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * $response with the session's headers: each one the response does not set itself (its own
     * Cache-Control wins), and the session cookie next to the response's own cookies.
     *
     * @param array<string, list<string>> $headers
     */
    private static function withSessionHeaders(ResponseInterface $response, array $headers): ResponseInterface
    {
        foreach ($headers as $name => $values) {
            if (strcasecmp($name, 'Set-Cookie') === 0) {
                foreach ($values as $value) {
                    $response = $response->withAddedHeader($name, $value);
                }
            } elseif (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $values);
            }
        }

        return $response;
    }

    /**
     * Hands the session's headers other than its cookie to the header defaults, when there are
     * any, for the kernel to add after the pipeline.
     *
     * @param array<string, list<string>> $headers
     */
    private function deferHeaders(array $headers): void
    {
        foreach ($headers as $name => $values) {
            if (strcasecmp($name, 'Set-Cookie') !== 0) {
                $this->headerDefaults?->set($name, $values);
            }
        }
    }

    private function applies(string $path): bool
    {
        if ($this->paths === null) {
            return true;
        }
        foreach ($this->paths as $prefix) {
            $prefix = rtrim($prefix, '/');
            if ($prefix === '' || $path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
