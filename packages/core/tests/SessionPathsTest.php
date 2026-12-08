<?php

declare(strict_types=1);

namespace Preflow\Core\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Core\Http\Session\SessionMiddleware;
use Preflow\Testing\ArraySession;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Preflow\Testing\ChecksFrameBalance;

/**
 * session.paths: public pages get no session (and so no cookie), unless the visitor brings the
 * session cookie (signed in): then it resumes on every path.
 */
final class SessionPathsTest extends TestCase
{
    use ChecksFrameBalance;

    public function test_no_session_outside_configured_paths(): void
    {
        $session = new ArraySession();
        $captured = $this->run_('/hello', $session, ['/folio']);

        $this->assertFalse($session->isStarted());
        $this->assertNull($captured->getAttribute(SessionInterface::class));
    }

    public function test_session_starts_under_a_configured_path(): void
    {
        foreach (['/folio', '/folio/login', '/folio/types/page'] as $path) {
            $session = new ArraySession();
            $captured = $this->run_($path, $session, ['/folio']);

            $this->assertTrue($session->isStarted(), $path);
            $this->assertSame($session, $captured->getAttribute(SessionInterface::class));
        }
    }

    public function test_a_visitor_with_the_session_cookie_resumes_it_on_any_path(): void
    {
        $session = new ArraySession();
        $captured = $this->run_('/hello', $session, ['/folio'], cookies: ['paths_test' => 'abc']);

        $this->assertTrue($session->isStarted(), 'a signed-in visitor keeps their session on public pages');
        $this->assertSame($session, $captured->getAttribute(SessionInterface::class));
        $this->assertTrue($captured->getAttribute(SessionMiddleware::RESUMED_BY_COOKIE));

        // Another cookie, or an empty one, is no session cookie.
        foreach ([['other' => 'abc'], ['paths_test' => '']] as $cookies) {
            $session = new ArraySession();
            $this->run_('/hello', $session, ['/folio'], cookies: $cookies);
            $this->assertFalse($session->isStarted());
        }

        // On a session path the session is the path's own.
        $session = new ArraySession();
        $captured = $this->run_('/folio', $session, ['/folio'], cookies: ['paths_test' => 'abc']);
        $this->assertNull($captured->getAttribute(SessionMiddleware::RESUMED_BY_COOKIE));
    }

    public function test_a_request_marked_without_session_gets_none(): void
    {
        $session = new ArraySession();
        $captured = $this->run_('/hello', $session, null, withoutSession: true);

        $this->assertFalse($session->isStarted());
        $this->assertNull($captured->getAttribute(SessionInterface::class));
    }

    public function test_prefix_match_is_segment_wise(): void
    {
        $session = new ArraySession();
        $this->run_('/folioxyz', $session, ['/folio']);

        $this->assertFalse($session->isStarted());
    }

    public function test_without_paths_the_session_starts_everywhere(): void
    {
        $session = new ArraySession();
        $this->run_('/hello', $session, null);

        $this->assertTrue($session->isStarted());
    }

    #[RunInSeparateProcess]
    public function test_boot_does_not_start_a_session_when_paths_are_set(): void
    {
        $dir = $this->app("'paths' => ['/folio']");
        $app = Application::create($dir);
        $app->boot();
        $response = $app->handle((new Psr17Factory())->createServerRequest('GET', '/hello'));

        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame([], $response->getHeader('Set-Cookie'));
    }

    #[RunInSeparateProcess]
    public function test_a_public_request_with_the_session_cookie_resumes_that_session(): void
    {
        $dir = $this->app("'paths' => ['/folio']");
        $app = Application::create($dir);
        $app->boot();
        $_COOKIE['paths_test'] = 'resumedsession0123456789';
        $app->handle((new Psr17Factory())->createServerRequest('GET', '/hello')->withCookieParams($_COOKIE));

        $this->assertSame('resumedsession0123456789', session_id(), 'the visitor\'s own session');
        $this->assertTrue($app->container()->get(SessionInterface::class)->isStarted());
    }

    #[RunInSeparateProcess]
    public function test_without_paths_every_request_starts_the_session_never_the_boot(): void
    {
        $dir = $this->app('');
        $app = Application::create($dir);
        $app->boot();
        $this->assertSame(PHP_SESSION_NONE, session_status(), 'since 0.105 the boot starts none: its id comes from the request');

        $response = $app->handle((new Psr17Factory())->createServerRequest('GET', '/anything'));
        $this->assertStringStartsWith('paths_test=', $response->getHeaderLine('Set-Cookie'), 'the request started it and sets its cookie');
        $this->assertTrue($app->container()->get(SessionInterface::class)->isStarted());
    }

    /** @param list<string>|null $paths */
    /** @param array<string, string> $cookies */
    private function run_(string $path, SessionInterface $session, ?array $paths, bool $withoutSession = false, array $cookies = []): ServerRequestInterface
    {
        $handler = new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $captured = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured = $request;

                return new Response(200);
            }
        };
        $request = (new Psr17Factory())->createServerRequest('GET', $path)->withCookieParams($cookies);
        if ($withoutSession) {
            $request = $request->withAttribute(SessionMiddleware::WITHOUT_SESSION, true);
        }
        (new SessionMiddleware($session, $paths, 'paths_test'))->process($request, $handler);

        return $handler->captured ?? throw new \RuntimeException('handler not reached');
    }

    private function app(string $extraSession): string
    {
        $dir = sys_get_temp_dir() . '/sesspaths_' . bin2hex(random_bytes(4));
        mkdir($dir . '/config', 0777, true);
        file_put_contents($dir . '/config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'k'];\n");
        file_put_contents($dir . '/config/auth.php', "<?php\nreturn ["
            . "'default_guard' => 'session',"
            . "'guards' => ['session' => ['class' => \\Preflow\\Auth\\SessionGuard::class, 'provider' => 'config']],"
            . "'providers' => ['config' => ['class' => \\Preflow\\Auth\\ConfigUserProvider::class, 'users' => []]],"
            . "'password_hasher' => \\Preflow\\Auth\\NativePasswordHasher::class,"
            . "'session' => ['cookie' => 'paths_test', {$extraSession}],"
            . "];\n");

        return $dir;
    }
}
