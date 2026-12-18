<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Counting;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Preflow\Analytics\Lists\NetworkLists;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\Countries;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Auth\Access\Access;
use Preflow\Auth\Access\PermissionResolver;
use Preflow\Auth\ArrayUser;
use Preflow\Auth\Authenticatable;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Core\Http\NonPublicPaths;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Testing\AuthTestHelpers;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

/**
 * Requests through the whole app, with the after-response work run inside handle(): what is
 * counted, as what, and what never is.
 */
final class CountingTest extends AnalyticsAppTestCase
{
    use AuthTestHelpers;
    use ChecksFrameBalance;

    private const string CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const string IP = '192.0.2.4';
    private const string IP_HEX = '00000000000000000000ffffc0000204';

    /** @var object{records: list<array{string, string, array<mixed>}>} */
    private object $logger;

    protected function setUp(): void
    {
        parent::setUp();
        // debug off: the page cache serves only then.
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Analytics', 'debug' => 0, 'engine' => 'twig', 'key' => 'analytics-app-test-key-0123456789abcdef', 'url' => 'https://example.test', 'timezone' => 'Europe/Zurich'];\n");
        $page = static fn (string $title): string => '<html><head><title>' . $title . '</title></head><body><main><h1>' . $title . '</h1><p>Board games, explained.</p></main></body></html>';
        $this->write('app/pages/index.twig', $page('Home'));
        $this->write('app/pages/about.twig', $page('About'));
        $this->write('config/geo.php', "<?php\nreturn ['enabled' => true, 'name' => 'Game Club', 'summary' => 'Board games, explained.'];\n");
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    protected function beforeBoot(Application $app): void
    {
        $app->setRunningInConsole(false);
        $app->registerProvider(new class($this->logger) extends ServiceProvider {
            public function __construct(private readonly object $logger)
            {
            }

            public function register(Container $container): void
            {
                $container->instance(\Psr\Log\LoggerInterface::class, $this->logger);
            }

            public function boot(Container $container): void
            {
                $container->get(NonPublicPaths::class)->add('/admin');
            }
        });
        // Answers 200 text/html on paths that have no page, whatever the method, so only the
        // path or the method can keep them from being counted.
        $app->addMiddleware(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $path = $request->getUri()->getPath();
                foreach (['/admin', '/api', '/v1', '/drafts', '/--component', '/intern', '/form'] as $prefix) {
                    if ($path === $prefix || str_starts_with($path, $prefix . '/') || ($prefix === '/intern' && $path === '/internal')) {
                        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<p>answered</p>');
                    }
                }
                if ($path === '/data.json') {
                    return new Response(200, ['Content-Type' => 'application/json'], '{}');
                }
                if ($path === '/moved') {
                    return new Response(302, ['Location' => '/about', 'Content-Type' => 'text/html']);
                }
                if ($path === '/feed.xml') {
                    return new Response(200, ['Content-Type' => 'application/rss+xml; charset=utf-8'], '<rss/>');
                }

                return $handler->handle($request);
            }
        });
    }

    /** @param array<string, mixed> $config */
    private function counting(array $config = []): Application
    {
        $this->analytics(['enabled' => true] + $config);
        $app = $this->app();
        $app->runAfterResponseInHandle();
        $this->migrate();

        return $app;
    }

    /** @param array<string, string> $headers */
    private function request(string $path, array $headers = [], string $method = 'GET', string $ip = self::IP, string $host = 'example.test'): ServerRequestInterface
    {
        $headers += ['User-Agent' => self::CHROME, 'Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'de-CH,de;q=0.9'];
        $request = new ServerRequest($method, 'https://' . $host . $path, [], null, '1.1', ['REMOTE_ADDR' => $ip]);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /** @param array<string, string> $headers */
    private function get(string $path, array $headers = [], string $method = 'GET', string $ip = self::IP, string $host = 'example.test'): ResponseInterface
    {
        return $this->app()->handle($this->request($path, $headers, $method, $ip, $host));
    }

    /** @return list<array<string, mixed>> */
    private function hits(): array
    {
        return $this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery('SELECT * FROM analytics_hits ORDER BY rowid');
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(static fn (array $r): string => $r[1], array_filter($this->logger->records, static fn (array $r): bool => $r[0] === 'warning')));
    }

    #[RunInSeparateProcess]
    public function test_cached_pages_markdown_and_llms_txt_are_counted(): void
    {
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => true, 'verify' => 'off'];\n");
        $this->counting();

        $this->assertSame('miss', $this->get('/about')->getHeaderLine('X-Page-Cache'));
        $this->assertSame('hit', $this->get('/about')->getHeaderLine('X-Page-Cache'));
        $markdown = $this->get('/about', ['Accept' => 'text/markdown']);
        $this->assertStringStartsWith('text/markdown', $markdown->getHeaderLine('Content-Type'));
        $llms = $this->get('/llms.txt');
        $this->assertSame(200, $llms->getStatusCode());
        $this->assertStringStartsWith('text/plain', $llms->getHeaderLine('Content-Type'));
        $this->assertSame(200, $this->get('/feed.xml')->getStatusCode());

        $hits = $this->hits();
        $this->assertSame(['html', 'html', 'markdown', 'llms', 'feed'], array_column($hits, 'kind'), 'each answer counted once');
        $this->assertSame(['/about', '/about', '/about', '/llms.txt', '/feed.xml'], array_column($hits, 'path'));
        $this->assertSame(['visitor'], array_values(array_unique(array_column($hits, 'class'))));
        $this->assertSame('example.test', $hits[0]['host']);
        $this->assertSame(['Chrome', 'Mac', 'desktop'], [$hits[0]['browser'], $hits[0]['os'], $hits[0]['device']]);
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_head_post_admin_api_component_and_excluded_paths_are_not_counted(): void
    {
        $this->counting(['exclude_paths' => ['/intern']]);

        $this->assertSame(200, $this->get('/about', [], 'HEAD')->getStatusCode());
        $this->assertSame(200, $this->get('/form', [], 'POST')->getStatusCode());
        foreach (['/admin', '/admin/pages', '/api/games', '/--component/x', '/intern', '/intern/notes'] as $path) {
            $this->assertSame(200, $this->get($path)->getStatusCode(), $path);
        }
        $this->assertSame(200, $this->get('/data.json')->getStatusCode());
        $this->assertSame(302, $this->get('/moved')->getStatusCode());
        $this->assertSame([], $this->hits());

        // A prefix covers whole segments, as NonPublicPaths does.
        $this->get('/internal');
        $this->get('/about');
        $this->assertSame(['/internal', '/about'], array_column($this->hits(), 'path'));
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_prefixes_without_a_leading_slash_or_with_spaces_still_exclude(): void
    {
        $this->write('config/api.php', "<?php\nreturn ['prefixes' => ['v1']];\n");
        $this->counting(['exclude_paths' => [' intern/ ', "\tdrafts"]]);

        foreach (['/v1/games', '/intern', '/intern/notes', '/drafts/x'] as $path) {
            $this->assertSame(200, $this->get($path)->getStatusCode(), $path);
        }
        $this->get('/internal');

        $this->assertSame(['/internal'], array_column($this->hits(), 'path'));
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_404_counts_as_not_found_not_a_page_view(): void
    {
        $this->counting();

        $response = $this->get('/no-such-page');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(404, $this->get('/no-such-page.md')->getStatusCode(), 'a plain-text 404 is not counted');

        $hits = $this->hits();
        $this->assertSame(['not_found'], array_column($hits, 'kind'));
        $this->assertSame('/no-such-page', $hits[0]['path']);
        $store = $this->app()->container()->get(AnalyticsStore::class);
        $days = $store->days('2000-01-01', '2999-12-31');
        $this->assertCount(1, $days);
        $this->assertSame(1, $days[0]->notFound);
        $this->assertSame(0, array_sum($days[0]->pageViews), 'never a page view');
        $this->assertSame(['/no-such-page'], array_map(static fn ($row): string => $row->path, $store->notFound('2000-01-01', '2999-12-31', 10)));
    }

    #[RunInSeparateProcess]
    public function test_query_keeps_only_the_allowlist_sorted(): void
    {
        $this->counting(['query_allowlist' => ['q']]);

        $this->get('/about?utm_source=news&b=1&q=dice+games&ref=friend&utm_campaign=winter&fbclid=zzz&utm_term[]=x');
        $this->get('/about?fbclid=zzz');

        $this->assertSame(['q=dice%20games&ref=friend&utm_campaign=winter&utm_source=news', ''], array_column($this->hits(), 'query_string'));
    }

    #[RunInSeparateProcess]
    public function test_referrer_is_host_and_path_and_own_host_is_dropped(): void
    {
        $this->counting();

        foreach ([
            'https://news.example.org/story/1?id=5#top',
            'http://blog.example.net',
            'https://example.test/other',
            'https://EXAMPLE.test/other',
            '/relative',
            'android-app://com.example.app',
        ] as $referrer) {
            $this->get('/about', ['Referer' => $referrer]);
        }
        $this->get('/about');

        $this->assertSame(
            ['news.example.org/story/1', 'blog.example.net/', null, null, null, null, null],
            array_column($this->hits(), 'referrer'),
        );
        // Whether the referrer is this site: the request's host or the site URL's (app.url), http(s) only.
        $this->assertSame([0, 0, 1, 1, 0, 0, 0], array_map('intval', array_column($this->hits(), 'same_site_ref')));
        $this->assertSame([0], array_values(array_unique(array_map('intval', array_column($this->hits(), 'script')))), 'no script without the setting');
    }

    #[RunInSeparateProcess]
    public function test_counted_request_stores_source_and_utm(): void
    {
        $this->counting(['source_groups' => ['news.example.org' => 'Example News']]);

        $this->get('/about?utm_source=letter&utm_medium=email&utm_campaign=winter&ref=friend');
        $this->get('/about?ref=friend');
        $this->get('/about', ['Referer' => 'https://www.google.ch/search?q=dice']);
        $this->get('/about', ['Referer' => 'https://news.example.org/story/1']);
        $this->get('/about', ['Referer' => 'https://example.test/other']);
        $this->get('/about');

        $hits = $this->hits();
        $this->assertSame(['letter', 'friend', 'Google', 'Example News', '(direct)', '(direct)'], array_column($hits, 'source'));
        $this->assertSame(['email', null, null, null, null, null], array_column($hits, 'utm_medium'));
        $this->assertSame(['winter', null, null, null, null, null], array_column($hits, 'utm_campaign'));
        $this->assertSame([null], array_values(array_unique(array_merge(array_column($hits, 'utm_content'), array_column($hits, 'utm_term')))));
        $this->assertSame([null], array_values(array_unique(array_column($hits, 'country'))), 'no country file: no country');
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_counted_request_stores_its_country(): void
    {
        $this->counting();
        $store = $this->app()->container()->get(AnalyticsStore::class);
        $this->assertInstanceOf(Countries::class, $store);
        $store->replaceCountries([
            ['start_hex' => NetworkLists::hex('192.0.2.0'), 'end_hex' => NetworkLists::hex('192.0.2.255'), 'code' => 'CH'],
            ['start_hex' => NetworkLists::hex('198.51.100.0'), 'end_hex' => NetworkLists::hex('198.51.100.255'), 'code' => 'DE'],
        ]);

        $this->get('/about', ip: '192.0.2.9');
        $this->get('/about', ip: '198.51.100.9');
        $this->get('/about', ip: '203.0.113.9');

        $this->assertSame(['CH', 'DE', null], array_column($this->hits(), 'country'));
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_geo_off_stores_no_country(): void
    {
        $this->counting(['geo' => false]);
        $store = $this->app()->container()->get(AnalyticsStore::class);
        $this->assertInstanceOf(Countries::class, $store);
        $store->replaceCountries([
            ['start_hex' => NetworkLists::hex('192.0.2.0'), 'end_hex' => NetworkLists::hex('192.0.2.255'), 'code' => 'CH'],
        ]);

        $this->get('/about', ip: '192.0.2.9');

        $this->assertSame([null], array_column($this->hits(), 'country'));
    }

    /** @param list<string>|null $sessionPaths session.paths: where a new session starts (null: every request) */
    private function auth(?array $sessionPaths = null): void
    {
        $session = ['cookie' => 'analytics_test', 'secure' => false] + ($sessionPaths === null ? [] : ['paths' => $sessionPaths]);
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => [
                'session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'users', 'population' => 'staff'],
                'members' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'users', 'population' => 'members'],
            ],
            'providers' => ['users' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => []]],
            'session' => $session,
        ], true) . ";\n");
    }

    #[RunInSeparateProcess]
    public function test_staff_with_analytics_view_are_not_counted_members_are(): void
    {
        $this->auth();
        $app = $this->counting();
        $staff = new ArrayUser('staff@example.test', 'staff@example.test', '', []);
        $editor = new ArrayUser('editor@example.test', 'editor@example.test', '', []);
        $member = new ArrayUser('member@example.test', 'member@example.test', '', []);
        // The staff resolver: the editor may do everything except read the stats.
        $app->container()->get(Access::class)->setResolver(new class implements PermissionResolver {
            public function allows(Authenticatable $user, string $population, string $permission, ?object $subject): bool
            {
                return $population === 'staff' && !($user->getAuthId() === 'editor@example.test' && $permission === 'analytics.view');
            }
        });

        $app->handle($this->actingAs($staff, $this->request('/about'), 'session'));
        $app->handle($this->actingAs($editor, $this->request('/about?ref=editor'), 'session'));
        $app->handle($this->actingAs($member, $this->request('/about?ref=member'), 'members'));
        $this->get('/about?ref=guest');

        $this->assertSame(['ref=editor', 'ref=member', 'ref=guest'], array_column($this->hits(), 'query_string'));
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_exclude_signed_in_excludes_everyone_signed_in(): void
    {
        $this->auth();
        $app = $this->counting(['exclude_signed_in' => true]);

        $app->handle($this->actingAs(new ArrayUser('member@example.test', 'member@example.test', '', []), $this->request('/about?ref=member'), 'members'));
        $this->get('/about?ref=guest');

        $this->assertSame(['ref=guest'], array_column($this->hits(), 'query_string'));
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_one_person_on_two_hosts_counts_once(): void
    {
        $this->counting();

        $this->get('/about', [], 'GET', self::IP, 'example.test');
        $this->get('/', [], 'GET', self::IP, 'www.example.test');
        $this->get('/about', ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'], 'GET', self::IP);
        // One IPv6 subscriber: the same /64.
        $this->get('/about', [], 'GET', '2001:db8:1:2::7');
        $this->get('/about', [], 'GET', '2001:db8:1:2:aaaa::9');

        $hits = $this->hits();
        $this->assertSame(['example.test', 'www.example.test'], [$hits[0]['host'], $hits[1]['host']]);
        $this->assertSame($hits[0]['visitor'], $hits[1]['visitor'], 'the host is not part of the visitor');
        $this->assertNotSame($hits[0]['visitor'], $hits[2]['visitor'], 'another browser is another visitor');
        $this->assertSame($hits[3]['visitor'], $hits[4]['visitor'], 'an IPv6 /64 is one visitor');

        // The day's salt and the site's origin (app.url), never the request's host.
        $salt = $this->app()->container()->get(AnalyticsStore::class)->salt($hits[0]['day']);
        $this->assertSame(substr(hash_hmac('sha256', self::IP . "\n" . self::CHROME, $salt . "\nhttps://example.test"), 0, 32), $hits[0]['visitor']);
        $this->assertSame(substr(hash_hmac('sha256', "2001:db8:1:2::/64\n" . self::CHROME, $salt . "\nhttps://example.test"), 0, 32), $hits[3]['visitor']);

        $days = $this->app()->container()->get(AnalyticsStore::class)->days('2000-01-01', '2999-12-31');
        $this->assertSame(3, $days[0]->visitors['visitor']);
        $this->assertSame(5, $days[0]->pageViews['visitor']);
        $zurich = (new \DateTimeImmutable('@' . $hits[0]['ts']))->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('Y-m-d');
        $this->assertSame($zurich, $hits[0]['day'], 'the day in the app timezone');
    }

    #[RunInSeparateProcess]
    public function test_the_ip_is_stored_nowhere(): void
    {
        $this->counting();
        $store = $this->app()->container()->get(AnalyticsStore::class);
        $store->replaceNetworks('test', [
            ['start_hex' => '00000000000000000000ffffc0000200', 'end_hex' => '00000000000000000000ffffc00002ff', 'asn' => 64500, 'name' => 'Example Cloud', 'datacenter' => true],
        ]);

        $this->get('/about');
        $this->get('/about', [], 'GET', '2001:db8:1:2::7');
        $this->get('/no-such-page', ['Referer' => 'https://news.example.org/']);

        $hits = $this->hits();
        $this->assertCount(3, $hits);
        $this->assertSame(['Example Cloud', '64500', 'suspected'], [$hits[0]['network'], (string) $hits[0]['asn'], $hits[0]['class']]);
        $this->assertContains('net:dc:Example Cloud', json_decode($hits[0]['signals'], true));
        $this->assertNull($hits[1]['network']);

        $forbidden = [
            self::IP, self::IP_HEX, '2001:db8:1:2::7', bin2hex((string) inet_pton('2001:db8:1:2::7')), '2001:db8:1:2::/64',
            '20010db8000100020000000000000007',
        ];
        $db = $this->app()->container()->get(SqlAnalyticsStore::class)->db();
        $tables = array_column($db->rawQuery("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'analytics_%'"), 'name');
        $this->assertContains('analytics_hits', $tables);
        $cells = 0;
        foreach ($tables as $table) {
            foreach ($db->rawQuery('SELECT * FROM ' . $table) as $row) {
                foreach ($row as $column => $value) {
                    $cells++;
                    foreach ($forbidden as $ip) {
                        $this->assertStringNotContainsStringIgnoringCase($ip, (string) $value, "{$table}.{$column}");
                    }
                }
            }
        }
        $this->assertGreaterThan(50, $cells);
        $log = json_encode($this->logger->records, JSON_THROW_ON_ERROR);
        foreach ($forbidden as $ip) {
            $this->assertStringNotContainsStringIgnoringCase($ip, $log);
        }
    }

    #[RunInSeparateProcess]
    public function test_a_failing_store_never_changes_the_response(): void
    {
        // Without its tables (`preflow migrate` not run): skipped, one warning.
        $this->analytics(['enabled' => true]);
        $app = $this->app();
        $app->runAfterResponseInHandle();

        $first = $this->get('/about');
        $second = $this->get('/about');
        $this->assertSame(200, $first->getStatusCode());
        $this->assertStringContainsString('<h1>About</h1>', (string) $first->getBody());
        $this->assertSame(array_keys($first->getHeaders()), array_keys($second->getHeaders()));
        $this->assertCount(1, $this->warnings(), 'one warning, not one per request');
        $this->assertStringContainsString('preflow migrate', $this->warnings()[0]);

        // A locked database whose errors quote the address: one warning per failure, never the IP.
        $locking = Application::create($this->dir);
        $this->beforeBoot($locking);
        $locking->boot();
        $locking->runAfterResponseInHandle();
        $locking->container()->instance(AnalyticsStore::class, new FailingStore());
        $this->logger->records = [];
        $locked = $locking->handle($this->request('/about'));

        $this->assertSame(200, $locked->getStatusCode());
        $this->assertSame((string) $first->getStatusCode(), (string) $locked->getStatusCode());
        $this->assertSame(array_keys($first->getHeaders()), array_keys($locked->getHeaders()));
        $this->assertStringContainsString('<h1>About</h1>', (string) $locked->getBody());
        $this->assertCount(1, $this->logger->records);
        $this->assertSame('warning', $this->logger->records[0][0]);
        $this->assertStringContainsString('RuntimeException', $this->logger->records[0][1]);
        $log = json_encode($this->logger->records, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::IP, $log);
        $this->assertStringNotContainsString(self::IP_HEX, $log);
        $this->assertStringNotContainsString('locked', $log, 'the exception\'s message is not logged');
    }

    #[RunInSeparateProcess]
    public function test_no_cookie_and_no_session_are_started(): void
    {
        // Sessions only under /admin, as on a site: on a public page the staff check must not start one.
        $this->auth(['/admin']);
        $this->counting();

        $response = $this->get('/about');

        $this->assertCount(1, $this->hits());
        $this->assertSame([], $response->getHeader('Set-Cookie'));
        $c = $this->app()->container();
        $this->assertTrue($c->bound(SessionInterface::class), 'the app has a session');
        $this->assertFalse($c->get(SessionInterface::class)->isStarted());
        $this->assertNotSame(PHP_SESSION_ACTIVE, session_status());
    }
}
