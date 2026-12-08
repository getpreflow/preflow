<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration;

require_once __DIR__ . '/Fixtures/RecordingTenantMiddleware.php';
require_once __DIR__ . '/Fixtures/ScopeProbe.php';
require_once __DIR__ . '/Fixtures/TenantFacet.php';
require_once __DIR__ . '/Fixtures/TenantFacetMiddleware.php';
require_once __DIR__ . '/Fixtures/FacetProbe.php';

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Tests\Integration\Fixtures\RecordingTenantMiddleware;
use Preflow\Core\Tests\Integration\Fixtures\FacetProbe;
use Preflow\Core\Tests\Integration\Fixtures\ScopeProbe;
use Preflow\Core\Tests\Integration\Fixtures\TenantFacetMiddleware;
use Preflow\Htmx\ComponentToken;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;

/**
 * Path scopes (config/scopes.php) through the whole app: the scope's middleware wraps the pages
 * under its prefix and the component calls under it, which reach the endpoint without the prefix;
 * a component call under any other prefix is not found; no scopes file changes nothing.
 */
final class PathScopesIntegrationTest extends TestCase
{
    use ChecksFrameBalance;

    private const KEY = 'path-scopes-test-key-0123456789abcdef';

    private string $dir;

    protected function setUp(): void
    {
        RecordingTenantMiddleware::$log = [];
        RecordingTenantMiddleware::$seen = [];
        ScopeProbe::$rendered = null;
        ScopeProbe::$endpointPath = null;
        FacetProbe::$seen = [];
        $this->dir = sys_get_temp_dir() . '/path_scopes_' . bin2hex(random_bytes(4));
        $this->write('config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'" . self::KEY . "'];\n");
        // Sessions (and with them session-bound CSRF tokens) only under /admin: posts here pass on their origin.
        $this->write('config/auth.php', "<?php\nreturn ['session' => ['cookie' => 'scope_test', 'secure' => false, 'paths' => ['/admin']]];\n");
        $this->write('app/pages/index.twig', '<html><head></head><body>home</body></html>');
        $this->write('app/pages/t/[tenant]/board.twig', '<html><head></head><body>board {{ component("' . addslashes(ScopeProbe::class) . '") }}</body></html>');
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
    public function test_scope_middleware_wraps_pages_under_the_prefix(): void
    {
        $this->scopes();

        $response = $this->get('/t/acme/board');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('board', (string) $response->getBody());
        $this->assertSame([['tenant' => 'acme', 'scopePrefix' => '/t/acme', 'localePrefix' => '', 'locale' => 'en', 'path' => '/t/acme/board', 'label' => 'plain']], RecordingTenantMiddleware::$seen, 'the middleware ran once, with the attribute and the scope prefix');
        $this->assertSame('/t/acme', ScopeProbe::$rendered['scopePrefix'] ?? null, 'inside the page');

        RecordingTenantMiddleware::$seen = [];
        $this->assertSame(200, $this->get('/')->getStatusCode());
        $this->assertSame([], RecordingTenantMiddleware::$seen, 'a page outside the scope does not pass its middleware');
    }

    #[RunInSeparateProcess]
    public function test_scope_middleware_wraps_component_calls(): void
    {
        $this->scopes();

        $response = $this->action('/t/acme/--component/action');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('Count: 2', (string) $response->getBody());
        $this->assertSame(['middleware', 'authorize', 'action'], RecordingTenantMiddleware::$log, 'the scope\'s middleware ran before the action');
        $this->assertSame('acme', RecordingTenantMiddleware::$seen[0]['tenant']);
        $this->assertSame('/t/acme', RecordingTenantMiddleware::$seen[0]['scopePrefix']);
        $this->assertSame('/t/acme/--component/action', RecordingTenantMiddleware::$seen[0]['path'], 'the middleware sees the path as sent');
        $this->assertSame('/--component/action', ScopeProbe::$endpointPath, 'the endpoint sees its own path');
        $this->assertSame('/t/acme', ScopeProbe::$rendered['scopePrefix'] ?? null, 'the re-render keeps the scope prefix');
    }

    #[RunInSeparateProcess]
    public function test_scope_middleware_can_refuse_a_component_call(): void
    {
        $this->scopes();

        $response = $this->action('/t/nope/--component/action');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['middleware'], RecordingTenantMiddleware::$log, 'the action did not run');
        $this->assertNull(ScopeProbe::$endpointPath);
    }

    #[RunInSeparateProcess]
    public function test_component_call_under_an_unknown_prefix_is_not_found(): void
    {
        $this->scopes();

        foreach (['/x/acme/--component/action', '/t/acme/board/--component/action'] as $path) {
            $this->assertSame(404, $this->action($path)->getStatusCode(), $path);
        }
        $this->assertSame([], RecordingTenantMiddleware::$log, 'neither the middleware nor the action ran');
    }

    #[RunInSeparateProcess]
    public function test_component_call_under_a_scope_prefix_without_scopes_is_not_found(): void
    {
        $this->assertSame(404, $this->action('/t/acme/--component/action')->getStatusCode());
        $this->assertSame([], RecordingTenantMiddleware::$log);
        $this->assertNull(ScopeProbe::$endpointPath, 'never the bare endpoint');
    }

    #[RunInSeparateProcess]
    public function test_scope_matches_after_the_locale_is_stripped(): void
    {
        $this->write('config/i18n.php', "<?php\nreturn ['default'=>'en','available'=>['en','de'],'fallback'=>'en','url_strategy'=>'prefix'];\n");
        $this->scopes();

        $response = $this->get('/de/t/acme/board');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([['tenant' => 'acme', 'scopePrefix' => '/t/acme', 'localePrefix' => '/de', 'locale' => 'de', 'path' => '/t/acme/board', 'label' => 'plain']], RecordingTenantMiddleware::$seen);
        $this->assertSame(['scopePrefix' => '/t/acme', 'localePrefix' => '/de', 'locale' => 'de'], ScopeProbe::$rendered);

        RecordingTenantMiddleware::$log = [];
        $call = $this->action('/de/t/acme/--component/action');
        $this->assertSame(200, $call->getStatusCode(), (string) $call->getBody());
        $this->assertSame(['middleware', 'authorize', 'action'], RecordingTenantMiddleware::$log);
        $this->assertSame('/--component/action', ScopeProbe::$endpointPath);
        $this->assertSame(['scopePrefix' => '/t/acme', 'localePrefix' => '/de', 'locale' => 'de'], ScopeProbe::$rendered);
    }

    #[RunInSeparateProcess]
    public function test_scope_middleware_takes_arguments(): void
    {
        $this->write('config/scopes.php', "<?php\nreturn ['/t/{tenant}' => [new \\Preflow\\Routing\\MiddlewareWith(" . var_export(RecordingTenantMiddleware::class, true) . ", label: 'strict')]];\n");

        $this->assertSame(200, $this->get('/t/acme/board')->getStatusCode());
        $this->assertSame('strict', RecordingTenantMiddleware::$seen[0]['label'] ?? null);
    }

    #[RunInSeparateProcess]
    public function test_a_bad_scopes_file_is_refused_at_boot(): void
    {
        $this->write('config/scopes.php', "<?php\nreturn ['/t/{tenant}/' => []];\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("config/scopes.php: The scope pattern '/t/{tenant}/'");

        $this->app();
    }

    #[RunInSeparateProcess]
    public function test_no_scopes_file_changes_nothing(): void
    {
        $page = $this->get('/t/acme/board');
        $this->assertSame(200, $page->getStatusCode());
        $this->assertSame('', ScopeProbe::$rendered['scopePrefix'] ?? null);

        $call = $this->action('/--component/action');
        $this->assertSame(200, $call->getStatusCode(), (string) $call->getBody());
        $this->assertStringContainsString('Count: 2', (string) $call->getBody());
        $this->assertSame('/--component/action', ScopeProbe::$endpointPath);
        $this->assertSame(['authorize', 'action'], RecordingTenantMiddleware::$log);
        $this->assertSame(404, $this->get('/nowhere')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_component_urls_carry_locale_then_scope_prefix(): void
    {
        $this->write('config/i18n.php', "<?php\nreturn ['default'=>'en','available'=>['en','de'],'fallback'=>'en','url_strategy'=>'prefix'];\n");
        $this->scopes();

        $body = (string) $this->get('/de/t/acme/board')->getBody();

        $this->assertMatchesRegularExpression('#hx-post="/de/t/acme/--component/#', $body);
    }

    #[RunInSeparateProcess]
    public function test_component_urls_without_scope_are_unchanged(): void
    {
        $this->write('config/i18n.php', "<?php\nreturn ['default'=>'en','available'=>['en','de'],'fallback'=>'en','url_strategy'=>'prefix'];\n");
        $this->scopes();
        $this->write('app/pages/x.twig', '<html><head></head><body>x {{ component("' . addslashes(ScopeProbe::class) . '") }}</body></html>');

        $body = (string) $this->get('/de/x')->getBody();

        $this->assertMatchesRegularExpression('#hx-post="/de/--component/#', $body);
    }

    #[RunInSeparateProcess]
    public function test_a_facet_set_by_scope_middleware_reaches_a_component_on_the_page(): void
    {
        $this->facetScope();
        $this->write('app/pages/t/[tenant]/facet.twig', '<html><head></head><body>{{ component("' . addslashes(FacetProbe::class) . '") }}</body></html>');

        $response = $this->get('/t/acme/facet');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('acme', FacetProbe::$seen['mount'] ?? null, 'mount() reads the facet the scope middleware added');
    }

    #[RunInSeparateProcess]
    public function test_a_facet_set_by_scope_middleware_reaches_the_component_action(): void
    {
        $this->facetScope();
        $token = (new ComponentToken(self::KEY))->encode(FacetProbe::class, [], 'touch');

        $response = $this->app()->handle((new Psr17Factory())->createServerRequest('POST', '/t/acme/--component/touch')
            ->withParsedBody(['token' => $token])
            ->withHeader('HX-Request', 'true')
            ->withHeader('Sec-Fetch-Site', 'same-origin'));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('acme', FacetProbe::$seen['action'] ?? null, 'the action reads the facet');
        $this->assertSame('acme', FacetProbe::$seen['mount'] ?? null, 'and so does the re-render');
    }

    private function facetScope(): void
    {
        $this->write('config/scopes.php', "<?php\nreturn ['/t/{tenant}' => [" . var_export(TenantFacetMiddleware::class, true) . "]];\n");
    }

    private function scopes(): void
    {
        $this->write('config/scopes.php', "<?php\nreturn ['/t/{tenant}' => [" . var_export(RecordingTenantMiddleware::class, true) . "]];\n");
    }

    private function app(): Application
    {
        $app = Application::create($this->dir);
        $app->boot();

        return $app;
    }

    private function get(string $path): ResponseInterface
    {
        return $this->app()->handle((new Psr17Factory())->createServerRequest('GET', $path));
    }

    private function action(string $path): ResponseInterface
    {
        $token = (new ComponentToken(self::KEY))->encode(ScopeProbe::class, ['count' => 1], 'bump');

        return $this->app()->handle((new Psr17Factory())->createServerRequest('POST', $path)
            ->withParsedBody(['token' => $token])
            ->withHeader('HX-Request', 'true')
            ->withHeader('Sec-Fetch-Site', 'same-origin'));
    }

    private function write(string $rel, string $content): void
    {
        @mkdir(dirname($this->dir . '/' . $rel), 0777, true);
        file_put_contents($this->dir . '/' . $rel, $content);
    }
}
