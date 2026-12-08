<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Testing\ChecksFrameBalance;

/**
 * The session through the whole app (0.105): its id comes from the request's cookie, its cookie
 * and cache headers go on the response, also on the error page of a request that failed after
 * the session started.
 */
final class RequestSessionTest extends TestCase
{
    use ChecksFrameBalance;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/request_session_' . bin2hex(random_bytes(4));
        $this->write('config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'request-session-test-key-0123456789ab','url'=>'https://example.com'];\n");
        $this->write('config/auth.php', "<?php\nreturn ['session' => ['cookie' => 'rs_test', 'lifetime' => 7200, 'path' => '/admin', 'secure' => true, 'paths' => ['/admin']]];\n");
        $this->write('app/pages/admin/board.twig', '<html><head></head><body>board</body></html>');
        $this->write('app/pages/admin/broken.twig', '<html><head></head><body>{{ no_such_function() }}</body></html>');
        $this->write('app/pages/news.twig', '<html><head></head><body>news</body></html>');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    #[RunInSeparateProcess]
    public function test_the_session_cookie_goes_on_the_response_and_resumes_the_session(): void
    {
        $app = $this->app();

        $page = $app->handle(new ServerRequest('GET', 'https://example.com/admin/board'));
        $this->assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        $cookie = $page->getHeader('Set-Cookie');
        $this->assertCount(1, $cookie);
        $this->assertSame(1, preg_match('/^rs_test=([^;]+); expires=[^;]+ GMT; Max-Age=7200; path=\/admin; secure; HttpOnly; SameSite=Lax$/', $cookie[0], $m), $cookie[0]);
        $id = urldecode($m[1]);
        $this->assertSame('Thu, 19 Nov 1981 08:52:00 GMT', $page->getHeaderLine('Expires'));
        $this->assertSame('no-cache', $page->getHeaderLine('Pragma'));
        $this->assertStringContainsString('no-store', $page->getHeaderLine('Cache-Control'));

        // The browser's next request brings the cookie: the same session, its cookie refreshed (lifetime).
        $next = $app->handle((new ServerRequest('GET', 'https://example.com/admin/board'))->withCookieParams(['rs_test' => $id]));
        $this->assertSame(200, $next->getStatusCode());
        $this->assertSame($id, $app->container()->get(\Preflow\Core\Http\Session\SessionInterface::class)->getId());
        $this->assertStringStartsWith('rs_test=' . $m[1] . '; expires=', $next->getHeaderLine('Set-Cookie'));

        // A public page without the cookie starts none: no session header at all.
        $news = $app->handle(new ServerRequest('GET', 'https://example.com/news'));
        $this->assertSame(200, $news->getStatusCode());
        $this->assertFalse($news->hasHeader('Set-Cookie'));
        $this->assertFalse($news->hasHeader('Pragma'));
        $this->assertFalse($news->hasHeader('Expires'));
        $this->assertSame([], headers_list(), 'PHP sent nothing itself');
    }

    #[RunInSeparateProcess]
    public function test_the_cookie_reaches_an_error_page(): void
    {
        $app = $this->app();

        $error = $app->handle(new ServerRequest('GET', 'https://example.com/admin/broken'));
        $this->assertSame(500, $error->getStatusCode());
        $id = $app->container()->get(\Preflow\Core\Http\Session\SessionInterface::class)->getId();
        $this->assertNotSame('', $id);
        $this->assertCount(1, $error->getHeader('Set-Cookie'), 'the new session\'s cookie, once');
        $this->assertStringStartsWith('rs_test=' . urlencode($id) . '; expires=', $error->getHeaderLine('Set-Cookie'));
    }

    private function app(): Application
    {
        $app = Application::create($this->dir);
        $app->setRunningInConsole(false);
        $app->boot();

        return $app;
    }

    private function write(string $rel, string $content): void
    {
        @mkdir(dirname($this->dir . '/' . $rel), 0777, true);
        file_put_contents($this->dir . '/' . $rel, $content);
    }
}
