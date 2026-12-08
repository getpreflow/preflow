<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Publishing;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Publishing\Publisher;
use Preflow\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Preflow\Testing\ChecksFrameBalance;

/**
 * No accidental offline home page or settings (0.102): Folio offers no "Unpublish" for a singleton
 * (the site settings) or for the record a type serves as its home (frontend "home"), and the core
 * Publisher refuses it on every path (FolioStaysPublished), so a hand-made POST and app code are
 * refused too. Any other page is unpublished as before.
 */
final class StaysPublishedInFolioTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

    use ChecksFrameBalance;

    use PublishingScaffold;

    private ?Application $session = null;
    private string $token = '';

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->writeModel('page', [
            'label' => 'Pages',
            'publishing' => true,
            'frontend' => ['route' => '/p/{slug}', 'home' => 'home'],
            'fields' => [
                'title' => ['type' => 'string', 'translatable' => true, 'validate' => ['required']],
                'slug' => ['type' => 'string', 'validate' => ['required']],
            ],
        ]);
        $this->write('resources/folio/frontend/page.twig', '<h1>{{ record.title }}</h1>');
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'config']],
            'providers' => ['config' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => [
                ['email' => 'admin@site.test', 'password_hash' => $hash, 'roles' => ['admin']],
            ]]],
            'session' => ['cookie' => 'folio_stays_published_test', 'path' => '/', 'secure' => false],
        ], true) . ";\n");
        $this->write('config/roles.php', "<?php\nreturn " . var_export(['staff' => ['admin' => ['*']]], true) . ";\n");
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\Roles\\RolesServiceProvider::class];\n");
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    #[RunInSeparateProcess]
    public function test_the_home_page_offers_no_unpublish_and_a_posted_one_is_refused(): void
    {
        $this->signIn();
        $this->publishPage('ph', 'home', 'Welcome');
        $this->publishPage('pa', 'about', 'About');

        $this->assertStringNotContainsString('/folio/page/ph/unpublish', (string) $this->send('GET', '/folio/page/ph/edit')->getBody(), 'the editor offers none');
        $this->assertStringContainsString('/folio/page/pa/unpublish', (string) $this->send('GET', '/folio/page/pa/edit')->getBody(), 'any other page still has it');
        $list = (string) $this->send('GET', '/folio/page')->getBody();
        $this->assertStringNotContainsString('/folio/page/ph/unpublish', $list, 'nor the list\'s row menu');
        $this->assertStringContainsString('/folio/page/pa/unpublish', $list);

        $res = $this->send('POST', '/folio/page/ph/unpublish');
        $this->assertSame('/folio/page/ph/edit', $res->getHeaderLine('Location'));
        $this->assertNotNull($this->publisher()->snapshot('page', 'ph'), 'still on the site');
        $this->assertStringContainsString('The home page stays published: without it the site has no start page.', html_entity_decode((string) $this->send('GET', '/folio/page/ph/edit')->getBody(), ENT_QUOTES));

        $this->send('POST', '/folio/page/pa/unpublish');
        $this->assertNull($this->publisher()->snapshot('page', 'pa'), 'another page goes as before');
    }

    #[RunInSeparateProcess]
    public function test_the_site_settings_offer_no_unpublish_and_a_posted_one_is_refused(): void
    {
        $this->signIn();
        $this->assertSame(302, $this->send('POST', '/folio/site/site', ['_locale' => 'en', 'tagline' => 'Hello', '_action' => 'publish'])->getStatusCode());
        $this->assertNotNull($this->publisher()->snapshot('site', 'site'));

        $this->assertStringNotContainsString('/unpublish', (string) $this->send('GET', '/folio/site')->getBody());
        $this->send('POST', '/folio/site/site/unpublish');
        $this->assertNotNull($this->publisher()->snapshot('site', 'site'), 'still published');
        $this->assertStringContainsString('Settings stay published. Change them and publish again instead.', html_entity_decode((string) $this->send('GET', '/folio/site')->getBody(), ENT_QUOTES));
    }

    #[RunInSeparateProcess]
    public function test_app_code_and_apis_get_the_same_refusal_from_the_publisher(): void
    {
        $this->signIn();
        $this->publishPage('ph', 'home', 'Welcome');

        try {
            $this->publisher()->unpublish('page', 'ph');
            $this->fail('the home page was unpublished');
        } catch (ValidationException $e) {
            $this->assertSame(['_published' => ['The home page stays published: without it the site has no start page.']], $e->errors());
        }
        $this->assertNotNull($this->publisher()->snapshot('page', 'ph'));
    }

    #[RunInSeparateProcess]
    public function test_the_list_asks_once_for_all_its_rows_not_once_per_row(): void
    {
        $this->session = $this->app();
        $this->cookieJar()->clear(); // a new app: a new browser
        $spy = new class implements \Preflow\Publishing\StaysPublished, \Preflow\Publishing\StaysPublishedInBulk {
            public int $single = 0;
            /** @var list<list<string>> */
            public array $bulk = [];

            public function why(string $type, string $id): ?\Preflow\Validation\Message
            {
                $this->single++;

                return null;
            }

            public function whyAll(string $type, array $ids): array
            {
                $this->bulk[] = $ids;

                return [];
            }
        };
        $this->session->container()->instance(\Preflow\Publishing\StaysPublished::class, $spy);
        $this->signIn(fresh: false);
        foreach (['p1', 'p2', 'p3', 'p4', 'p5'] as $i => $id) {
            $this->publishPage($id, 'page-' . $i, 'Page ' . $i);
        }

        $list = (string) $this->send('GET', '/folio/page')->getBody();

        $this->assertSame(5, substr_count($list, '/unpublish"'), 'each live row offers Unpublish');
        $this->assertSame(0, $spy->single, 'no ask per row');
        $this->assertCount(1, $spy->bulk, 'one ask for the page of rows');
        $this->assertEqualsCanonicalizing(['p1', 'p2', 'p3', 'p4', 'p5'], $spy->bulk[0]);
    }

    #[RunInSeparateProcess]
    public function test_folio_answers_for_a_list_in_bulk(): void
    {
        $this->signIn();
        $this->publishPage('ph', 'home', 'Welcome');
        $this->publishPage('pa', 'about', 'About');
        $rules = $this->session->container()->get(\Preflow\Publishing\StaysPublished::class);
        $this->assertInstanceOf(\Preflow\Publishing\StaysPublishedInBulk::class, $rules);

        $this->assertSame(['ph'], array_keys($rules->whyAll('page', ['pa', 'ph', 'missing'])));
        $this->assertSame(['site'], array_keys($rules->whyAll('site', ['site'])), 'a singleton stays');
        $this->assertSame([], $rules->whyAll('page', []));
    }

    private function publishPage(string $id, string $slug, string $title): void
    {
        $dm = $this->session->container()->get(DataManager::class);
        $record = DynamicRecord::fromArray($dm->getTypeRegistry()->get('page'), ['uuid' => $id, 'title' => ['en' => $title], 'slug' => $slug]);
        $this->publisher()->publish($record, null);
    }

    private function signIn(bool $fresh = true): void
    {
        if ($fresh || $this->session === null) {
            $this->session = $this->app();
            $this->cookieJar()->clear(); // a new app: a new browser
        }
        $f = new Psr17Factory();
        $page = (string) $this->cookieJar()->send($this->session, $f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
        $this->token = $m[1] ?? '';
        $login = $this->cookieJar()->send($this->session, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $this->token, 'email' => 'admin@site.test', 'password' => 'secret',
        ]));
        $this->assertSame(302, $login->getStatusCode());
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $uri, array $body = []): ResponseInterface
    {
        $req = (new Psr17Factory())->createServerRequest($method, $uri);
        if ($method !== 'GET') {
            $req = $req->withHeader('Sec-Fetch-Site', 'same-origin');
        }
        if ($method === 'POST') {
            $req = $req->withParsedBody(['_csrf_token' => $this->token] + $body);
        }

        return $this->cookieJar()->send($this->session, $req);
    }

    private function publisher(): Publisher
    {
        return $this->session->container()->get(Publisher::class);
    }
}
