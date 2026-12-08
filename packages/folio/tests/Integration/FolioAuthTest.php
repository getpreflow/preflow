<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Integration;

use Preflow\Folio\Tests\Support\TempRoots;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Testing\ChecksFrameBalance;

final class FolioAuthTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

    use ChecksFrameBalance;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempRoots::path('folio_auth_');
        $this->scaffold();
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    private function app(): Application
    {
        $app = Application::create($this->dir);
        $app->boot();
        return $app;
    }

    #[RunInSeparateProcess]
    public function test_unauthenticated_admin_redirects_to_login(): void
    {
        $res = $this->cookieJar()->send($this->app(), (new Psr17Factory())->createServerRequest('GET', '/folio'));
        $this->assertSame(302, $res->getStatusCode());
        $this->assertSame('/folio/login', $res->getHeaderLine('Location'));
    }

    #[RunInSeparateProcess]
    public function test_login_page_is_public_and_has_csrf_field(): void
    {
        $res = $this->cookieJar()->send($this->app(), (new Psr17Factory())->createServerRequest('GET', '/folio/login'));
        $body = (string) $res->getBody();
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('name="_csrf_token"', $body);
        $this->assertStringContainsString('name="email"', $body);
    }

    #[RunInSeparateProcess]
    public function test_login_page_has_a_brand_scene_and_an_intact_form(): void
    {
        $body = (string) $this->cookieJar()->send($this->app(), (new Psr17Factory())->createServerRequest('GET', '/folio/login'))->getBody();

        $this->assertMatchesRegularExpression('#<aside class="folio-auth-art" aria-hidden="true">#', $body); // decorative only
        $this->assertStringContainsString('class="folio-auth-pattern"', $body);
        $this->assertStringContainsString('class="folio-logo"', $body);                                       // the Folio mark
        $this->assertMatchesRegularExpression('#<h1[^>]*>[^<]*Sign in#', $body);
        foreach (['name="email"', 'name="password"', 'name="_csrf_token"', 'autocomplete="current-password"'] as $needle) {
            $this->assertStringContainsString($needle, $body);
        }
    }

    /**
     * Characterisation: a site whose users come from config/auth.php only (no record users, no
     * remember-me) gets the login page byte for byte as before the staff accounts (CSRF token,
     * CSP nonce, asset version and the debug toolbar are the parts that differ per request or build).
     */
    #[RunInSeparateProcess]
    public function test_login_page_of_a_config_user_site_is_unchanged(): void
    {
        $body = (string) $this->cookieJar()->send($this->app(), (new Psr17Factory())->createServerRequest('GET', '/folio/login'))->getBody();
        $body = (string) preg_replace(
            ['~name="_csrf_token" value="[^"]*"~', '~nonce="[^"]*"~', '~(admin\.css|InterVariable\.woff2|icons\.svg)\?v=[^"#]*~', '~<div id="preflow-debug-toolbar">.*(?=</body>)~s'],
            ['name="_csrf_token" value=""', 'nonce=""', '$1?v=', ''],
            $body,
        );
        // Recorded from the login page before the staff accounts (v0.26); since 0.76 the scene's marks are
        // icons.svg's mark-* symbols (the same marks and transforms, .mc-N for .pc-N).
        $this->assertSame((string) file_get_contents(dirname(__DIR__) . '/Fixtures/login-config-site.html'), $body);
    }

    #[RunInSeparateProcess]
    public function test_a_config_user_site_has_no_password_pages(): void
    {
        $app = $this->app();
        $f = new Psr17Factory();

        // As before: /folio/forgot is an admin URL (a type list) behind the login, /folio/password/x matches nothing.
        $forgot = $this->cookieJar()->send($app, $f->createServerRequest('GET', '/folio/forgot'));
        $this->assertSame(302, $forgot->getStatusCode());
        $this->assertSame('/folio/login', $forgot->getHeaderLine('Location'));
        // Since 0.79 a wrong method answers 405 even where the frontend catch-all matches: the unmatched GET is a 405 here (a POST-only admin route shares the path).
        $this->assertSame(405, $this->cookieJar()->send($app, $f->createServerRequest('GET', '/folio/password/some-token'))->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_a_config_user_site_with_remember_me_offers_it_without_password_pages(): void
    {
        $auth = require $this->dir . '/config/auth.php';
        $auth['guards']['session']['remember'] = ['cookie' => 'folio_remember', 'path' => '/folio'];
        file_put_contents($this->dir . '/config/auth.php', "<?php\nreturn " . var_export($auth, true) . ";\n");
        $app = $this->app();
        $f = new Psr17Factory();

        $page = (string) $this->cookieJar()->send($app, $f->createServerRequest('GET', '/folio/login'))->getBody();
        $this->assertStringContainsString('name="remember" value="1"', $page);
        $this->assertStringNotContainsString('/folio/forgot', $page, 'no record users: no forgot link');
        preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
        $login = $this->cookieJar()->send($app, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $m[1] ?? '', 'email' => 'admin@site.test', 'password' => 'secret', 'remember' => '1',
        ]));

        $this->assertSame('/folio', $login->getHeaderLine('Location'));
        $this->assertMatchesRegularExpression('~^folio_remember=[^;]+; Max-Age=~', implode("\n", $login->getHeader('Set-Cookie')));
    }

    /** GEO on: the signed-in admin is no public page, so it carries no Markdown alternate (link or header). */
    #[RunInSeparateProcess]
    public function test_signed_in_admin_pages_carry_no_markdown_alternate(): void
    {
        file_put_contents($this->dir . '/config/geo.php', "<?php\nreturn ['enabled' => true, 'types' => ['page']];\n");
        $app = $this->app();
        $f = new Psr17Factory();
        $loginPage = (string) $this->cookieJar()->send($app, $f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $loginPage, $m);
        $this->cookieJar()->send($app, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $m[1] ?? '', 'email' => 'admin@site.test', 'password' => 'secret',
        ]));
        $this->assertStringContainsString('text/markdown', (string) $this->cookieJar()->send($app, $f->createServerRequest('GET', '/'))->getHeaderLine('Link'), 'GEO is on for the site');

        foreach (['/folio', '/folio/page'] as $path) {
            $res = $this->cookieJar()->send($app, $f->createServerRequest('GET', $path));
            $this->assertSame(200, $res->getStatusCode(), $path);
            $this->assertStringNotContainsString('type="text/markdown"', (string) $res->getBody(), $path);
            $this->assertStringNotContainsString('text/markdown', $res->getHeaderLine('Link'), $path);
        }
    }

    #[RunInSeparateProcess]
    public function test_assets_are_public_while_unauthenticated(): void
    {
        $res = $this->cookieJar()->send($this->app(), (new Psr17Factory())->createServerRequest('GET', '/folio/_assets/admin.css'));
        $this->assertSame(200, $res->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_login_then_reach_dashboard_then_logout(): void
    {
        $app = $this->app();
        $f = new Psr17Factory();

        // Fetch the login page to obtain the CSRF token.
        $loginPage = (string) $this->cookieJar()->send($app, $f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $loginPage, $m);
        $token = $m[1] ?? '';
        $this->assertNotSame('', $token);

        // Submit correct credentials.
        $login = $this->cookieJar()->send($app, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $token, 'email' => 'admin@site.test', 'password' => 'secret',
        ]));
        $this->assertSame(302, $login->getStatusCode());
        $this->assertSame('/folio', $login->getHeaderLine('Location'));

        // Now the dashboard is reachable (session persists in-process).
        $dash = $this->cookieJar()->send($app, $f->createServerRequest('GET', '/folio'));
        $this->assertSame(200, $dash->getStatusCode());

        // Logout, then the admin redirects again.
        $out = $this->cookieJar()->send($app, $f->createServerRequest('POST', '/folio/logout')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody(['_csrf_token' => $token]));
        $this->assertSame(302, $out->getStatusCode());
        $this->assertSame('/folio/login', $out->getHeaderLine('Location'));
    }

    private function scaffold(): void
    {
        $w = function (string $rel, string $content): void {
            $path = $this->dir . '/' . $rel;
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, $content);
        };

        $w('config/app.php', "<?php\nreturn ['name'=>'Auth Test','debug'=>1,'engine'=>'twig','key'=>'auth-test-key'];\n");
        $w('config/data.php', "<?php\nreturn ['drivers'=>['json'=>['driver'=>\\Preflow\\Data\\Driver\\JsonFileDriver::class,'path'=>__DIR__.'/../storage/data']],'default'=>'json','models_path'=>__DIR__.'/models'];\n");
        $w('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class];\n");
        $w('config/folio.php', "<?php\nreturn ['path'=>'/folio'];\n");
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $w('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'config']],
            'providers' => ['config' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => [
                ['email' => 'admin@site.test', 'password_hash' => $hash, 'roles' => ['admin']],
            ]]],
            'password_hasher' => \Preflow\Auth\NativePasswordHasher::class,
            'session' => ['lifetime' => 7200, 'cookie' => 'folio_auth_test', 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Lax'],
        ], true) . ";\n");
        $w('config/models/page.json', json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'json', 'id_field' => 'uuid', 'label' => 'Pages',
            'fields' => ['title' => ['type' => 'string', 'validate' => ['required']], 'slug' => ['type' => 'string', 'validate' => ['required']], 'status' => ['type' => 'string']],
        ], JSON_PRETTY_PRINT));
        $w('app/pages/index.twig', 'HOME');
        @mkdir($this->dir . '/storage/data', 0777, true);
    }
}
