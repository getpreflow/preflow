<?php

declare(strict_types=1);

namespace Preflow\View\Tests\Seo;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;

/**
 * A page with a session keeps its cards and JSON-LD: the session's cache headers are added after
 * the whole pipeline, where the response has none of its own, so SEO never takes them for the
 * page's own (as with PHP's native headers before 0.105).
 */
final class SeoSessionPageTest extends TestCase
{
    use ChecksFrameBalance;

    private const string NO_CACHE = 'no-store, no-cache, must-revalidate';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/seo_session_' . bin2hex(random_bytes(4));
        @mkdir($this->dir . '/config', 0777, true);
        @mkdir($this->dir . '/app/pages', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name'=>'Game Club','debug'=>0,'engine'=>'twig','key'=>'seo-session-test-key-0123456789ab','url'=>'https://site.test'];\n");
        file_put_contents($this->dir . '/config/seo.php', "<?php\nreturn ['enabled' => true, 'name' => 'Game Club'];\n");
        // A session on every path (no session.paths): every page starts one.
        file_put_contents($this->dir . '/config/auth.php', "<?php\nreturn " . var_export([
            'session' => ['cookie' => 'club_session', 'secure' => false],
        ], true) . ";\n");
        file_put_contents($this->dir . '/app/pages/plain.twig', '<html><head><title>Plain</title></head><body><main><p>No seo() call.</p></main></body></html>');
        file_put_contents(
            $this->dir . '/app/pages/own.twig',
            '{% do response_header("Cache-Control", "private, max-age=60") %}<html><head><title>Own</title></head><body><main><p>Own cache policy.</p></main></body></html>',
        );
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    private function get(string $path): ResponseInterface
    {
        $app = Application::create($this->dir);
        $app->boot();

        return $app->handle((new Psr17Factory())->createServerRequest('GET', 'http://localhost' . $path));
    }

    #[RunInSeparateProcess]
    public function test_a_session_page_without_its_own_cache_control_keeps_its_cards(): void
    {
        $response = $this->get('/plain');
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $html);
        $this->assertStringStartsWith('club_session=', $response->getHeaderLine('Set-Cookie'));
        $this->assertStringContainsString('<meta property="og:title" content="Plain">', $html);
        $this->assertStringContainsString('<meta name="twitter:card"', $html);
        $this->assertStringContainsString('<script type="application/ld+json">', $html);
    }

    #[RunInSeparateProcess]
    public function test_the_final_response_still_carries_the_session_cache_headers(): void
    {
        $response = $this->get('/plain');

        $this->assertSame(self::NO_CACHE, $response->getHeaderLine('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeaderLine('Pragma'));
        $this->assertSame('Thu, 19 Nov 1981 08:52:00 GMT', $response->getHeaderLine('Expires'));
        // A personal response: no ETag, as before.
        $this->assertFalse($response->hasHeader('ETag'));

        // An error page gets them too, as PHP's native headers reached it.
        $missing = $this->get('/missing');
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame('no-cache', $missing->getHeaderLine('Pragma'));
        $this->assertSame('Thu, 19 Nov 1981 08:52:00 GMT', $missing->getHeaderLine('Expires'));
    }

    #[RunInSeparateProcess]
    public function test_the_page_s_own_cache_control_wins(): void
    {
        $response = $this->get('/own');
        $html = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $html);
        $this->assertSame('private, max-age=60', $response->getHeaderLine('Cache-Control'));
        // Only the names the response lacks are added.
        $this->assertSame('no-cache', $response->getHeaderLine('Pragma'));
        // Its own private policy still means no cards, as before.
        $this->assertStringNotContainsString('og:title', $html);
    }
}
