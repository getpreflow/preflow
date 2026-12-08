<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Context\Contexts;
use Preflow\Data\DataManager;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Publishing\LiveContent;
use Preflow\Rbac\RoleStore;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;

/**
 * The site settings preview (0.103): a singleton's editor shows the live preview pane when the site
 * has a home page. The pane renders the home page (or another page of its type, chosen in the
 * preview bar) with the form's unsaved settings standing in for the stored ones (RenderContext::
 * standingIn()); everything else reads what is stored.
 *
 * Posts: "home" (the home page, en/de), "about", "zebra". The site singleton's tagline is translatable;
 * the post template shows it (folio_get("site").tagline).
 *
 * Staff: admin ("*"), settings (site.view, site.edit: no post permission), reader (site.view only).
 */
final class SettingsPreviewTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

    use ChecksFrameBalance;

    use PublishingScaffold;

    private ?Application $session = null;
    private string $token = '';

    protected function setUp(): void
    {
        Contexts::reset();
        $this->scaffoldPublishing();
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Settings', 'debug' => 1, 'engine' => 'twig', 'key' => 'folio-settings-preview-test-key-0123456789', 'url' => 'https://site.test'];\n");
        ini_set('error_log', $this->dir . '/php.log');
        $this->homeRoute(true);
        $this->write('resources/folio/frontend/post.twig', '<html><head></head><body><h1>{{ record.title }}</h1><p class="tagline">{{ folio_get("site").tagline|default("") }}</p></body></html>');
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\Rbac\\RbacServiceProvider::class];\n");

        $store = $this->app()->container()->get(RoleStore::class);
        $store->install();
        $store->seed([
            'staff' => [
                'admin' => ['*'],
                'settings' => ['site.view', 'site.edit'],
                'reader' => ['site.view'],
            ],
        ]);
        foreach (['p-home' => ['Home', 'Startseite', 'home', 'home'], 'p-zebra' => ['Zebra', 'Zebra', 'zebra', 'zebra'], 'p-about' => ['About', 'Über uns', 'about', 'ueber-uns']] as $id => [$en, $de, $slugEn, $slugDe]) {
            $this->publisher()->publish($this->working('post', $id, ['title' => ['en' => $en, 'de' => $de], 'slug' => ['en' => $slugEn, 'de' => $slugDe], '_locales' => ['en', 'de']]), null);
        }
        $this->publisher()->publish($this->working('site', 'site', ['tagline' => ['en' => 'Games every Friday', 'de' => 'Spiele am Freitag']]), null);
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'config', 'population' => 'staff']],
            'providers' => ['config' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => array_map(
                static fn (string $role): array => ['email' => $role . '@site.test', 'password_hash' => $hash, 'roles' => [$role]],
                ['admin', 'settings', 'reader'],
            )]],
            'session' => ['cookie' => 'folio_settings_preview_test', 'path' => '/', 'secure' => false],
        ], true) . ";\n");
    }

    protected function tearDown(): void
    {
        Contexts::reset();
        $this->removeScaffold();
    }

    #[RunInSeparateProcess]
    public function test_singleton_editor_shows_the_preview_pane_when_a_home_page_exists(): void
    {
        $this->signIn('admin@site.test');

        $form = (string) $this->send('GET', '/folio/site')->getBody();

        $this->assertStringContainsString('data-folio-split data-mode', $form, 'the live preview pane');
        $this->assertStringContainsString('data-preview-url="/folio/site/site/preview"', $form);
        $this->assertStringContainsString('<input type="hidden" name="_preview_view" value="page:p-home">', $form, 'the home page first');
        $this->assertSame(1, preg_match('~<select data-preview-view-select[^>]*>(.*?)</select>~s', $form, $m), 'the page choice');
        preg_match_all('~<option value="([^"]+)"( selected)?>([^<]*)</option>~', $m[1], $options, PREG_SET_ORDER);
        $this->assertSame(
            [['page:p-home', ' selected', 'Home (home page)'], ['page:p-about', '', 'About'], ['page:p-zebra', '', 'Zebra']],
            array_map(static fn (array $o): array => [$o[1], $o[2], $o[3]], $options),
            'the home page, then the other pages by title',
        );
        $this->assertStringNotContainsString('data-preview-tab', $form, 'no whole-page tab: the settings have no page of their own');
        $this->assertStringNotContainsString('page-preview.js', $form);
        $this->assertStringNotContainsString('folio-preview-url', $form, 'no address');
    }

    #[RunInSeparateProcess]
    public function test_a_singleton_s_own_views_are_a_group_after_the_pages(): void
    {
        $this->writeModel('site', [
            'label' => 'Site',
            'singleton' => true,
            'fields' => ['tagline' => ['type' => 'string', 'translatable' => true]],
            'preview' => ['views' => ['card' => ['label' => 'Card', 'component' => \Preflow\Folio\Tests\Fixtures\Preview\JobCard::class]]],
        ]);
        $this->signIn('admin@site.test');

        $form = (string) $this->send('GET', '/folio/site')->getBody();

        $this->assertSame(1, preg_match('~<select data-preview-view-select[^>]*>(.*?)</select>~s', $form, $m));
        $this->assertSame(2, preg_match_all('~<optgroup label="([^"]+)">(.*?)</optgroup>~s', $m[1], $groups, PREG_SET_ORDER));
        $this->assertSame(['Pages', 'Views'], array_map(static fn (array $g): string => $g[1], $groups));
        $this->assertStringContainsString('page:p-about', $groups[0][2]);
        $this->assertStringNotContainsString('value="card"', $groups[0][2]);
        $this->assertStringContainsString('value="card"', $groups[1][2]);
        $this->assertStringContainsString('>Card</option>', $groups[1][2]);
    }

    #[RunInSeparateProcess]
    public function test_the_page_choice_holds_at_most_30_pages(): void
    {
        $this->signIn('admin@site.test');
        $dm = $this->session->container()->get(DataManager::class);
        $def = $dm->getTypeRegistry()->get('post');
        foreach (range(10, 49) as $n) {
            $dm->saveType(\Preflow\Data\DynamicRecord::fromArray($def, ['uuid' => 'p-' . $n, 'title' => ['en' => 'Page ' . $n], 'slug' => ['en' => 'page-' . $n]]), false);
        }

        $form = (string) $this->send('GET', '/folio/site')->getBody();

        preg_match('~<select data-preview-view-select[^>]*>(.*?)</select>~s', $form, $m);
        preg_match_all('~<option value="([^"]+)"~', $m[1] ?? '', $keys);
        $this->assertCount(30, $keys[1]);
        $this->assertSame(['page:p-home', 'page:p-about', 'page:p-10', 'page:p-11'], array_slice($keys[1], 0, 4), 'the home page, then by title');
        $this->assertSame('page:p-37', $keys[1][29], 'About and 28 pages more: 29 others');
    }

    #[RunInSeparateProcess]
    public function test_singleton_preview_renders_the_home_page_with_unsaved_values(): void
    {
        $this->signIn('admin@site.test');

        $preview = $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'Games every Saturday']);

        $body = (string) $preview->getBody();
        $this->assertSame(200, $preview->getStatusCode(), $body);
        $this->assertStringContainsString('<h1>Home</h1>', $body, 'the home page');
        $this->assertStringContainsString('<p class="tagline">Games every Saturday</p>', $body, 'with the unsaved settings');
        $this->assertStringContainsString('preview-editor.js', $body, 'the editor bridge');
        $this->assertSame(0, Contexts::depth());

        $this->assertSame('Games every Friday', $this->storedSite()->get('tagline')['en'] ?? null, 'nothing stored');
        $again = (string) $this->send('GET', '/folio/site')->getBody();
        $this->assertStringContainsString('value="Games every Friday"', $again, 'the editor still shows the stored value');
        $page = (string) $this->send('GET', 'https://site.test/')->getBody();
        $this->assertStringContainsString('<p class="tagline">Games every Friday</p>', $page, 'a following normal render reads the stored settings');
    }

    #[RunInSeparateProcess]
    public function test_singleton_preview_in_a_second_language(): void
    {
        $this->signIn('admin@site.test');

        $body = (string) $this->preview('/folio/site/site/preview', ['_locale' => 'de', 'tagline' => 'Spiele am Samstag'])->getBody();

        $this->assertStringContainsString('<h1>Startseite</h1>', $body, 'the home page in that language');
        $this->assertStringContainsString('<p class="tagline">Spiele am Samstag</p>', $body, 'that language\'s unsaved value');
        $this->assertStringNotContainsString('Friday', $body);
        $stored = $this->storedSite()->get('tagline');
        $this->assertSame(['Games every Friday', 'Spiele am Freitag'], [$stored['en'] ?? null, $stored['de'] ?? null], 'nothing stored');

        $en = (string) $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'Games every Friday'])->getBody();
        $this->assertStringContainsString('<h1>Home</h1>', $en);
        $this->assertStringContainsString('<p class="tagline">Games every Friday</p>', $en);
    }

    #[RunInSeparateProcess]
    public function test_singleton_preview_of_another_page_from_the_switch(): void
    {
        $this->signIn('admin@site.test');

        $about = (string) $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'New tagline', '_preview_view' => 'page:p-about'])->getBody();
        $this->assertStringContainsString('<h1>About</h1>', $about, 'the chosen page');
        $this->assertStringContainsString('<p class="tagline">New tagline</p>', $about, 'with the unsaved settings');

        foreach (['page:gone', 'gone', 'page', ''] as $stale) {
            $body = (string) $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'New tagline', '_preview_view' => $stale])->getBody();
            $this->assertStringContainsString('<h1>Home</h1>', $body, var_export($stale, true) . ': the home page');
        }

        // Without the permission to see the home page's type: only the home page.
        $this->signIn('settings@site.test');
        $form = (string) $this->send('GET', '/folio/site')->getBody();
        $this->assertStringContainsString('<input type="hidden" name="_preview_view" value="page:p-home">', $form);
        $this->assertStringNotContainsString('data-preview-view-select', $form, 'one page: nothing to choose');
        $this->assertStringNotContainsString('About', $form);
        $body = (string) $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'New tagline', '_preview_view' => 'page:p-about'])->getBody();
        $this->assertStringContainsString('<h1>Home</h1>', $body, 'another page is refused: the home page');
    }

    #[RunInSeparateProcess]
    public function test_no_settings_preview_without_a_home_page(): void
    {
        $this->homeRoute(false); // no route declares a home
        $this->signIn('admin@site.test');

        $form = $this->send('GET', '/folio/site');
        $this->assertSame(200, $form->getStatusCode(), 'no error');
        $this->assertStringNotContainsString('data-folio-split data-mode', (string) $form->getBody(), 'no pane');
        $this->assertStringNotContainsString('_preview_view', (string) $form->getBody());
        $this->assertSame(404, $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'x'])->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_no_settings_preview_when_no_record_is_the_home_page(): void
    {
        $this->signIn('admin@site.test');
        $this->session->container()->get(DataManager::class)->deleteType('post', 'p-home'); // a home declared, but no record at it

        $form = $this->send('GET', '/folio/site');
        $this->assertSame(200, $form->getStatusCode(), 'no error');
        $this->assertStringNotContainsString('data-folio-split data-mode', (string) $form->getBody(), 'no pane');
        $this->assertStringNotContainsString('_preview_view', (string) $form->getBody());
        $this->assertSame(404, $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'x'])->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_singleton_preview_refused_without_edit_permission(): void
    {
        $this->signIn('reader@site.test');

        $this->assertSame(403, $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'x'])->getStatusCode());
        $form = (string) $this->send('GET', '/folio/site')->getBody();
        $this->assertStringNotContainsString('data-folio-split data-mode', $form, 'no pane for a read-only form');
        $this->assertStringNotContainsString('_preview_view', $form);

        $this->signIn('settings@site.test');
        $this->assertSame(200, $this->preview('/folio/site/site/preview', ['_locale' => 'en', 'tagline' => 'x'])->getStatusCode(), 'site.edit is enough');
    }

    /**
     * Review focus: the stand-in never leaks. A settings preview, then in the same app a read of the singleton
     * outside the preview (what a REST GET runs: the folio test app has no REST routes) and a normal render of
     * the home page, which the page cache stores; the next visitor is served the stored page. All with the
     * stored settings. Without staff accounts (no auth config), as the page cache tests run: a signed-in
     * session would keep every page in this process from the cache.
     */
    #[RunInSeparateProcess]
    public function test_a_settings_preview_never_reaches_the_page_cache_or_a_stored_read(): void
    {
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Settings', 'debug' => 0, 'engine' => 'twig', 'key' => 'folio-settings-preview-test-key-0123456789', 'url' => 'https://site.test'];\n");
        $this->write('config/page_cache.php', "<?php\nreturn ['enabled' => true, 'explain' => true];\n");
        unlink($this->dir . '/config/auth.php');
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class];\n");
        $app = $this->webApp();
        $f = new Psr17Factory();

        $preview = $this->cookieJar()->send($app, $f->createServerRequest('POST', 'https://site.test/folio/site/site/preview')->withHeader('Sec-Fetch-Site', 'same-origin')
            ->withParsedBody(['_locale' => 'en', 'tagline' => 'Games every Saturday']));
        $this->assertStringContainsString('<p class="tagline">Games every Saturday</p>', (string) $preview->getBody());

        $c = $app->container();
        $this->assertSame('Games every Friday', $c->get(LiveContent::class)->find('site', 'site')?->get('tagline')['en'] ?? null, 'a read after the preview');
        $this->assertSame('Games every Friday', $c->get(DataManager::class)->findType('site', 'site')?->get('tagline')['en'] ?? null);
        $front = $this->cookieJar()->send($app, $f->createServerRequest('GET', 'https://site.test/'));
        $this->assertSame('miss', $front->getHeaderLine('X-Page-Cache'), $front->getHeaderLine('X-Page-Cache-Skip'));
        $this->assertStringContainsString('<p class="tagline">Games every Friday</p>', (string) $front->getBody(), 'a page the same app renders after the preview');

        $hit = $this->cookieJar()->send($this->webApp(), $f->createServerRequest('GET', 'https://site.test/'));
        $this->assertSame('hit', $hit->getHeaderLine('X-Page-Cache'), $hit->getHeaderLine('X-Page-Cache-Skip'));
        $this->assertStringContainsString('<p class="tagline">Games every Friday</p>', (string) $hit->getBody());
        $this->assertStringNotContainsString('Saturday', (string) $hit->getBody());
    }

    /** The post type's route with or without a home ("/" shows the post "home"). */
    private function homeRoute(bool $home): void
    {
        $this->writeModel('post', [
            'label' => 'Posts',
            'frontend' => ['route' => '/{slug}'] + ($home ? ['home' => 'home'] : []),
            'fields' => [
                'title' => ['type' => 'string', 'translatable' => true, 'validate' => ['required']],
                'slug' => ['type' => 'string', 'translatable' => true, 'validate' => ['required']],
            ],
        ]);
    }

    private function storedSite(): \Preflow\Data\DynamicRecord
    {
        // Through the signed-in app: a second app in this process would start a second session.
        return $this->session->container()->get(DataManager::class)->findType('site', 'site') ?? throw new \RuntimeException('no site record');
    }

    /** An app in web mode (the page cache works there), with no session. */
    private function webApp(): Application
    {
        $app = Application::create($this->dir);
        $app->setRunningInConsole(false);
        $app->boot();

        return $app;
    }

    private function signIn(string $email): void
    {
        $f = new Psr17Factory();
        if ($this->session !== null) {
            $out = $this->cookieJar()->send($this->session, $f->createServerRequest('POST', '/folio/logout')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody(['_csrf_token' => $this->token]));
            $this->assertSame(302, $out->getStatusCode(), 'signed out first');
        }
        $this->session ??= $this->app();
        $page = (string) $this->cookieJar()->send($this->session, $f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
        $this->token = $m[1] ?? '';
        $login = $this->cookieJar()->send($this->session, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $this->token, 'email' => $email, 'password' => 'secret',
        ]));
        $this->assertSame(302, $login->getStatusCode());
    }

    private function send(string $method, string $uri): ResponseInterface
    {
        return $this->cookieJar()->send($this->session, (new Psr17Factory())->createServerRequest($method, $uri));
    }

    /** @param array<string, mixed> $body the form as the live preview posts it */
    private function preview(string $uri, array $body): ResponseInterface
    {
        return $this->cookieJar()->send($this->session, (new Psr17Factory())->createServerRequest('POST', $uri)
            ->withHeader('Sec-Fetch-Site', 'same-origin')
            ->withParsedBody($body + ['_csrf_token' => $this->token]));
    }
}
