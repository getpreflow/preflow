<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http\Csrf;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Container\Container;
use Preflow\Core\Error\DevErrorRenderer;
use Preflow\Core\Error\ErrorHandler;
use Preflow\Core\Exceptions\ForbiddenHttpException;
use Preflow\Core\Http\Csrf\CsrfConfig;
use Preflow\Core\Http\Csrf\CsrfMiddleware;
use Preflow\Core\Http\Csrf\CsrfSessionExpiredException;
use Preflow\Core\Http\Csrf\CsrfSignInPaths;
use Preflow\Core\Http\Csrf\CsrfToken;
use Preflow\Core\Http\Csrf\ExpiredSessionHandler;
use Preflow\Core\Http\Csrf\OriginCheck;
use Preflow\Core\Http\Csrf\StatelessCsrfToken;
use Preflow\Core\Http\MiddlewarePipeline;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Core\Kernel;
use Preflow\Core\Routing\Route;
use Preflow\Core\Routing\RouteMode;
use Preflow\Core\Routing\RouterInterface;
use Preflow\Testing\ArraySession;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CsrfMiddlewareTest extends TestCase
{
    private const KEY = 'a-real-application-key-of-32-bytes';
    private const COOKIE = 'site_session';
    private const OLD_SESSION_TOKEN = 'a0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b1';

    /** @var list<string> */
    private array $warnings = [];

    // --- 1. exempt path prefixes ---

    public function test_exempt_prefix_passes(): void
    {
        $middleware = new CsrfMiddleware(
            new CsrfConfig(exempt: ['/hooks/']),
            new OriginCheck('https://example.com'),
            $this->stateless(),
            new CsrfSignInPaths(),
            self::COOKIE,
            null,
            null,
            null,
        );

        $this->assertSame(200, $middleware->process($this->post('/hooks/stripe', ['Sec-Fetch-Site' => 'cross-site']), $this->app())->getStatusCode());
        $this->assertRefused('origin', fn () => $middleware->process($this->post('/contact', ['Sec-Fetch-Site' => 'cross-site']), $this->app()));
    }

    // --- 1b. component calls (checked since 0.104) ---

    public function test_component_post_without_token_is_refused_with_a_session(): void
    {
        $session = $this->liveSession();
        $middleware = $this->middleware();

        foreach (['/--component/action', '/--component/render', '/de/--component/action', '/t/acme/--component/action'] as $path) {
            $this->assertRefused('token', fn () => $middleware->process(
                $this->withSession($this->post($path . '?token=abc', ['Sec-Fetch-Site' => 'same-origin', 'HX-Request' => 'true']), $session),
                $this->app(),
            ));
        }
        // A forged cross-site post is refused on its origin, whatever it carries.
        $this->assertRefused('origin', fn () => $middleware->process(
            $this->withSession($this->post('/--component/action?token=abc', ['Sec-Fetch-Site' => 'cross-site']), $session),
            $this->app(),
        ));
    }

    public function test_component_post_with_token_passes(): void
    {
        $session = $this->liveSession();
        $token = (string) CsrfToken::fromSession($session)?->getValue();
        $middleware = $this->middleware();

        foreach (['/--component/action', '/de/--component/action', '/t/acme/--component/action'] as $path) {
            $request = $this->withSession($this->post($path . '?token=abc', ['Sec-Fetch-Site' => 'same-origin', 'HX-Request' => 'true', 'X-CSRF-Token' => $token]), $session);
            $this->assertSame(200, $middleware->process($request, $this->app())->getStatusCode(), $path);
        }
    }

    public function test_component_post_is_exempt_when_the_site_lists_it(): void
    {
        $config = CsrfConfig::fromArray(['exempt' => [CsrfConfig::COMPONENT_PREFIX]]);
        $middleware = new CsrfMiddleware(
            $config,
            new OriginCheck('https://example.com'),
            $this->stateless(),
            new CsrfSignInPaths(),
            self::COOKIE,
            null,
            null,
            null,
        );
        $session = $this->liveSession();

        // Every component call, also under a locale or a scope prefix; nothing else.
        foreach (['/--component/action', '/de/--component/action', '/t/acme/--component/render'] as $path) {
            $request = $this->withSession($this->post($path . '?token=abc', ['Sec-Fetch-Site' => 'cross-site']), $session);
            $this->assertSame(200, $middleware->process($request, $this->app())->getStatusCode(), $path);
        }
        $this->assertRefused('origin', fn () => $middleware->process(
            $this->withSession($this->post('/--componentx', ['Sec-Fetch-Site' => 'cross-site']), $session),
            $this->app(),
        ));
    }

    public function test_component_get_needs_no_token(): void
    {
        $session = $this->liveSession();
        $request = $this->withSession(
            (new Psr17Factory())->createServerRequest('GET', 'https://example.com/--component/render?token=abc')->withHeader('HX-Request', 'true'),
            $session,
        );

        $this->assertSame(200, $this->middleware()->process($request, $this->app())->getStatusCode());
    }

    public function test_exempt_prefixes_match_whole_path_segments(): void
    {
        $middleware = new CsrfMiddleware(
            new CsrfConfig(exempt: ['/hooks']),
            new OriginCheck('https://example.com'),
            $this->stateless(),
            new CsrfSignInPaths(),
            self::COOKIE,
            null,
            null,
            null,
        );

        foreach (['/hooks', '/hooks/', '/hooks/stripe'] as $path) {
            $this->assertSame(200, $middleware->process($this->post($path, ['Sec-Fetch-Site' => 'cross-site']), $this->app())->getStatusCode(), $path);
        }
        foreach (['/hookshot', '/hooks-admin/delete', '/--component/render', '/--componentx'] as $path) {
            $this->assertRefused('origin', fn () => $middleware->process($this->post($path, ['Sec-Fetch-Site' => 'cross-site']), $this->app()));
        }
    }

    // --- 2. API clients ---

    public function test_authorization_without_cookie_passes(): void
    {
        $request = $this->post('/api/items', ['Authorization' => 'Bearer abc']);

        $this->assertSame(200, $this->middleware()->process($request, $this->app())->getStatusCode());
    }

    public function test_authorization_with_cookie_is_checked(): void
    {
        $request = $this->post('/api/items', ['Authorization' => 'Bearer abc'])->withCookieParams(['other' => '1']);

        $this->assertRefused('no-signal', fn () => $this->middleware()->process($request, $this->app()));
    }

    // --- 3. routes marked #[CsrfExempt] ---

    public function test_route_marked_exempt_passes_and_route_is_kept_on_request(): void
    {
        $route = new Route(RouteMode::Action, 'Webhook@receive', csrfExempt: true);
        $router = $this->router($route);
        $request = $this->post('/webhook', ['Sec-Fetch-Site' => 'cross-site']);

        $captured = null;
        $response = $this->middleware(router: fn () => $router)->process($request, $this->app($captured));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($route, $captured?->getAttribute(Route::class));
        $this->assertSame(1, $router->calls);

        // A route that isn't exempt is checked, and still kept on the request.
        $plain = new Route(RouteMode::Action, 'Contact@send');
        $request = $this->post('/contact', ['Sec-Fetch-Site' => 'same-origin']);
        $this->middleware(router: fn () => $this->router($plain))->process($request, $this->app($captured));
        $this->assertSame($plain, $captured?->getAttribute(Route::class));
        $this->assertRefused('origin', fn () => $this->middleware(router: fn () => $this->router($plain))
            ->process($this->post('/contact', ['Sec-Fetch-Site' => 'cross-site']), $this->app()));
    }

    /** A catch-all route marked #[CsrfExempt] must not exempt component calls (0.104). */
    public function test_a_csrf_exempt_catch_all_route_does_not_exempt_a_component_post(): void
    {
        $router = $this->router(new Route(RouteMode::Action, 'CatchAll@any', csrfExempt: true));
        $middleware = $this->middleware(router: fn () => $router);
        $session = $this->liveSession();

        foreach (['/--component/action', '/de/--component/action', '/t/acme/--component/action'] as $path) {
            $this->assertRefused('token', fn () => $middleware->process(
                $this->withSession($this->post($path . '?token=abc', ['Sec-Fetch-Site' => 'same-origin', 'HX-Request' => 'true']), $session),
                $this->app(),
            ));
        }
        $this->assertSame(0, $router->calls, 'a component path never asks the router');

        // The same route still exempts an ordinary path.
        $this->assertSame(200, $middleware->process($this->post('/anything', ['Sec-Fetch-Site' => 'cross-site']), $this->app())->getStatusCode());
    }

    public function test_unmatched_route_falls_through_to_404_when_origin_passes(): void
    {
        $router = new \Preflow\Routing\Router();
        $pipeline = new MiddlewarePipeline();
        $pipeline->pipe($this->middleware(router: fn () => $router));
        $kernel = new Kernel(
            container: new Container(),
            router: $router,
            pipeline: $pipeline,
            errorHandler: new ErrorHandler(new DevErrorRenderer()),
            actionDispatcher: fn () => new Response(200),
            componentRenderer: fn () => new Response(200),
        );

        $this->assertSame(404, $kernel->handle($this->post('/nowhere', ['Sec-Fetch-Site' => 'same-origin']))->getStatusCode());
        $this->assertSame(403, $kernel->handle($this->post('/nowhere', ['Sec-Fetch-Site' => 'cross-site']))->getStatusCode());
    }

    // --- 4. a refused origin wins over any token ---

    public function test_cross_site_refused_even_with_valid_session_token(): void
    {
        $session = $this->liveSession();
        $request = $this->withSession($this->post('/account', ['Sec-Fetch-Site' => 'cross-site'], [
            '_csrf_token' => CsrfToken::fromSession($session)?->getValue(),
        ]), $session);

        $this->assertRefused('origin', fn () => $this->middleware()->process($request, $this->app()));
    }

    // --- 5. without a session (or without its cookie) ---

    public function test_public_post_same_origin_needs_no_token(): void
    {
        $request = $this->post('/contact', ['Origin' => 'https://example.com']);

        $this->assertSame(200, $this->middleware()->process($request, $this->app())->getStatusCode());
    }

    public function test_public_post_without_signals_needs_stateless_token(): void
    {
        $middleware = $this->middleware();
        $valid = $this->stateless()->issue();

        $this->assertSame(200, $middleware->process($this->post('/contact', [], ['_csrf_token' => $valid]), $this->app())->getStatusCode());
        $this->assertSame(200, $middleware->process($this->post('/contact', ['X-CSRF-Token' => $valid]), $this->app())->getStatusCode());
        $this->assertRefused('no-signal', fn () => $middleware->process($this->post('/contact'), $this->app()));
        $this->assertRefused('no-signal', fn () => $middleware->process($this->post('/contact', [], ['_csrf_token' => 'v1.1.forged']), $this->app()));
        $this->assertRefused('no-signal', fn () => $middleware->process(
            $this->post('/contact', [], ['_csrf_token' => (new StatelessCsrfToken('another-key-of-the-right-length!'))->issue()]),
            $this->app(),
        ));
        $this->assertSame([], $this->warnings);
    }

    public function test_public_post_without_signals_refused_when_key_is_default(): void
    {
        $middleware = $this->middleware(key: StatelessCsrfToken::DEFAULT_KEY);
        $signedWithDefault = $this->forge(StatelessCsrfToken::DEFAULT_KEY);

        $this->assertRefused('no-signal', fn () => $middleware->process($this->post('/contact', [], ['_csrf_token' => $signedWithDefault]), $this->app()));
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('app.key', $this->warnings[0]);

        // Origin signals still work without the key, and need no warning.
        $this->assertSame(200, $middleware->process($this->post('/contact', ['Sec-Fetch-Site' => 'same-origin']), $this->app())->getStatusCode());
        $this->assertCount(1, $this->warnings);
    }

    public function test_cookieless_visitor_on_session_path_is_treated_as_public(): void
    {
        $middleware = $this->middleware();

        // The session middleware started a (new) session each time, but the browser sent no session cookie.
        $sameOrigin = $this->withSession($this->post('/members/profile', ['Sec-Fetch-Site' => 'same-origin']), $this->newSession(), cookie: false);
        $this->assertSame(200, $middleware->process($sameOrigin, $this->app())->getStatusCode());

        $noSignal = $this->withSession($this->post('/members/profile', [], ['_csrf_token' => $this->stateless()->issue()]), $this->newSession(), cookie: false);
        $this->assertSame(200, $middleware->process($noSignal, $this->app())->getStatusCode());

        $nothing = $this->withSession($this->post('/members/profile'), $this->newSession(), cookie: false);
        $this->assertRefused('no-signal', fn () => $middleware->process($nothing, $this->app()));
    }

    public function test_public_token_without_signal_is_refused_when_the_request_carries_cookies(): void
    {
        // A remember-me cookie would sign the member in again; the public token proves nothing about the page.
        $middleware = $this->middleware();
        $remembered = fn (array $headers = []) => $this->withSession(
            $this->post('/members/profile', $headers, ['_csrf_token' => $this->stateless()->issue()]),
            $this->newSession(),
            cookie: false,
        );

        $this->assertRefused('no-signal', fn () => $middleware->process($remembered()->withCookieParams(['site_remember' => 'member-1|secret']), $this->app()));
        $this->assertRefused('no-signal', fn () => $middleware->process($remembered(['Cookie' => 'site_remember=x']), $this->app()));

        // A passing origin is enough, as before.
        $sameOrigin = $remembered(['Sec-Fetch-Site' => 'same-origin'])->withCookieParams(['site_remember' => 'member-1|secret']);
        $this->assertSame(200, $middleware->process($sameOrigin, $this->app())->getStatusCode());

        // No cookies at all: the public token still decides.
        $this->assertSame(200, $middleware->process($remembered(), $this->app())->getStatusCode());
    }

    // --- 6. a live session ---

    public function test_live_session_needs_session_token_and_origin(): void
    {
        $session = $this->liveSession();
        $token = CsrfToken::fromSession($session)?->getValue();
        $middleware = $this->middleware();
        $post = fn (array $headers, array $body = []) => $this->withSession($this->post('/account', $headers, $body), $session);

        $this->assertSame(200, $middleware->process($post(['Sec-Fetch-Site' => 'same-origin'], ['_csrf_token' => $token]), $this->app())->getStatusCode());
        $this->assertSame(200, $middleware->process($post(['X-CSRF-Token' => $token]), $this->app())->getStatusCode());
        $this->assertRefused('token', fn () => $middleware->process($post(['Sec-Fetch-Site' => 'same-origin']), $this->app()));
        $this->assertRefused('token', fn () => $middleware->process($post(['Sec-Fetch-Site' => 'same-origin'], ['_csrf_token' => 'forged']), $this->app()));
        $this->assertRefused('token', fn () => $middleware->process(
            $post(['Sec-Fetch-Site' => 'same-origin'], ['_csrf_token' => $this->stateless()->issue()]),
            $this->app(),
        ));
        $this->assertRefused('origin', fn () => $middleware->process($post(['Origin' => 'https://evil.test'], ['_csrf_token' => $token]), $this->app()));
    }

    public function test_empty_token_field_does_not_hide_the_header(): void
    {
        $session = $this->liveSession();
        $token = (string) CsrfToken::fromSession($session)?->getValue();
        $request = $this->withSession($this->post('/account', ['Sec-Fetch-Site' => 'same-origin', 'X-CSRF-Token' => $token], ['_csrf_token' => '']), $session);

        $this->assertSame(200, $this->middleware()->process($request, $this->app())->getStatusCode());
    }

    public function test_live_session_accepts_a_public_pages_stateless_token_on_sign_in_paths_only(): void
    {
        // A visitor with a session posts the form of a public page (a registration on the home page).
        $session = $this->liveSession();
        $middleware = $this->middleware(signIn: ['/members/register']);
        $post = fn (string $path, array $headers) => $this->withSession($this->post($path, $headers, ['_csrf_token' => $this->stateless()->issue()]), $session);

        $captured = null;
        $this->assertSame(200, $middleware->process($post('/members/register', ['Sec-Fetch-Site' => 'same-origin']), $this->app($captured))->getStatusCode());
        $this->assertSame(CsrfToken::fromSession($session)?->getValue(), $captured?->getAttribute(CsrfToken::class)?->getValue());

        // Not without a passing origin, and nowhere else: there it is the session token.
        $this->assertRefused('token', fn () => $middleware->process($post('/members/register', []), $this->app()));
        $this->assertRefused('token', fn () => $middleware->process($post('/members/profile', ['Sec-Fetch-Site' => 'same-origin']), $this->app()));
        $this->assertRefused('origin', fn () => $middleware->process($post('/members/register', ['Sec-Fetch-Site' => 'cross-site']), $this->app()));
    }

    public function test_a_session_resumed_by_its_cookie_on_a_public_path_takes_the_public_token(): void
    {
        // A visitor with a leftover session cookie was served a cached page (the stateless token)
        // and posts its form on that public path: the session only resumed because of the cookie.
        $session = $this->liveSession();
        $middleware = $this->middleware();
        $post = fn (array $headers, bool $resumed = true) => $this->withSession($this->post('/like', $headers, ['_csrf_token' => $this->stateless()->issue()]), $session)
            ->withAttribute(\Preflow\Core\Http\Session\SessionMiddleware::RESUMED_BY_COOKIE, $resumed ?: null);

        $this->assertSame(200, $middleware->process($post(['Sec-Fetch-Site' => 'same-origin']), $this->app())->getStatusCode());

        // Still only with a passing origin, and not where the session belongs (a session path).
        $this->assertRefused('token', fn () => $middleware->process($post([]), $this->app()));
        $this->assertRefused('origin', fn () => $middleware->process($post(['Sec-Fetch-Site' => 'cross-site']), $this->app()));
        $this->assertRefused('token', fn () => $middleware->process($post(['Sec-Fetch-Site' => 'same-origin'], resumed: false), $this->app()));
    }

    public function test_live_session_without_its_cookie_is_still_checked_on_its_token(): void
    {
        // Resumed by other means than the configured cookie (trans_sid, a custom session, a worker runtime).
        $session = $this->liveSession();
        $token = CsrfToken::fromSession($session)?->getValue();
        $post = fn (array $body) => $this->withSession($this->post('/account', ['Sec-Fetch-Site' => 'same-origin'], $body), $session, cookie: false);

        $this->assertRefused('token', fn () => $this->middleware()->process($post([]), $this->app()));
        $this->assertRefused('token', fn () => $this->middleware()->process($post(['_csrf_token' => $this->stateless()->issue()]), $this->app()));
        $this->assertSame(200, $this->middleware()->process($post(['_csrf_token' => $token]), $this->app())->getStatusCode());
    }

    // --- 7. a new session (the one the form came from is gone, or the page was public) ---

    public function test_new_session_accepts_valid_stateless_token_with_passing_origin(): void
    {
        $session = $this->newSession();
        $request = $this->withSession($this->post('/members/like', ['Sec-Fetch-Site' => 'same-origin'], [
            '_csrf_token' => $this->stateless()->issue(),
        ]), $session);

        $captured = null;
        $response = $this->middleware()->process($request, $this->app($captured));

        $this->assertSame(200, $response->getStatusCode());
        $token = $captured?->getAttribute(CsrfToken::class);
        $this->assertInstanceOf(CsrfToken::class, $token);
        $this->assertFalse($token->isStateless(), 'the page rendered next uses the new session token');
        $this->assertSame(CsrfToken::fromSession($session)?->getValue(), $token->getValue());
    }

    public function test_new_session_refuses_stateless_token_without_signal(): void
    {
        $request = $this->withSession($this->post('/members/like', [], ['_csrf_token' => $this->stateless()->issue()]), $this->newSession());

        $this->assertRefused('no-signal', fn () => $this->middleware()->process($request, $this->app()));
    }

    public function test_new_session_without_token_is_refused(): void
    {
        $handler = $this->expiredHandler(new Response(303));
        $request = $this->withSession($this->post('/account', ['Sec-Fetch-Site' => 'same-origin'], ['_csrf_token' => '']), $this->newSession());

        $this->assertRefused('token', fn () => $this->middleware(handler: $handler)->process($request, $this->app()));
        $this->assertSame([], $handler->calls);
    }

    public function test_expired_session_on_sign_in_path_passes(): void
    {
        $handler = $this->expiredHandler(new Response(303));
        $middleware = $this->middleware(signIn: ['/members/login/'], handler: $handler);

        foreach (['/members/login', '/members/login/'] as $path) {
            $request = $this->withSession($this->post($path, ['Sec-Fetch-Site' => 'same-origin'], [
                '_csrf_token' => self::OLD_SESSION_TOKEN,
                'password' => 'secret',
            ]), $this->newSession());

            $captured = null;
            $this->assertSame(200, $middleware->process($request, $this->app($captured))->getStatusCode());
            $this->assertNotNull($captured);
        }

        $this->assertSame([], $handler->calls);

        // Only the exact path: a sub path is another form.
        $request = $this->withSession($this->post('/members/login/extra', ['Sec-Fetch-Site' => 'same-origin'], [
            '_csrf_token' => self::OLD_SESSION_TOKEN,
        ]), $this->newSession());
        $this->assertSame(303, $middleware->process($request, $this->app())->getStatusCode());
    }

    public function test_expired_session_elsewhere_uses_site_handler_first(): void
    {
        $responded = [];
        $responder = function (ServerRequestInterface $request) use (&$responded): ResponseInterface {
            $responded[] = $request;
            return new Response(409);
        };
        $request = fn () => $this->withSession($this->post('/objects/1/edit', ['Origin' => 'https://example.com'], [
            '_csrf_token' => self::OLD_SESSION_TOKEN,
            'title' => 'typed',
        ]), $this->newSession());

        // The site's handler answers first; the app doesn't run.
        $handler = $this->expiredHandler(new Response(303, ['Location' => '/login']));
        $captured = null;
        $response = $this->middleware(handler: $handler, responder: $responder)->process($request(), $this->app($captured));
        $this->assertSame(303, $response->getStatusCode());
        $this->assertNull($captured);
        $this->assertCount(1, $handler->calls);
        $this->assertInstanceOf(CsrfToken::class, $handler->calls[0]->getAttribute(CsrfToken::class));
        $this->assertSame([], $responded);

        // A handler that declines leaves it to the framework's responder.
        $declining = $this->expiredHandler(null);
        $response = $this->middleware(handler: $declining, responder: $responder)->process($request(), $this->app($captured));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertCount(1, $declining->calls);
        $this->assertCount(1, $responded);
        $this->assertNull($captured);

        // Neither: the exception, as before.
        $e = $this->catch(fn () => $this->middleware()->process($request(), $this->app()));
        $this->assertInstanceOf(CsrfSessionExpiredException::class, $e);
    }

    public function test_expired_session_without_signal_throws_expired_exception(): void
    {
        $handler = $this->expiredHandler(new Response(303));
        $middleware = $this->middleware(signIn: ['/members/login'], handler: $handler);

        foreach (['/members/login', '/objects/1/edit'] as $path) {
            $request = $this->withSession($this->post($path, [], ['_csrf_token' => self::OLD_SESSION_TOKEN]), $this->newSession());

            $e = $this->catch(fn () => $middleware->process($request, $this->app()));
            $this->assertInstanceOf(CsrfSessionExpiredException::class, $e);
        }

        $this->assertSame([], $handler->calls);
    }

    public function test_session_token_without_session_cookie_but_with_other_cookies_is_the_expired_case(): void
    {
        // The session cookie ran out in the browser (its lifetime) while the remember-me cookie
        // stayed: the form posts its old session token without the session cookie.
        $request = fn (string $path, array $headers = ['Sec-Fetch-Site' => 'same-origin']) => $this->post($path, $headers, [
            '_csrf_token' => self::OLD_SESSION_TOKEN,
            'title' => 'typed',
        ])->withAttribute(SessionInterface::class, $this->newSession())->withCookieParams(['site_remember' => 'member-1|secret']);

        // The site's handler answers; the app never runs.
        $handler = $this->expiredHandler(new Response(303, ['Location' => '/login']));
        $captured = null;
        $response = $this->middleware(signIn: ['/members/login'], handler: $handler)->process($request('/objects/1/edit'), $this->app($captured));
        $this->assertSame(303, $response->getStatusCode());
        $this->assertNull($captured);
        $this->assertCount(1, $handler->calls);

        // Without a handler, the framework's responder.
        $responded = 0;
        $responder = function () use (&$responded): ResponseInterface {
            $responded++;
            return new Response(303, ['Location' => '/objects/1/edit']);
        };
        $response = $this->middleware(responder: $responder)->process($request('/objects/1/edit'), $this->app($captured));
        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame(1, $responded);
        $this->assertNull($captured);

        // A Cookie header alone counts too.
        $headerOnly = $this->post('/objects/1/edit', ['Sec-Fetch-Site' => 'same-origin', 'Cookie' => 'site_remember=x'], ['_csrf_token' => self::OLD_SESSION_TOKEN])
            ->withAttribute(SessionInterface::class, $this->newSession());
        $this->assertSame(303, $this->middleware(responder: $responder)->process($headerOnly, $this->app($captured))->getStatusCode());
        $this->assertNull($captured);

        // Without an origin signal: the expired exception.
        $e = $this->catch(fn () => $this->middleware(handler: $handler)->process($request('/objects/1/edit', []), $this->app()));
        $this->assertInstanceOf(CsrfSessionExpiredException::class, $e);

        // A sign-in path passes (the posted password is the proof).
        $this->assertSame(200, $this->middleware(signIn: ['/members/login'], handler: $handler)->process($request('/members/login'), $this->app())->getStatusCode());
        $this->assertCount(1, $handler->calls);
    }

    public function test_session_token_without_any_cookie_stays_public(): void
    {
        // A browser that blocks cookies sends none: nothing ambient to act in the visitor's name.
        $request = $this->post('/objects/1/edit', ['Sec-Fetch-Site' => 'same-origin'], ['_csrf_token' => self::OLD_SESSION_TOKEN])
            ->withAttribute(SessionInterface::class, $this->newSession());
        $this->assertSame(200, $this->middleware()->process($request, $this->app())->getStatusCode());

        // Other cookies with a public page's stateless token: public as well.
        $stateless = $this->post('/objects/1/edit', ['Sec-Fetch-Site' => 'same-origin'], ['_csrf_token' => $this->stateless()->issue()])
            ->withAttribute(SessionInterface::class, $this->newSession())->withCookieParams(['site_remember' => 'x']);
        $this->assertSame(200, $this->middleware()->process($stateless, $this->app())->getStatusCode());
    }

    // --- the CsrfToken request attribute ---

    public function test_token_attribute_is_stateless_without_session(): void
    {
        $captured = null;
        $this->middleware()->process($this->get('/'), $this->app($captured));
        $token = $captured?->getAttribute(CsrfToken::class);
        $this->assertInstanceOf(CsrfToken::class, $token);
        $this->assertTrue($token->isStateless());
        $this->assertTrue($this->stateless()->verify($token->getValue()));

        // With a session: the session token.
        $session = $this->newSession();
        $this->middleware()->process($this->withSession($this->get('/'), $session), $this->app($captured));
        $token = $captured?->getAttribute(CsrfToken::class);
        $this->assertInstanceOf(CsrfToken::class, $token);
        $this->assertFalse($token->isStateless());
        $this->assertSame(CsrfToken::fromSession($session)?->getValue(), $token->getValue());

        // Without a session and without a usable key: none.
        $this->middleware(key: StatelessCsrfToken::DEFAULT_KEY)->process($this->get('/'), $this->app($captured));
        $this->assertNotNull($captured);
        $this->assertNull($captured->getAttribute(CsrfToken::class));

        // Unsafe requests carry it too.
        $this->middleware()->process($this->post('/contact', ['Sec-Fetch-Site' => 'same-origin']), $this->app($captured));
        $this->assertTrue($captured?->getAttribute(CsrfToken::class)?->isStateless());
    }

    public function test_safe_methods_pass_without_checks(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $request = (new Psr17Factory())->createServerRequest($method, 'https://example.com/x')
                ->withHeader('Sec-Fetch-Site', 'cross-site');
            $this->assertSame(200, $this->middleware()->process($request, $this->app())->getStatusCode());
        }
    }

    public function test_session_cookie_name_defaults_to_session_name(): void
    {
        $middleware = new CsrfMiddleware(
            new CsrfConfig(),
            new OriginCheck('https://example.com'),
            $this->stateless(),
            new CsrfSignInPaths(),
            null,
            null,
            null,
            null,
        );
        $request = $this->post('/account', ['Sec-Fetch-Site' => 'same-origin'])
            ->withAttribute(SessionInterface::class, $this->liveSession())
            ->withCookieParams([session_name() => 'abc']);

        $this->assertRefused('token', fn () => $middleware->process($request, $this->app()));
    }

    // --- helpers ---

    /** @param list<string> $signIn */
    private function middleware(
        array $signIn = [],
        ?\Closure $router = null,
        ?ExpiredSessionHandler $handler = null,
        ?\Closure $responder = null,
        string $key = self::KEY,
    ): CsrfMiddleware {
        $paths = new CsrfSignInPaths();
        foreach ($signIn as $path) {
            $paths->add($path);
        }

        return new CsrfMiddleware(
            new CsrfConfig(),
            new OriginCheck('https://example.com'),
            new StatelessCsrfToken($key),
            $paths,
            self::COOKIE,
            $router,
            $handler,
            $responder,
            function (string $message): void {
                $this->warnings[] = $message;
            },
        );
    }

    private function stateless(): StatelessCsrfToken
    {
        return new StatelessCsrfToken(self::KEY);
    }

    /** A token correctly signed with $key for the current slot. */
    private function forge(string $key): string
    {
        $slot = intdiv(time(), 86400);
        $mac = hash_hmac('sha256', "v1|$slot|preflow.csrf", $key, true);

        return 'v1.' . $slot . '.' . rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $body
     */
    private function post(string $path, array $headers = [], array $body = []): ServerRequestInterface
    {
        $request = (new Psr17Factory())->createServerRequest('POST', 'https://example.com' . $path)->withParsedBody($body);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    private function get(string $path): ServerRequestInterface
    {
        return (new Psr17Factory())->createServerRequest('GET', 'https://example.com' . $path);
    }

    private function withSession(ServerRequestInterface $request, SessionInterface $session, bool $cookie = true): ServerRequestInterface
    {
        $request = $request->withAttribute(SessionInterface::class, $session);

        return $cookie ? $request->withCookieParams([self::COOKIE => $session->getId()]) : $request;
    }

    /** A session that held a token before this request. */
    private function liveSession(): ArraySession
    {
        $session = new ArraySession();
        $session->start();
        CsrfToken::generate($session);

        return $session;
    }

    /** A session started for this request, without a token yet. */
    private function newSession(): ArraySession
    {
        $session = new ArraySession();
        $session->start();

        return $session;
    }

    private function app(?ServerRequestInterface &$captured = null): RequestHandlerInterface
    {
        $captured = null;

        return new class($captured) implements RequestHandlerInterface {
            public function __construct(private ?ServerRequestInterface &$captured) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured = $request;
                return new Response(200);
            }
        };
    }

    private function router(Route $route): RouterInterface
    {
        return new class($route) implements RouterInterface {
            public int $calls = 0;

            public function __construct(private readonly Route $route) {}

            public function match(ServerRequestInterface $request): Route
            {
                $this->calls++;
                return $this->route;
            }
        };
    }

    private function assertRefused(string $reason, \Closure $run): void
    {
        $e = $this->catch($run);
        $this->assertInstanceOf(ForbiddenHttpException::class, $e);
        $this->assertNotInstanceOf(CsrfSessionExpiredException::class, $e);
        $this->assertSame('CSRF check failed: ' . $reason . '.', $e->getMessage());
    }

    private function catch(\Closure $run): \Throwable
    {
        try {
            $run();
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail('expected an exception');
    }

    private function expiredHandler(?ResponseInterface $answer): object
    {
        return new class($answer) implements ExpiredSessionHandler {
            /** @var list<ServerRequestInterface> */
            public array $calls = [];

            public function __construct(private readonly ?ResponseInterface $answer) {}

            public function handle(ServerRequestInterface $request): ?ResponseInterface
            {
                $this->calls[] = $request;
                return $this->answer;
            }
        };
    }
}
