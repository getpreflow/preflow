<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration;

require_once __DIR__ . '/Fixtures/RecordingTenantMiddleware.php';
require_once __DIR__ . '/Fixtures/ScopeProbe.php';

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Context\FrozenClock;
use Preflow\Core\Http\Csrf\StatelessCsrfToken;
use Preflow\Core\Http\Hypermedia\ActionCall;
use Preflow\Core\Tests\Integration\Fixtures\RecordingTenantMiddleware;
use Preflow\Core\Tests\Integration\Fixtures\ScopeProbe;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Component calls are checked for CSRF (0.104) through the whole app: the htmx driver writes the
 * request's token into every call (hx-headers), a call with it passes, one without it is refused
 * where a session lives, and a page from the page cache carries each hit's own token.
 */
final class ComponentCsrfIntegrationTest extends TestCase
{
    use ChecksFrameBalance;

    private const KEY = 'component-csrf-test-key-0123456789abc';

    private string $dir;

    protected function setUp(): void
    {
        RecordingTenantMiddleware::$log = [];
        ScopeProbe::$rendered = null;
        ScopeProbe::$endpointPath = null;
        $this->dir = sys_get_temp_dir() . '/component_csrf_' . bin2hex(random_bytes(4));
        $this->write('config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'" . self::KEY . "','url'=>'https://example.com'];\n");
        $probe = '{{ component("' . addslashes(ScopeProbe::class) . '") }}';
        $this->write('app/pages/board.twig', '<html><head></head><body>board ' . $probe . '</body></html>');
        $this->write('app/pages/admin/board.twig', '<html><head></head><body>admin ' . $probe . '</body></html>');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    /** A page with a session: its calls send the session's token, which passes; without it the call is refused. */
    #[RunInSeparateProcess]
    public function test_a_page_with_a_session_sends_its_token_with_every_component_call(): void
    {
        $this->write('config/auth.php', "<?php\nreturn ['session' => ['cookie' => 'csrf_test', 'secure' => false, 'paths' => ['/admin']]];\n");

        $app = $this->app();
        $page = $app->handle(new ServerRequest('GET', 'https://example.com/admin/board'));
        $this->assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        $sessionId = $app->container()->get(\Preflow\Core\Http\Session\SessionInterface::class)->getId();
        $this->assertNotSame('', $sessionId, 'the page started a session');
        $call = self::callOf((string) $page->getBody());
        $csrf = $call['headers'][ActionCall::CSRF_HEADER] ?? null;
        $this->assertIsString($csrf, 'the call sends the CSRF token');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $csrf, "the session's token, not the public one");

        // The same app (one PHP session per process), as the browser's next request with the cookie.
        $post = static fn (array $headers): ResponseInterface => $app->handle(
            (new ServerRequest('POST', 'https://example.com' . $call['url'], $headers + ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin']))
                ->withCookieParams(['csrf_test' => $sessionId])
                ->withParsedBody($call['vals']),
        );

        $refused = $post([]);
        $this->assertSame(403, $refused->getStatusCode(), 'a component post without the token is refused where a session lives');
        $this->assertSame([], RecordingTenantMiddleware::$log, 'the action did not run');

        $passed = $post([ActionCall::CSRF_HEADER => $csrf]);
        $this->assertSame(200, $passed->getStatusCode(), (string) $passed->getBody());
        $this->assertStringContainsString('Count: 1', (string) $passed->getBody());
        $answer = self::callOf((string) $passed->getBody());
        $this->assertSame($csrf, $answer['headers'][ActionCall::CSRF_HEADER] ?? null, "the answer's calls carry the token for the next call");
    }

    /**
     * A page from the page cache: the stored page holds the placeholder of the per-request value
     * `csrf`, so a hit carries the token of its own request (here the next day's, a new slot), and
     * that visitor's component post passes with it.
     */
    #[RunInSeparateProcess]
    public function test_cached_page_fills_a_fresh_component_csrf_token(): void
    {
        $this->write('config/page_cache.php', "<?php\nreturn ['enabled' => true, 'explain' => true];\n");
        $midnight = intdiv(time(), 86400) * 86400 + 86400;
        $before = new FrozenClock(new \DateTimeImmutable('@' . ($midnight - 60)));
        $after = new FrozenClock(new \DateTimeImmutable('@' . ($midnight + 60)));
        $issue = static fn (ClockInterface $clock): string => (new StatelessCsrfToken(self::KEY, static fn (): int => $clock->now()->getTimestamp()))->issue();

        $first = $this->app($before)->handle(new ServerRequest('GET', 'https://example.com/board'));
        $this->assertSame('miss', $first->getHeaderLine('X-Page-Cache'), (string) $first->getBody());
        $this->assertSame($issue($before), self::callOf((string) $first->getBody())['headers'][ActionCall::CSRF_HEADER] ?? null, "the first visitor's token");
        $stored = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . '/storage/cache/pages', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.page')) {
                $stored .= (string) file_get_contents($file->getPathname());
            }
        }
        $this->assertStringContainsString('<!--pc:v:csrf:', $stored, 'stored with the placeholder');
        $this->assertStringNotContainsString($issue($before), $stored, 'never with the first visitor\'s token');

        $second = $this->app($after)->handle(new ServerRequest('GET', 'https://example.com/board'));
        $this->assertSame('hit', $second->getHeaderLine('X-Page-Cache'));
        $call = self::callOf((string) $second->getBody());
        $this->assertNotSame($issue($before), $issue($after));
        $this->assertSame($issue($after), $call['headers'][ActionCall::CSRF_HEADER] ?? null, "the second visitor's own token");

        // That visitor's call, without an origin signal (the stateless token is the proof).
        $post = fn (array $headers): ResponseInterface => $this->app($after)->handle(
            (new ServerRequest('POST', 'https://example.com' . $call['url'], $headers + ['HX-Request' => 'true']))->withParsedBody($call['vals']),
        );
        $this->assertSame(403, $post([])->getStatusCode(), 'without a token and an origin signal: refused');
        $passed = $post([ActionCall::CSRF_HEADER => $call['headers'][ActionCall::CSRF_HEADER]]);
        $this->assertSame(200, $passed->getStatusCode(), (string) $passed->getBody());
        $this->assertStringContainsString('Count: 1', (string) $passed->getBody());
    }

    /**
     * Inside a Folio preview the render has no session, only the PreviewGrant's staff token: the
     * driver sends it with the call, and csrf_token() / csrf_field() print the very same one.
     */
    #[RunInSeparateProcess]
    public function test_csrf_token_in_a_preview_is_the_token_the_driver_prints(): void
    {
        $this->write('config/auth.php', "<?php\nreturn ['session' => ['cookie' => 'csrf_test', 'secure' => false, 'paths' => ['/admin']]];\n");
        $this->write('app/pages/probe.twig', '<html><head></head><body>[{{ csrf_token() }}]' . '{{ component("' . addslashes(ScopeProbe::class) . '") }}</body></html>');
        $staff = str_repeat('ab', 32);
        $app = $this->app();
        $engine = $app->container()->get(\Preflow\View\TemplateEngineInterface::class);
        $ctx = \Preflow\Testing\ContextFactory::forTest()->with(new \Preflow\Core\Context\Preview\PreviewGrant('v1.x.y.z', $staff));

        $html = \Preflow\Core\Context\Contexts::run($ctx, fn (): string => $engine->render('probe.twig'));

        $this->assertSame($staff, self::callOf($html)['headers'][ActionCall::CSRF_HEADER] ?? null, 'the driver prints the grant\'s token');
        $this->assertStringContainsString('[' . $staff . ']', $html, 'csrf_token() prints the same one');
    }

    /** A site that opts out lists '/--component/' in config/csrf.php: its calls pass without a token. */
    #[RunInSeparateProcess]
    public function test_a_site_may_exempt_component_calls(): void
    {
        $this->write('config/auth.php', "<?php\nreturn ['session' => ['cookie' => 'csrf_test', 'secure' => false]];\n");
        $this->write('config/csrf.php', "<?php\nreturn ['exempt' => ['/--component/']];\n");

        $app = $this->app();
        $page = $app->handle(new ServerRequest('GET', 'https://example.com/board'));
        $sessionId = $app->container()->get(\Preflow\Core\Http\Session\SessionInterface::class)->getId();
        $call = self::callOf((string) $page->getBody());

        $answer = $app->handle(
            (new ServerRequest('POST', 'https://example.com' . $call['url'], ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin']))
                ->withCookieParams(['csrf_test' => $sessionId])
                ->withParsedBody($call['vals']),
        );
        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
    }

    /**
     * The first call element of $html as htmx would send it: its URL, its hx-vals and its hx-headers.
     *
     * @return array{url: string, vals: array<string, mixed>, headers: array<string, string>}
     */
    private static function callOf(string $html): array
    {
        self::assertSame(1, preg_match('/<button ([^>]*)>/', $html, $button), $html);
        preg_match_all('/([a-z-]+)="([^"]*)"/', $button[1], $found, PREG_SET_ORDER);
        $attributes = [];
        foreach ($found as [, $name, $value]) {
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return [
            'url' => $attributes['hx-post'] ?? '',
            'vals' => (array) json_decode($attributes['hx-vals'] ?? '{}', true),
            'headers' => (array) json_decode($attributes['hx-headers'] ?? '{}', true),
        ];
    }

    private function app(?ClockInterface $clock = null): Application
    {
        $app = Application::create($this->dir);
        $app->setRunningInConsole(false);
        $app->boot();
        if ($clock !== null) {
            $app->container()->instance(ClockInterface::class, $clock);
        }

        return $app;
    }

    private function write(string $rel, string $content): void
    {
        @mkdir(dirname($this->dir . '/' . $rel), 0777, true);
        file_put_contents($this->dir . '/' . $rel, $content);
    }
}
