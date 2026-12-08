<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Extension;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Routing\Route;
use Preflow\Core\Routing\RouteMode;
use Preflow\Folio\Extension\ExtensionException;
use Preflow\Folio\Http\FolioPermissionMiddleware;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Preflow\Testing\ChecksFrameBalance;

/**
 * A full app with auth and preflow/roles and the Members fixture extension
 * (Fixtures/extensions/app/Members, copied to app/Folio/Members): its Approvals
 * screen lists pending members and approves one by POST.
 */
final class ScreenTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

    use ChecksFrameBalance;

    use PublishingScaffold;

    private const FIXTURES = __DIR__ . '/../Fixtures/extensions/app';

    private ?Application $session = null;
    private string $token = '';
    private \Closure $autoload;

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'config']],
            'providers' => ['config' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => [
                ['email' => 'admin@site.test', 'password_hash' => $hash, 'roles' => ['admin']],
                ['email' => 'editor@site.test', 'password_hash' => $hash, 'roles' => ['editor']],
            ]]],
            'session' => ['cookie' => 'folio_screen_test', 'path' => '/', 'secure' => false],
        ], true) . ";\n");
        $this->write('config/roles.php', "<?php\nreturn " . var_export(['staff' => [
            'admin' => ['*'],
            'editor' => ['folio.dashboard', 'post.view'],
        ]], true) . ";\n");
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\Roles\\RolesServiceProvider::class];\n");

        $root = $this->dir . '/app/Folio/';
        $this->autoload = static function (string $class) use ($root): void {
            if (str_starts_with($class, 'App\\Folio\\')) {
                $file = $root . str_replace('\\', '/', substr($class, strlen('App\\Folio\\'))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        };
        spl_autoload_register($this->autoload);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        $this->removeScaffold();
    }

    #[RunInSeparateProcess]
    public function test_screen_renders_in_admin_layout_with_nav_item(): void
    {
        $this->members();
        $this->as('admin');

        $res = $this->send('GET', '/folio/approvals');
        $body = (string) $res->getBody();

        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('class="folio-shell"', $body);
        $this->assertMatchesRegularExpression('#<h1>\s*Approvals\s*</h1>#', $body);
        $this->assertStringContainsString('action="/folio/approvals/m1/approve"', $body);
        $this->assertStringContainsString('name="_csrf_token" value="' . $this->token . '"', $body);
        // The sidebar item, under Settings (after the extension's settings form), active on its screen.
        $this->assertMatchesRegularExpression('#<span class="folio-nav-label">Settings</span>.*?</summary>\s*<div class="folio-nav-items">\s*<a href="/folio/members_settings">.*?</a>\s*<a href="/folio/approvals" class="active" aria-current="page">#s', $body);
        $this->assertStringContainsString('#ui-file"></use></svg><span>Approvals</span>', $body);

        $dashboard = (string) $this->send('GET', '/folio')->getBody();
        $this->assertStringContainsString('<a href="/folio/approvals">', $dashboard);
    }

    #[RunInSeparateProcess]
    public function test_dashboard_renders_with_extension_model(): void
    {
        $this->members(); // enables the "member" model
        $this->as('admin');

        $res = $this->send('GET', '/folio');

        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('href="/folio/member"', (string) $res->getBody());
    }

    #[RunInSeparateProcess]
    public function test_screen_post_requires_csrf(): void
    {
        $this->members();
        $this->as('admin');

        $without = $this->cookieJar()->send($this->session, (new Psr17Factory())->createServerRequest('POST', '/folio/approvals/m1/approve')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([]));
        $this->assertSame(403, $without->getStatusCode());

        $with = $this->send('POST', '/folio/approvals/m1/approve');
        $this->assertSame(302, $with->getStatusCode());
        $this->assertSame('/folio/approvals?approved=m1', $with->getHeaderLine('Location'));
    }

    #[RunInSeparateProcess]
    public function test_screen_without_permission_is_403_and_hidden_from_nav(): void
    {
        $this->members();
        $this->as('editor');

        $res = $this->send('GET', '/folio/approvals');
        $this->assertSame(403, $res->getStatusCode());
        $this->assertStringContainsString('have access to this', (string) $res->getBody());
        $this->assertSame(403, $this->send('POST', '/folio/approvals/m1/approve')->getStatusCode());

        $list = $this->send('GET', '/folio'); // editor has folio.dashboard
        $this->assertSame(200, $list->getStatusCode());
        $this->assertStringNotContainsString('href="/folio/approvals"', (string) $list->getBody());
    }

    #[RunInSeparateProcess]
    public function test_disabled_screen_part_is_404_and_not_in_nav(): void
    {
        $this->members(['screen:approvals']);
        $this->as('admin');

        $this->assertSame(404, $this->send('GET', '/folio/approvals')->getStatusCode());
        $this->assertNotSame(302, $this->send('POST', '/folio/approvals/m1/approve')->getStatusCode());
        $this->assertStringNotContainsString('href="/folio/approvals"', (string) $this->send('GET', '/folio')->getBody());
    }

    #[RunInSeparateProcess]
    public function test_screen_outside_the_sidebar_answers_at_its_path_with_its_permission(): void
    {
        $this->hidden();
        $this->as('admin');

        $page = $this->send('GET', '/folio/hidden');
        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringContainsString('hidden screen', (string) $page->getBody());
        $this->assertSame(302, $this->send('POST', '/folio/hidden/go')->getStatusCode());
        $this->assertStringNotContainsString('href="/folio/hidden"', (string) $this->send('GET', '/folio')->getBody());
        $this->assertFalse($this->session->container()->get(\Preflow\Folio\Extension\Screen\ScreenRegistry::class)->get('App\\Folio\\Hidden\\Screens\\Page')['nav']);

        $this->as('editor');
        $this->assertSame(403, $this->send('GET', '/folio/hidden')->getStatusCode());
        $this->assertSame(403, $this->send('POST', '/folio/hidden/go')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_screen_path_colliding_with_type_throws(): void
    {
        $this->clash('post');

        $this->expectException(ExtensionException::class);
        $this->expectExceptionMessage('"post"');
        $this->app();
    }

    /** @return iterable<string, array{string}> */
    public static function reservedPaths(): iterable
    {
        foreach (['login', 'logout', 'assets/library', 'extensions', 'blocks', 'media'] as $path) {
            yield $path => [$path];
        }
    }

    #[RunInSeparateProcess]
    #[DataProvider('reservedPaths')]
    public function test_screen_path_colliding_with_reserved_throws(string $path): void
    {
        $this->clash($path);

        $this->expectException(ExtensionException::class);
        $this->expectExceptionMessage('reserved');
        $this->app();
    }

    #[RunInSeparateProcess]
    public function test_screen_permission_with_placeholder_throws(): void
    {
        $this->clash('reports', '{type}.view');

        $this->expectException(ExtensionException::class);
        $this->expectExceptionMessage('"{type}.view"');
        $this->app();
    }

    #[RunInSeparateProcess]
    public function test_screen_permission_checked_directly(): void
    {
        $this->clash('reports', 'reports.view');
        $this->as('editor'); // has post.view and folio.dashboard, not reports.view

        $this->assertSame(403, $this->send('GET', '/folio/reports')->getStatusCode());
        $byType = $this->send('GET', '/folio/reports/post'); // a "type" parameter naming a type the editor may view
        $this->assertSame(403, $byType->getStatusCode());
        $this->assertStringNotContainsString('clash by type', (string) $byType->getBody());
    }

    #[RunInSeparateProcess]
    public function test_unmapped_non_folio_handler_still_403(): void
    {
        $this->members(); // a screen is enabled; other handlers stay closed

        $middleware = $this->app()->container()->get(FolioPermissionMiddleware::class);
        $next = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        foreach (['App\\Controllers\\Report@index', 'App\\Folio\\Members\\Support\\Helper@index'] as $handler) {
            $request = (new Psr17Factory())->createServerRequest('GET', '/folio/report')
                ->withHeader('HX-Request', 'true')
                ->withAttribute(Route::class, new Route(RouteMode::Action, $handler));
            $this->assertSame(403, $middleware->process($request, $next)->getStatusCode(), $handler);
        }
    }

    /** @param list<string> $disabled part ids */
    private function members(array $disabled = []): void
    {
        $this->copy(self::FIXTURES . '/Members', $this->dir . '/app/Folio/Members');
        $this->write('config/folio/extensions.json', (string) json_encode(['enabled' => ['members' => ['disabled_parts' => $disabled]]]));
    }

    #[RunInSeparateProcess]
    public function test_screen_prints_its_declared_assets_in_the_head(): void
    {
        $this->assetsx(['page.css', '@folio/htmx.js'], ['page.js', 'page.css', 'mod.mjs']);
        $this->as('admin');

        $body = (string) $this->send('GET', '/folio/assetsx')->getBody();
        $head = substr($body, 0, (int) strpos($body, '</head>'));

        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/folio/_assets/x/assetsx/page\.css\?v=[0-9a-f]{12}">#', $head);
        $this->assertSame(1, substr_count($head, '/folio/_assets/x/assetsx/page.css'));
        $this->assertMatchesRegularExpression('#<script src="/folio/_assets/x/assetsx/page\.js\?v=[0-9a-f]{12}" defer nonce="[^"]+"></script>#', $head);
        $this->assertMatchesRegularExpression('#<script src="/folio/_assets/htmx\.js\?v=[0-9a-f]{12}" defer nonce="[^"]+"></script>#', $head);
        $this->assertMatchesRegularExpression('#<script type="module" src="/folio/_assets/x/assetsx/mod\.mjs\?v=[0-9a-f]{12}" nonce="[^"]+"></script>#', $head);
        $this->assertSame(1, substr_count($head, 'name="htmx-config"'));
        $this->assertStringContainsString('<meta name="folio-extension-assets" content="/folio/_assets/x/assetsx/">', $head);
        // attribute entries first
        $this->assertLessThan(strpos($head, 'page.js'), strpos($head, 'htmx.js'));
    }

    #[RunInSeparateProcess]
    public function test_view_data_cannot_replace_folios_page_assets_or_base(): void
    {
        $this->assetsx(['page.css'], []);
        $this->write('app/Folio/Assetsx/templates/page.twig', "{% extends '@folio/admin/_layout.twig' %}{% block content %}assetsx{% endblock %}");
        $this->write('app/Folio/Assetsx/Screens/Page.php', str_replace(
            "ScreenView('@assetsx/page.twig', [],",
            "ScreenView('@assetsx/page.twig', ['page_assets' => null, 'extension_assets_base' => '/evil/'],",
            (string) file_get_contents($this->dir . '/app/Folio/Assetsx/Screens/Page.php'),
        ));
        $this->as('admin');

        $body = (string) $this->send('GET', '/folio/assetsx')->getBody();

        $this->assertStringContainsString('/folio/_assets/x/assetsx/page.css', $body);
        $this->assertStringContainsString('content="/folio/_assets/x/assetsx/"', $body);
        $this->assertStringNotContainsString('/evil/', $body);
    }

    #[RunInSeparateProcess]
    public function test_screen_without_htmx_has_no_htmx_meta(): void
    {
        $this->assetsx(['page.css'], []);
        $this->as('admin');

        $body = (string) $this->send('GET', '/folio/assetsx')->getBody();

        $this->assertStringNotContainsString('htmx-config', $body);
        $this->assertStringContainsString('folio-extension-assets', $body);
    }

    #[RunInSeparateProcess]
    public function test_folio_page_without_screen_assets_keeps_its_head(): void
    {
        $this->members();
        $this->as('admin');

        // A Folio page that loads nothing of its own (the dashboard loads htmx since 0.76).
        $head = substr($b = (string) $this->send('GET', '/folio/extensions')->getBody(), 0, (int) strpos($b, '</head>'));

        $this->assertStringNotContainsString('folio-extension-assets', $head);
        $this->assertStringNotContainsString('type="module"', $head);
        $this->assertSame(1, preg_match_all('#<script[^>]*\bnonce=#', $head), 'only the theme script carries a nonce');
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/folio/_assets/admin\.css\?v=[0-9a-f]{12}">\s*<script src="/folio/_assets/admin\.js\?v=[0-9a-f]{12}" defer></script>\s*<script src="/folio/_assets/command\.js\?v=[0-9a-f]{12}" defer></script>\s*</head>#', $body = $head . '</head>');
    }

    #[RunInSeparateProcess]
    public function test_screen_naming_a_deleted_asset_fails_naming_the_screen(): void
    {
        $this->assetsx(['gone.css'], []);
        $this->as('admin');

        $res = $this->send('GET', '/folio/assetsx');

        $this->assertSame(500, $res->getStatusCode());
        $this->assertStringContainsString('lists asset', html_entity_decode((string) $res->getBody()));
        $this->assertStringContainsString('gone.css', (string) $res->getBody());
        $this->assertStringContainsString('Assetsx', (string) $res->getBody());
    }

    #[RunInSeparateProcess]
    public function test_screen_assets_must_be_non_empty_strings_at_boot(): void
    {
        $this->assetsx([''], []);

        $this->expectException(ExtensionException::class);
        $this->expectExceptionMessage('assets must be non-empty strings');

        $this->app();
    }

    /**
     * An enabled extension "assetsx" with a screen listing $attr assets, rendering a view listing $view,
     * and an assets/ folder with page.css, page.js and mod.mjs.
     *
     * @param list<string> $attr
     * @param list<string> $view
     */
    private function assetsx(array $attr, array $view): void
    {
        $this->write('app/Folio/Assetsx/Extension.php', <<<'PHP'
            <?php
            namespace App\Folio\Assetsx;
            #[\Preflow\Folio\Extension\Attributes\FolioExtension(name: 'assetsx', label: 'Assetsx')]
            final class Extension extends \Preflow\Folio\Extension\Extension {}
            PHP);
        $a = var_export($attr, true);
        $v = var_export($view, true);
        $this->write('app/Folio/Assetsx/Screens/Page.php', <<<PHP
            <?php
            namespace App\\Folio\\Assetsx\\Screens;
            #[\\Preflow\\Folio\\Extension\\Attributes\\FolioScreen('assetsx', 'Assetsx', permission: 'assetsx.view', assets: {$a})]
            final class Page
            {
                #[\\Preflow\\Routing\\Attributes\\Get('/')]
                public function index(): \\Preflow\\Folio\\Extension\\Screen\\ScreenView
                {
                    return new \\Preflow\\Folio\\Extension\\Screen\\ScreenView('@assetsx/page.twig', [], {$v});
                }
            }
            PHP);
        $this->write('app/Folio/Assetsx/templates/page.twig', "{% extends '@folio/admin/_layout.twig' %}{% block content %}assetsx{% endblock %}");
        $this->write('app/Folio/Assetsx/assets/page.css', '.assetsx {}');
        $this->write('app/Folio/Assetsx/assets/page.js', 'window.assetsx = 1;');
        $this->write('app/Folio/Assetsx/assets/mod.mjs', 'export {};');
        $this->write('config/folio/extensions.json', (string) json_encode(['enabled' => ['assetsx' => new \stdClass()]]));
    }

    /** An enabled extension "hidden" with one screen outside the sidebar (nav: false): GET / and POST /go. */
    private function hidden(): void
    {
        $this->write('app/Folio/Hidden/Extension.php', <<<'PHP'
            <?php
            namespace App\Folio\Hidden;
            #[\Preflow\Folio\Extension\Attributes\FolioExtension(name: 'hidden', label: 'Hidden')]
            final class Extension extends \Preflow\Folio\Extension\Extension {}
            PHP);
        $this->write('app/Folio/Hidden/Screens/Page.php', <<<'PHP'
            <?php
            namespace App\Folio\Hidden\Screens;
            #[\Preflow\Folio\Extension\Attributes\FolioScreen('hidden', 'Hidden', permission: 'hidden.view', nav: false)]
            final class Page
            {
                #[\Preflow\Routing\Attributes\Get('/')]
                public function index(): string { return 'hidden screen'; }

                #[\Preflow\Routing\Attributes\Post('/go')]
                public function go(): \Psr\Http\Message\ResponseInterface { return new \Nyholm\Psr7\Response(302, ['Location' => '/folio/hidden']); }
            }
            PHP);
        $this->write('config/folio/extensions.json', '{"enabled": {"hidden": {"disabled_parts": []}}}');
    }

    /** An enabled extension "clash" whose one screen has this path and permission (GET / and GET /{type}). */
    private function clash(string $path, string $permission = 'clash.view'): void
    {
        $this->write('app/Folio/Clash/Extension.php', <<<'PHP'
            <?php
            namespace App\Folio\Clash;
            #[\Preflow\Folio\Extension\Attributes\FolioExtension(name: 'clash', label: 'Clash')]
            final class Extension extends \Preflow\Folio\Extension\Extension {}
            PHP);
        $this->write('app/Folio/Clash/Screens/Clash.php', <<<PHP
            <?php
            namespace App\\Folio\\Clash\\Screens;
            #[\\Preflow\\Folio\\Extension\\Attributes\\FolioScreen('{$path}', 'Clash', permission: '{$permission}')]
            final class Clash
            {
                #[\\Preflow\\Routing\\Attributes\\Get('/')]
                public function index(): string { return 'clash'; }

                #[\\Preflow\\Routing\\Attributes\\Get('/{type}')]
                public function byType(): string { return 'clash by type'; }
            }
            PHP);
        $this->write('config/folio/extensions.json', '{"enabled": {"clash": {"disabled_parts": []}}}');
    }

    /** Boot once; the login session lives in-process. */
    private function app(): Application
    {
        $app = Application::create($this->dir);
        $app->boot();

        return $app;
    }

    private function as(string $role): void
    {
        $this->session = $this->app();
        $this->cookieJar()->clear(); // a new app: a new browser
        $f = new Psr17Factory();
        $page = (string) $this->cookieJar()->send($this->session, $f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
        $this->token = $m[1] ?? '';
        $login = $this->cookieJar()->send($this->session, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $this->token, 'email' => "{$role}@site.test", 'password' => 'secret',
        ]));
        $this->assertSame(302, $login->getStatusCode());
    }

    private function send(string $method, string $uri): ResponseInterface
    {
        $req = (new Psr17Factory())->createServerRequest($method, $uri);
        if ($method !== 'GET') {
            // As a browser posts a form of the site: same origin (the jar brings the session cookie).
            $req = $req->withHeader('Sec-Fetch-Site', 'same-origin');
        }
        if ($method === 'POST') {
            $req = $req->withParsedBody(['_csrf_token' => $this->token]);
        }

        return $this->cookieJar()->send($this->session, $req);
    }

    private function copy(string $from, string $to): void
    {
        $rii = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS));
        foreach ($rii as $f) {
            $this->write(substr($to, strlen($this->dir) + 1) . substr($f->getPathname(), strlen($from)), (string) file_get_contents($f->getPathname()));
        }
    }
}
