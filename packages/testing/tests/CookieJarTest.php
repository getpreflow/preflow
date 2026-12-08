<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\Session\NativeSession;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Core\Http\Session\SessionMiddleware;
use Preflow\Testing\ChecksFrameBalance;
use Preflow\Testing\CookieJar;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CookieJarTest extends TestCase
{
    use ChecksFrameBalance;

    /** A handler that answers with $setCookies and records the cookies each request brought. */
    private static function echoing(array $setCookies, array &$seen): RequestHandlerInterface
    {
        return new class($setCookies, $seen) implements RequestHandlerInterface {
            public function __construct(private readonly array $setCookies, private array &$seen) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen[] = [$request->getCookieParams(), $request->getHeaderLine('Cookie')];

                return new Response(200, $this->setCookies === [] ? [] : ['Set-Cookie' => $this->setCookies]);
            }
        };
    }

    public function test_keeps_set_cookies_and_sends_them_by_path(): void
    {
        $jar = new CookieJar();
        $seen = [];
        $jar->send(self::echoing(['a=1%2C2; path=/', 'admin=x; Path=/folio; HttpOnly', 'deep=y'], $seen), new ServerRequest('GET', 'https://site.test/folio/login'));

        $jar->send(self::echoing([], $seen), new ServerRequest('GET', 'https://site.test/news'));
        $jar->send(self::echoing([], $seen), (new ServerRequest('GET', 'https://site.test/folio/pages'))->withCookieParams(['a' => 'own']));
        $jar->send(self::echoing([], $seen), new ServerRequest('GET', 'https://site.test/folioX'));

        $this->assertSame([], $seen[0][0], 'the first request brought none');
        $this->assertSame([['a' => '1,2'], 'a=1%2C2'], $seen[1], 'decoded as PHP gives $_COOKIE; /folio and the default path /folio stay out');
        $this->assertSame(['a' => 'own', 'admin' => 'x', 'deep' => 'y'], $seen[2][0], "the request's own cookie wins");
        $this->assertSame(['a' => '1,2'], $seen[3][0], '/folio does not match /folioX');
    }

    public function test_an_expired_cookie_is_removed(): void
    {
        $jar = new CookieJar();
        $seen = [];
        $jar->send(self::echoing(['s=1; path=/', 't=2; path=/'], $seen), new ServerRequest('GET', 'https://site.test/'));
        $this->assertSame('1', $jar->value('s'));

        $jar->send(self::echoing(['s=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0; path=/', 't=; expires=Thu, 01 Jan 1970 00:00:01 GMT; path=/'], $seen), new ServerRequest('GET', 'https://site.test/'));
        $this->assertNull($jar->value('s'), 'Max-Age=0');
        $this->assertNull($jar->value('t'), 'an expiry in the past');

        // A longer path wins for one name.
        $jar->set('n', 'root');
        $jar->set('n', 'admin', '/admin');
        $this->assertSame('admin', $jar->value('n', '/admin/x'));
        $this->assertSame('root', $jar->value('n', '/'));
    }

    #[RunInSeparateProcess]
    public function test_carries_a_native_session_from_request_to_request(): void
    {
        $middleware = new SessionMiddleware(new NativeSession(['cookie' => 'jar_test']), null, 'jar_test');
        // The app: the session middleware around a route that runs $body with the session.
        $handler = static fn (\Closure $body): RequestHandlerInterface => new class($middleware, $body) implements RequestHandlerInterface {
            public function __construct(private readonly SessionMiddleware $middleware, private readonly \Closure $body) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->middleware->process($request, new class($this->body) implements RequestHandlerInterface {
                    public function __construct(private readonly \Closure $body) {}

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        ($this->body)($request->getAttribute(SessionInterface::class));

                        return new Response(200);
                    }
                });
            }
        };

        $jar = new CookieJar();
        $jar->send($handler(static fn (SessionInterface $s) => $s->set('x', 1)), new ServerRequest('GET', '/'));
        $read = null;
        $jar->send($handler(static function (SessionInterface $s) use (&$read): void {
            $read = $s->get('x');
        }), new ServerRequest('GET', '/'));
        $this->assertSame(1, $read);

        // A stored session: signed in without a request.
        $name = session_name();
        $id = $jar->storeSession('jar_test', ['user' => 'alice']);
        $this->assertSame($id, $jar->value('jar_test'));
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame($name, session_name(), 'the session name is restored');
        $this->assertSame([], $_SESSION);
        $jar->send($handler(static function (SessionInterface $s) use (&$read): void {
            $read = $s->get('user');
        }), new ServerRequest('GET', '/'));
        $this->assertSame('alice', $read);
    }
}
