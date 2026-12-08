<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http\Session;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\RoleView;
use Preflow\Core\Context\Site;
use Preflow\Core\Context\SystemClock;
use Preflow\Core\Http\CookieQueue;
use Preflow\Core\Http\LocaleUrls;
use Preflow\Core\Http\ResponseHeaderDefaults;
use Preflow\Core\Http\Session\NativeSession;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Core\Http\Session\SessionMiddleware;
use Preflow\Testing\ArraySession;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SessionMiddlewareTest extends TestCase
{
    use ChecksFrameBalance;

    private function createRequest(): ServerRequestInterface
    {
        return (new Psr17Factory())->createServerRequest('GET', '/');
    }

    private function createHandler(?ServerRequestInterface &$captured = null): RequestHandlerInterface
    {
        return new class($captured) implements RequestHandlerInterface {
            public function __construct(private ?ServerRequestInterface &$captured) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured = $request;
                return new Response(200);
            }
        };
    }

    protected function tearDown(): void
    {
        Contexts::reset();
    }

    /**
     * A role view (view as role) has no session, whatever its purpose: the cookie the request
     * carries is the editor's, so the middleware never starts, ages, reads or closes that session,
     * and ofCurrentRender() is null inside, also when the frame was narrowed into the role view
     * after its session started.
     */
    public function test_a_role_view_never_touches_the_session_the_request_carries(): void
    {
        $site = new Site('https://example.test', ['en'], 'en', new LocaleUrls(['en'], 'en'));
        $request = (new Psr17Factory())->createServerRequest('GET', 'https://example.test/')->withCookieParams(['sess' => 'editor-cookie']);
        foreach ([Purpose::Visit, Purpose::Fragment, Purpose::Preview] as $purpose) {
            $session = new SpySession();
            $middleware = new SessionMiddleware($session, null, 'sess');
            $ctx = RenderContext::fromRequest($request, $site, new SystemClock())->asVisitor()->asRole(new RoleView('member', ['gold']))->because($purpose);

            [$attached, $current] = Contexts::run($ctx, function () use ($middleware, $request): array {
                $captured = null;
                $current = 'unset';
                $middleware->process($request, new class($captured, $current) implements RequestHandlerInterface {
                    public function __construct(private ?ServerRequestInterface &$captured, private mixed &$current) {}

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        $this->captured = $request;
                        $this->current = SessionMiddleware::ofCurrentRender();

                        return new Response(200);
                    }
                });

                return [$captured?->getAttribute(SessionInterface::class), $current];
            });

            $this->assertSame([], $session->calls, $purpose->value . ': the editor\'s session is never touched');
            $this->assertNull($attached, $purpose->value);
            $this->assertNull($current, $purpose->value);
        }

        // A frame whose request carries a session and is then narrowed into a role view reads none.
        $session = new SpySession();
        $visit = RenderContext::fromRequest($request->withAttribute(SessionInterface::class, $session), $site, new SystemClock());
        $seen = Contexts::run($visit, static function (): array {
            $before = SessionMiddleware::ofCurrentRender();
            Contexts::narrow(static fn (RenderContext $c): RenderContext => $c->asRole(new RoleView('member', ['gold'])));

            return [$before, SessionMiddleware::ofCurrentRender()];
        });
        $this->assertSame([$session, null], $seen);
    }

    /**
     * The request handed to a role view may already carry the editor's session (the admin's own
     * request object): the role view's handler gets it without, and nothing touches it.
     */
    public function test_a_role_view_gets_no_session_a_request_already_carries(): void
    {
        $site = new Site('https://example.test', ['en'], 'en', new LocaleUrls(['en'], 'en'));
        foreach ([Purpose::Visit, Purpose::Fragment, Purpose::Preview] as $purpose) {
            $session = new SpySession();
            $request = (new Psr17Factory())->createServerRequest('GET', 'https://example.test/')
                ->withCookieParams(['sess' => 'editor-cookie'])
                ->withAttribute(SessionInterface::class, $session);
            $ctx = RenderContext::fromRequest((new Psr17Factory())->createServerRequest('GET', 'https://example.test/'), $site, new SystemClock())->asVisitor()->asRole(new RoleView('member', ['gold']))->because($purpose);

            [$attached, $current] = Contexts::run($ctx, function () use ($session, $request): array {
                $captured = null;
                $current = 'unset';
                (new SessionMiddleware($session, null, 'sess'))->process($request, new class($captured, $current) implements RequestHandlerInterface {
                    public function __construct(private ?ServerRequestInterface &$captured, private mixed &$current) {}

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        $this->captured = $request;
                        $this->current = SessionMiddleware::ofCurrentRender();

                        return new Response(200);
                    }
                });

                return [$captured?->getAttribute(SessionInterface::class), $current];
            });

            $this->assertNull($attached, $purpose->value . ': the handler gets no session');
            $this->assertNull($current, $purpose->value);
            $this->assertSame([], $session->calls, $purpose->value . ': the editor\'s session is never touched');
        }

        // An internal render that is no role view keeps what its request carries, as before.
        $session = new SpySession();
        $request = (new Psr17Factory())->createServerRequest('GET', 'https://example.test/')->withAttribute(SessionInterface::class, $session);
        $ctx = RenderContext::internal(Purpose::Audit, $site, new SystemClock(), '/');
        $attached = Contexts::run($ctx, function () use ($session, $request): mixed {
            $captured = null;
            (new SessionMiddleware($session))->process($request, $this->createHandler($captured));

            return $captured?->getAttribute(SessionInterface::class);
        });
        $this->assertSame($session, $attached);
    }

    public function test_attaches_session_to_request_attribute(): void
    {
        $session = new ArraySession();
        $middleware = new SessionMiddleware($session);

        $captured = null;
        $handler = $this->createHandler($captured);

        $middleware->process($this->createRequest(), $handler);

        $this->assertNotNull($captured);
        $this->assertSame($session, $captured->getAttribute(SessionInterface::class));
    }

    public function test_starts_session(): void
    {
        $session = new ArraySession();
        $middleware = new SessionMiddleware($session);

        $this->assertFalse($session->isStarted());

        $middleware->process($this->createRequest(), $this->createHandler());

        $this->assertTrue($session->isStarted());
    }

    public function test_ages_flash_data_across_requests(): void
    {
        $session = new ArraySession();

        // First request: set a flash message
        $session->start();
        $session->flash('notice', 'Welcome!');

        // Flash is readable in the same request (in current)
        $this->assertSame('Welcome!', $session->getFlash('notice'));

        // Second request: middleware ages flash
        $middleware = new SessionMiddleware($session);
        $middleware->process($this->createRequest(), $this->createHandler());

        // Flash is still readable (moved to previous)
        $this->assertSame('Welcome!', $session->getFlash('notice'));

        // Third request: middleware ages flash again — previous is now cleared
        $middleware->process($this->createRequest(), $this->createHandler());

        // Flash is now gone
        $this->assertNull($session->getFlash('notice'));
    }

    // -----------------------------------------------------------------------
    // A RequestSession: the id from the request's cookie, headers on the response (0.105)
    // -----------------------------------------------------------------------

    /** A handler that runs $body with the request and answers with $response (200 by default). */
    private static function handlerRunning(\Closure $body, ?ResponseInterface $response = null): RequestHandlerInterface
    {
        return new class($body, $response) implements RequestHandlerInterface {
            public function __construct(private readonly \Closure $body, private readonly ?ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->body)($request->getAttribute(SessionInterface::class));

                return $this->response ?? new Response(200);
            }
        };
    }

    #[RunInSeparateProcess]
    public function test_resumes_the_session_named_by_the_request_cookie(): void
    {
        $middleware = new SessionMiddleware(new NativeSession(['cookie' => 'sess']), null, 'sess');

        $first = $middleware->process($this->createRequest(), self::handlerRunning(static function (SessionInterface $session): void {
            $session->set('x', 1);
        }));
        $this->assertSame(1, preg_match('/^sess=([a-zA-Z0-9%-]+); path=\/; HttpOnly; SameSite=Lax$/', $first->getHeaderLine('Set-Cookie'), $m), $first->getHeaderLine('Set-Cookie'));
        $id = urldecode($m[1]);

        $read = null;
        $second = $middleware->process($this->createRequest()->withCookieParams(['sess' => $id]), self::handlerRunning(static function (SessionInterface $session) use (&$read): void {
            $read = [$session->getId(), $session->get('x')];
        }));
        $this->assertSame([$id, 1], $read);
        $this->assertFalse($second->hasHeader('Set-Cookie'), 'lifetime 0: a resumed session sends no cookie');
        $this->assertSame('no-store, no-cache, must-revalidate', $second->getHeaderLine('Cache-Control'));

        // Review Focus 1: the next request without the cookie gets a new, empty session.
        $third = $middleware->process($this->createRequest(), self::handlerRunning(static function (SessionInterface $session) use (&$read): void {
            $read = [$session->getId(), $session->get('x')];
        }));
        $this->assertNotSame($id, $read[0]);
        $this->assertNull($read[1]);
        $this->assertStringStartsWith('sess=' . $read[0] . ';', $third->getHeaderLine('Set-Cookie'));
    }

    #[RunInSeparateProcess]
    public function test_regenerate_in_the_handler_sends_the_new_id(): void
    {
        $middleware = new SessionMiddleware(new NativeSession(['cookie' => 'sess']), null, 'sess');
        $first = $middleware->process($this->createRequest(), $this->createHandler());
        $id = urldecode(explode(';', substr($first->getHeaderLine('Set-Cookie'), strlen('sess=')))[0]);

        foreach (['regenerate', 'invalidate'] as $method) {
            $new = null;
            $response = $middleware->process($this->createRequest()->withCookieParams(['sess' => $id]), self::handlerRunning(static function (SessionInterface $session) use ($method, &$new): void {
                $session->{$method}();
                $new = $session->getId();
            }));
            $this->assertNotSame($id, $new, $method);
            $this->assertSame(['sess=' . $new . '; path=/; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'), $method);
            $id = $new;
        }
    }

    #[RunInSeparateProcess]
    public function test_cache_headers_follow_the_cache_limiter_and_never_override(): void
    {
        $middleware = new SessionMiddleware(new NativeSession(['cookie' => 'sess']), ['/admin'], 'sess');

        // A response without cache headers of its own gets the three PHP sent.
        $plain = $middleware->process($this->createRequest()->withUri(new \Nyholm\Psr7\Uri('/admin')), $this->createHandler());
        $this->assertSame('Thu, 19 Nov 1981 08:52:00 GMT', $plain->getHeaderLine('Expires'));
        $this->assertSame('no-store, no-cache, must-revalidate', $plain->getHeaderLine('Cache-Control'));
        $this->assertSame('no-cache', $plain->getHeaderLine('Pragma'));

        // The response's own header wins, name by name; its cookies stay next to the session's.
        $own = (new Response(200))->withHeader('Cache-Control', 'no-cache')->withHeader('Set-Cookie', 'other=1; path=/');
        $response = $middleware->process($this->createRequest()->withUri(new \Nyholm\Psr7\Uri('/admin')), self::handlerRunning(static function (): void {}, $own));
        $this->assertSame(['no-cache'], $response->getHeader('Cache-Control'));
        $this->assertSame('Thu, 19 Nov 1981 08:52:00 GMT', $response->getHeaderLine('Expires'));
        $this->assertSame('no-cache', $response->getHeaderLine('Pragma'));
        $this->assertCount(2, $response->getHeader('Set-Cookie'));
        $this->assertSame('other=1; path=/', $response->getHeader('Set-Cookie')[0]);

        // A session that never started (a public path, no cookie) adds nothing.
        $public = $middleware->process($this->createRequest()->withUri(new \Nyholm\Psr7\Uri('/news')), $this->createHandler());
        $this->assertSame([], $public->getHeaders(), 'no header at all');

        // An empty cache limiter: no cache headers, only the cookie.
        ini_set('session.cache_limiter', '');
        $none = $middleware->process($this->createRequest()->withUri(new \Nyholm\Psr7\Uri('/admin')), $this->createHandler());
        $this->assertSame(['Set-Cookie'], array_keys($none->getHeaders()));
    }

    /**
     * With header defaults (as the app wires it) the cache headers wait for the kernel, which adds
     * them after the whole pipeline: no middleware sees them as the page's own. The cookie goes on
     * the response here, as before; on a failure it is queued and the cache headers wait as well.
     */
    #[RunInSeparateProcess]
    public function test_with_header_defaults_the_cache_headers_wait_for_the_kernel(): void
    {
        $site = new Site('https://example.test', ['en'], 'en', new LocaleUrls(['en'], 'en'));
        $request = (new Psr17Factory())->createServerRequest('GET', 'https://example.test/');
        $defaults = ResponseHeaderDefaults::ofCurrentFrame();
        $middleware = new SessionMiddleware(new NativeSession(['cookie' => 'sess']), null, 'sess', $defaults);

        [$response, $waiting] = Contexts::run(RenderContext::fromRequest($request, $site, new SystemClock()), function () use ($middleware, $request, $defaults): array {
            return [$middleware->process($request, $this->createHandler()), $defaults->all()];
        });
        $this->assertSame(['Set-Cookie'], array_keys($response->getHeaders()));
        $this->assertSame([
            'Expires' => ['Thu, 19 Nov 1981 08:52:00 GMT'],
            'Cache-Control' => ['no-store, no-cache, must-revalidate'],
            'Pragma' => ['no-cache'],
        ], $waiting);

        [$queued, $waiting] = Contexts::run(RenderContext::fromRequest($request, $site, new SystemClock()), static function () use ($middleware, $request, $defaults): array {
            try {
                $middleware->process($request, self::handlerRunning(static function (): void {
                    throw new \RuntimeException('boom');
                }));
            } catch (\RuntimeException) {
            }

            return [CookieQueue::ofCurrentFrame()->pull(), $defaults->all()];
        });
        $this->assertCount(1, $queued);
        $this->assertSame(['Expires', 'Cache-Control', 'Pragma'], array_keys($waiting));
    }

    #[RunInSeparateProcess]
    public function test_a_failing_handler_queues_the_cookie_for_the_error_page(): void
    {
        $site = new Site('https://example.test', ['en'], 'en', new LocaleUrls(['en'], 'en'));
        $request = (new Psr17Factory())->createServerRequest('GET', 'https://example.test/');
        $session = new NativeSession(['cookie' => 'sess']);
        $middleware = new SessionMiddleware($session, null, 'sess');

        [$thrown, $queued] = Contexts::run(RenderContext::fromRequest($request, $site, new SystemClock()), static function () use ($middleware, $request): array {
            try {
                $middleware->process($request, self::handlerRunning(static function (): void {
                    throw new \RuntimeException('boom');
                }));
            } catch (\RuntimeException $e) {
                return [$e->getMessage(), CookieQueue::ofCurrentFrame()->pull()];
            }

            return [null, []];
        });

        $this->assertSame('boom', $thrown, 'the exception goes on');
        $this->assertSame(['sess=' . $session->getId() . '; path=/; HttpOnly; SameSite=Lax'], $queued);
        $this->assertSame(PHP_SESSION_NONE, session_status(), 'the session was written and closed');
    }
}

/** A session that records what was done with it. */
final class SpySession implements SessionInterface
{
    /** @var list<string> */
    public array $calls = [];

    public function start(): void { $this->calls[] = 'start'; }
    public function getId(): string { return 'editor-session'; }
    public function regenerate(): void { $this->calls[] = 'regenerate'; }
    public function invalidate(): void { $this->calls[] = 'invalidate'; }
    public function get(string $key, mixed $default = null): mixed { $this->calls[] = 'get:' . $key; return 'editor-value'; }
    public function set(string $key, mixed $value): void { $this->calls[] = 'set:' . $key; }
    public function has(string $key): bool { $this->calls[] = 'has:' . $key; return true; }
    public function remove(string $key): void { $this->calls[] = 'remove:' . $key; }
    public function flash(string $key, mixed $value): void { $this->calls[] = 'flash:' . $key; }
    public function getFlash(string $key, mixed $default = null): mixed { $this->calls[] = 'getFlash:' . $key; return null; }
    public function isStarted(): bool { return true; }
    public function ageFlash(): void { $this->calls[] = 'ageFlash'; }
    public function close(): void { $this->calls[] = 'close'; }
}
