<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Script;

use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Preflow\Analytics\Script\ScriptTokens;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Nyholm\Psr7\Response;
use Preflow\Auth\Access\Access;
use Preflow\Auth\Access\PermissionResolver;
use Preflow\Auth\ArrayUser;
use Preflow\Auth\Authenticatable;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Core\Http\NonPublicPaths;
use Preflow\Core\Throttle\Throttle;
use Preflow\Testing\AuthTestHelpers;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

/**
 * The page script through the whole app: the tag analytics_script() prints, the signed
 * single-use token (also on pages the page cache serves), the beacon endpoint and what it may
 * write, and the same-site referrer flag.
 */
final class ScriptAppTest extends AnalyticsAppTestCase
{
    use AuthTestHelpers;
    use ChecksFrameBalance;

    private const string KEY = 'analytics-app-test-key-0123456789abcdef';
    private const string CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        // debug off: the page cache serves only then.
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Analytics', 'debug' => 0, 'engine' => 'twig', 'key' => '" . self::KEY . "', 'url' => 'https://example.test', 'timezone' => 'Europe/Zurich'];\n");
        $page = static fn (string $title, string $extra): string => '<html><head><title>' . $title . '</title>' . $extra . '</head><body><main><h1>' . $title . '</h1><p>Board games, explained.</p></main></body></html>';
        $this->write('app/pages/with.twig', $page('With', '{{ analytics_script() }}'));
        $this->write('app/pages/plain.twig', $page('Plain', ''));
        $this->write('config/page_cache.php', "<?php\nreturn ['enabled' => true, 'verify' => 'off'];\n");
        // The same page as the answer to a form post, on an excluded path and on a non-public one.
        $this->write('app/pages/form.twig', $page('Form', '{{ analytics_script() }}'));
        $this->write('app/pages/intern/with.twig', $page('Intern', '{{ analytics_script() }}'));
        $this->write('app/pages/admin/with.twig', $page('Admin', '{{ analytics_script() }}'));
        // Form posts in these tests need no CSRF token.
        $this->write('config/csrf.php', "<?php\nreturn ['exempt' => ['/form', '/force']];\n");
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
    }

    /** @var object{records: list<array{string, string}>} */
    private object $logger;

    /** The stored page body /fill fills in. */
    private string $fill = '';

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
        // /force and /intern/force (any method): a page that prints a token whatever WouldCount
        // says, so ScriptTokens holds a token issued by a request the observer does not count.
        // /fill: a stored page body (the test's $fill) filled in this request, as a cache hit does.
        // /form (POST): renders the page /form as the answer to a form post.
        $app->addMiddleware(new class($app, fn (): string => $this->fill) implements MiddlewareInterface {
            public function __construct(private readonly Application $app, private readonly \Closure $fill)
            {
            }

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $path = $request->getUri()->getPath();
                if ($path === '/fill') {
                    $values = $this->app->container()->get(\Preflow\Core\PageCache\PerRequestValues::class);

                    return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $values->fill(($this->fill)()));
                }
                if ($path === '/form' && $request->getMethod() === 'POST') {
                    return $handler->handle($request->withMethod('GET'));
                }
                if (in_array($path, ['/force', '/intern/force'], true)) {
                    $token = $this->app->container()->get(ScriptTokens::class)->issue();

                    return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<p data-analytics="' . $token . '">forced</p>');
                }

                return $handler->handle($request);
            }
        });
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(static fn (array $r): string => $r[1], array_filter($this->logger->records, static fn (array $r): bool => $r[0] === 'warning')));
    }

    /** @param array<string, mixed> $config */
    private function counting(array $config = ['script' => true], bool $throttleTable = true): Application
    {
        $this->analytics(['enabled' => true] + $config);
        $app = $this->app();
        $app->runAfterResponseInHandle();
        $this->migrate();
        // Core's throttle table, as `preflow migrate` makes it (the beacon is throttled per client).
        $pdo = new \PDO('sqlite:' . $this->dir . '/storage/app.sqlite');
        \Preflow\Data\Driver\SqliteDialect::prepare($pdo);
        foreach ($throttleTable ? glob(dirname(__DIR__, 3) . '/core/migrations/*preflow_throttle*.php') ?: [] : [] as $file) {
            (require $file)->up(new \Preflow\Data\Migration\Schema($pdo));
        }

        return $app;
    }

    /** @param array<string, string> $headers */
    private function get(string $path, array $headers = [], string $host = 'example.test'): ResponseInterface
    {
        return $this->app()->handle($this->request($path, $headers, $host));
    }

    /** @param array<string, string> $headers */
    private function request(string $path, array $headers = [], string $host = 'example.test', string $method = 'GET'): ServerRequestInterface
    {
        $headers += ['User-Agent' => self::CHROME, 'Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'de-CH,de;q=0.9'];
        $request = new ServerRequest($method, 'https://' . $host . $path, [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.4']);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /** @param array<string, mixed> $fields */
    private function beacon(array $fields, string $ip = '192.0.2.4'): ResponseInterface
    {
        $body = http_build_query($fields);
        $request = (new ServerRequest('POST', 'https://example.test/--p/e', [], null, '1.1', ['REMOTE_ADDR' => $ip]))
            ->withHeader('User-Agent', self::CHROME)
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded;charset=UTF-8')
            ->withHeader('Origin', 'https://example.test')
            ->withHeader('Sec-Fetch-Site', 'same-origin')
            ->withBody(Stream::create($body))
            ->withParsedBody($fields);

        return $this->app()->handle($request);
    }

    /** @return list<array<string, mixed>> */
    private function hits(): array
    {
        return $this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery('SELECT * FROM analytics_hits ORDER BY rowid');
    }

    private static function token(ResponseInterface $response): ?string
    {
        return preg_match('/data-analytics="([^"]*)"/', (string) $response->getBody(), $m) === 1 ? $m[1] : null;
    }

    private function idOf(string $token): string
    {
        $id = (new ScriptTokens(self::KEY, static fn (): int => time()))->verify($token);
        $this->assertIsString($id);

        return $id;
    }

    /** A token in the documented format: base64url(id . expiry BE) . '.' . base64url(hmac[0..16]). */
    private static function sign(string $id, int $expiry, string $key = self::KEY): string
    {
        $payload = hex2bin($id) . pack('N', $expiry);
        $b64 = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return $b64($payload) . '.' . $b64(substr(hash_hmac('sha256', 'analytics-script' . $payload, $key, true), 0, 16));
    }

    #[RunInSeparateProcess]
    public function test_script_tag_carries_nonce_and_token(): void
    {
        $this->counting();

        $response = $this->get('/with');
        $body = (string) $response->getBody();
        $this->assertSame(1, preg_match('#<script src="/--p/s\.js" nonce="([^"]+)" data-analytics="([A-Za-z0-9_.-]+)" data-hosts="example\.test" data-downloads="[a-z0-9 ]+" defer></script>#', $body, $m), $body);
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $response->getHeaderLine('Content-Security-Policy'), $csp));
        $this->assertSame($csp[1], $m[1], 'the CSP nonce');
        $this->assertSame($m[2], self::token($response));
        $this->idOf($m[2]);
    }

    #[RunInSeparateProcess]
    public function test_nothing_printed_when_script_off(): void
    {
        $this->counting(['script' => false]);

        $response = $this->get('/with');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('/--p/', (string) $response->getBody());
        $this->assertStringNotContainsString('data-analytics', (string) $response->getBody());
        $this->assertSame(404, $this->get('/--p/s.js')->getStatusCode(), 'no route');
        $this->assertNotContains('analytics_token', $this->app()->container()->get(\Preflow\Core\PageCache\PerRequestValues::class)->names());
        $this->assertSame([0], array_map('intval', array_column($this->hits(), 'script')));
    }

    #[RunInSeparateProcess]
    public function test_nothing_printed_when_analytics_off(): void
    {
        $this->analytics(['enabled' => false, 'script' => true]);

        $response = $this->get('/with');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('data-analytics', (string) $response->getBody());
        $this->assertSame(404, $this->get('/--p/s.js')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_page_with_script_is_recorded_with_script_and_token_id(): void
    {
        $this->counting();

        $token = (string) self::token($this->get('/with'));
        $hits = $this->hits();
        $this->assertCount(1, $hits);
        $this->assertSame($this->idOf($token), $hits[0]['id']);
        $this->assertSame(1, (int) $hits[0]['script']);
        $this->assertNull($hits[0]['left_ms']);
    }

    #[RunInSeparateProcess]
    public function test_page_without_script_is_recorded_without_script(): void
    {
        $this->counting();

        // A miss is stored (toPlaceholders() asks every value, so a token is issued that nobody printed).
        $this->assertSame('miss', $this->get('/plain')->getHeaderLine('X-Page-Cache'));
        $this->assertSame('hit', $this->get('/plain')->getHeaderLine('X-Page-Cache'));
        $hits = $this->hits();
        $this->assertCount(2, $hits);
        $this->assertSame([0, 0], array_map('intval', array_column($hits, 'script')));
    }

    #[RunInSeparateProcess]
    public function test_token_never_leaks_to_the_next_request(): void
    {
        $this->counting();

        $token = (string) self::token($this->get('/with'));
        $b = $this->get('/plain');
        $this->assertStringNotContainsString($token, (string) $b->getBody());
        $hits = $this->hits();
        $this->assertCount(2, $hits);
        $this->assertSame(0, (int) $hits[1]['script']);
        $this->assertNotSame($this->idOf($token), $hits[1]['id']);
        $this->assertNull($this->app()->container()->get(ScriptTokens::class)->current(), 'nothing held after the request');
    }

    #[RunInSeparateProcess]
    public function test_cached_page_gets_a_fresh_token_per_hit(): void
    {
        $this->counting();

        $first = $this->get('/with');
        $second = $this->get('/with');
        $this->assertSame('miss', $first->getHeaderLine('X-Page-Cache'));
        $this->assertSame('hit', $second->getHeaderLine('X-Page-Cache'));
        $one = (string) self::token($first);
        $two = (string) self::token($second);
        $this->assertNotSame('', $two);
        $this->assertNotSame($one, $two);

        $stored = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . '/storage/cache/pages', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $stored .= (string) file_get_contents($file->getPathname());
        }
        $this->assertStringContainsString('<!--pc:v:analytics_token:', $stored, 'the token is a placeholder in the stored page');
        $this->assertStringNotContainsString($one, $stored);
        $this->assertStringNotContainsString($two, $stored);
        $this->assertStringNotContainsString(explode('.', $one)[0], $stored);

        $hits = $this->hits();
        $this->assertSame([$this->idOf($one), $this->idOf($two)], array_column($hits, 'id'));
        $this->assertSame([1, 1], array_map('intval', array_column($hits, 'script')));
    }

    #[RunInSeparateProcess]
    public function test_a_verified_page_is_still_stored(): void
    {
        // The second render (another visitor, same request) prints the same token, so both renders
        // match once the values are placeholders, and the page is stored.
        $this->write('config/page_cache.php', "<?php\nreturn ['enabled' => true, 'verify' => 'always'];\n");
        $this->counting();

        $first = $this->get('/with');
        $second = $this->get('/with');
        $this->assertSame(['miss', 'hit'], [$first->getHeaderLine('X-Page-Cache'), $second->getHeaderLine('X-Page-Cache')]);
        $this->assertNotSame(self::token($first), self::token($second));
        $this->assertSame([$this->idOf((string) self::token($first)), $this->idOf((string) self::token($second))], array_column($this->hits(), 'id'));
    }

    #[RunInSeparateProcess]
    public function test_beacon_answers_204_and_writes_once(): void
    {
        $this->counting();
        $token = (string) self::token($this->get('/with'));

        $response = $this->beacon(['t' => $token, 'left' => '4200', 'engaged' => '1']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
        $row = $this->hits()[0];
        $this->assertSame([4200, 1], [(int) $row['left_ms'], (int) $row['engaged']]);

        $replay = $this->beacon(['t' => $token, 'left' => '9000', 'engaged' => '0']);
        $this->assertSame(204, $replay->getStatusCode());
        $this->assertSame('', (string) $replay->getBody());
        $after = $this->hits()[0];
        $this->assertSame([4200, 1], [(int) $after['left_ms'], (int) $after['engaged']], 'single use');
        unset($row['left_ms'], $row['engaged'], $after['left_ms'], $after['engaged']);
        $this->assertSame($row, $after, 'nothing else of the row changes');
        $this->assertCount(1, $this->hits(), 'the beacon is not counted');
    }

    #[RunInSeparateProcess]
    public function test_beacon_answers_204_for_forged_expired_and_garbage(): void
    {
        $this->counting();
        $token = (string) self::token($this->get('/with'));
        $id = $this->idOf($token);
        $before = $this->hits();
        [$payload, $sig] = explode('.', $token);

        $answers = [];
        foreach ([
            'other key' => ['t' => self::sign($id, time() + 600, 'another-key-for-another-site-0123456789'), 'left' => '10', 'engaged' => '1'],
            'expired' => ['t' => self::sign($id, time() - 1), 'left' => '10', 'engaged' => '1'],
            'flipped signature' => ['t' => $payload . '.' . strrev($sig), 'left' => '10', 'engaged' => '1'],
            'id of an unknown row' => ['t' => self::sign(bin2hex(random_bytes(16)), time() + 600), 'left' => '10', 'engaged' => '1'],
            'garbage' => ['t' => "<script>\0", 'left' => 'x', 'engaged' => 'yes'],
            'no token' => ['left' => '10'],
            'array token' => ['t' => [$token], 'left' => '10', 'engaged' => '1'],
            'empty' => [],
        ] as $case => $fields) {
            $response = $this->beacon($fields);
            $answers[$case] = [$response->getStatusCode(), (string) $response->getBody(), $response->getHeaderLine('Cache-Control'), $response->getHeaderLine('Content-Type')];
        }
        $valid = $this->beacon(['t' => $token, 'left' => '10', 'engaged' => '1']);
        $expected = [$valid->getStatusCode(), (string) $valid->getBody(), $valid->getHeaderLine('Cache-Control'), $valid->getHeaderLine('Content-Type')];

        $this->assertSame(204, $expected[0]);
        foreach ($answers as $case => $answer) {
            $this->assertSame($expected, $answer, $case);
        }
        $after = $this->hits();
        $this->assertSame(10, (int) $after[0]['left_ms'], 'only the valid one wrote');
        $before[0]['left_ms'] = $after[0]['left_ms'];
        $before[0]['engaged'] = $after[0]['engaged'];
        $this->assertSame($before, $after);
    }

    #[RunInSeparateProcess]
    public function test_beacon_to_a_row_without_script_writes_nothing(): void
    {
        $this->counting();
        $this->get('/plain');
        $id = (string) $this->hits()[0]['id'];

        $this->assertSame(204, $this->beacon(['t' => self::sign($id, time() + 600), 'left' => '10', 'engaged' => '1'])->getStatusCode());
        $this->assertNull($this->hits()[0]['left_ms']);
    }

    #[RunInSeparateProcess]
    public function test_beacon_left_is_clamped_to_30_minutes(): void
    {
        $this->counting();
        $long = (string) self::token($this->get('/with'));
        $negative = (string) self::token($this->get('/with'));
        $fraction = (string) self::token($this->get('/with'));

        $this->beacon(['t' => $long, 'left' => '99999999999', 'engaged' => '0']);
        $this->beacon(['t' => $negative, 'left' => '-5', 'engaged' => 'true']);
        $this->beacon(['t' => $fraction, 'left' => '1234.7', 'engaged' => '1']);

        $hits = $this->hits();
        $this->assertSame([1800000, 0, 1234], array_map('intval', array_column($hits, 'left_ms')));
        $this->assertSame([0, 0, 1], array_map('intval', array_column($hits, 'engaged')), "only '1' is engaged");
    }

    #[RunInSeparateProcess]
    public function test_beacon_over_the_throttle_is_dropped(): void
    {
        $this->counting();
        $token = (string) self::token($this->get('/with'));
        $throttle = $this->app()->container()->get(Throttle::class);
        $request = new ServerRequest('POST', 'https://example.test/--p/e', [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.4']);
        for ($i = 0; $i < 120; $i++) {
            $throttle->hit('analytics.beacon', $throttle->client($request), 60);
        }

        $response = $this->beacon(['t' => $token, 'left' => '10', 'engaged' => '1']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($this->hits()[0]['left_ms'], 'dropped');
        // Another client is not held back.
        $this->beacon(['t' => $token, 'left' => '10', 'engaged' => '1'], '198.51.100.9');
        $this->assertSame(10, (int) $this->hits()[0]['left_ms']);
    }

    #[RunInSeparateProcess]
    public function test_beacon_and_script_paths_are_never_counted(): void
    {
        $this->counting();

        $this->assertSame(200, $this->get('/--p/s.js')->getStatusCode());
        $this->beacon(['t' => 'x']);
        $this->get('/--p/e');
        $this->get('/--p/anything');
        $this->assertSame([], $this->hits());
        $this->assertTrue($this->app()->container()->get(\Preflow\Core\Http\NonPublicPaths::class)->matches('/--p/e'));
    }

    #[RunInSeparateProcess]
    public function test_script_js_is_served_under_1536_bytes(): void
    {
        $this->counting();

        $response = $this->get('/--p/s.js');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/javascript; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('public, max-age=86400', $response->getHeaderLine('Cache-Control'));
        $file = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/script.js');
        $this->assertSame($file, (string) $response->getBody());
        $this->assertLessThanOrEqual(1536, strlen($file));
        $this->assertSame([], $response->getHeader('Set-Cookie'));
    }

    #[RunInSeparateProcess]
    public function test_script_and_beacon_answer_on_the_configured_path_only(): void
    {
        $this->counting();
        $this->assertSame(200, $this->get('/--p/s.js')->getStatusCode());
        $this->assertSame(404, $this->get('/--analytics/script.js')->getStatusCode());
        $this->assertSame(404, $this->get('/--p/script.js')->getStatusCode());
        $this->assertSame(404, $this->get('/--stats/s.js')->getStatusCode());
        $this->assertSame(204, $this->beacon(['t' => 'x'])->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_a_custom_script_path_replaces_the_default(): void
    {
        $this->counting(['script' => true, 'script_path' => '/--stats']);
        $this->assertSame(200, $this->get('/--stats/s.js')->getStatusCode());
        $this->assertSame(404, $this->get('/--p/s.js')->getStatusCode());
        $this->assertStringContainsString('<script src="/--stats/s.js"', (string) $this->get('/with')->getBody());
        $this->get('/--stats/anything');
        $this->assertSame([], array_filter(array_column($this->hits(), 'path'), static fn (string $p): bool => str_starts_with($p, '/--stats')), 'never counted');
        $this->assertTrue($this->app()->container()->get(NonPublicPaths::class)->matches('/--stats/e'));
        $this->assertFalse($this->app()->container()->get(NonPublicPaths::class)->matches('/--p/e'));
    }

    #[RunInSeparateProcess]
    public function test_invalid_script_path_is_rejected(): void
    {
        foreach (['/p', '/--', '/--P', '/--a/b', '/--a.b', '--p', '/--p/', '/-p', "/--p\n"] as $path) {
            try {
                \Preflow\Analytics\AnalyticsConfig::from(['script_path' => $path], '/x');
                $this->fail("'{$path}' was accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('script_path', $e->getMessage());
            }
        }
        $this->assertSame('/--a-b-1', \Preflow\Analytics\AnalyticsConfig::from(['script_path' => '/--a-b-1'], '/x')->scriptPath);
        $this->analytics(['enabled' => true, 'script' => true, 'script_path' => '/nope']);
        $this->expectException(\InvalidArgumentException::class);
        $this->app();
    }

    #[RunInSeparateProcess]
    public function test_tag_carries_hosts_and_downloads(): void
    {
        $this->counting();
        $body = (string) $this->get('/with', host: 'WWW.Example.test')->getBody();
        $this->assertStringContainsString('data-hosts="www.example.test example.test"', $body, 'the request host and the site URL host, lower case');
        $this->assertStringContainsString('data-downloads="pdf zip docx xlsx pptx odt ods csv dmg exe pkg mp3 mp4"', $body);

        $this->assertStringContainsString('data-hosts="example.test"', (string) $this->get('/with')->getBody(), 'deduplicated');
    }

    #[RunInSeparateProcess]
    public function test_download_extensions_are_configurable(): void
    {
        $this->counting(['script' => true, 'download_extensions' => ['PDF', '.epub']]);
        $this->assertStringContainsString('data-downloads="pdf epub"', (string) $this->get('/with')->getBody());

        // A trailing newline (a value read from a file) is no extension: it would end up in the tag.
        foreach (["pdf\n", 'p.df', 'p df', '', str_repeat('a', 11)] as $extension) {
            try {
                \Preflow\Analytics\AnalyticsConfig::from(['download_extensions' => [$extension]], '/x');
                $this->fail(json_encode($extension) . ' was accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('download_extensions', $e->getMessage());
            }
        }
    }

    #[RunInSeparateProcess]
    public function test_outbound_and_download_events_are_recorded(): void
    {
        $this->counting();
        $token = (string) self::token($this->get('/with'));

        foreach ([['outbound', 'other.example/a/b?x=1#y'], ['download', 'example.test/files/r.pdf'], ['outbound', 'e.test/' . str_repeat('x', 300)]] as [$ev, $url]) {
            $response = $this->beacon(['t' => $token, 'ev' => $ev, 'url' => $url]);
            $this->assertSame(204, $response->getStatusCode());
            $this->assertSame('', (string) $response->getBody());
        }
        $rows = $this->events();
        $this->assertSame(['outbound', 'download', 'outbound'], array_column($rows, 'name'));
        $this->assertSame(['other.example/a/b', 'example.test/files/r.pdf'], [json_decode((string) $rows[0]['props'], true)['url'], json_decode((string) $rows[1]['props'], true)['url']]);
        $this->assertSame(200, strlen(json_decode((string) $rows[2]['props'], true)['url']));
        $this->assertCount(1, $this->hits(), 'events are not counted as page views');
    }

    #[RunInSeparateProcess]
    public function test_event_cap_final_day_and_forged_token_answer_the_same(): void
    {
        $this->counting();
        $token = (string) self::token($this->get('/with'));
        $id = $this->idOf($token);

        $answers = [];
        for ($i = 1; $i <= 21; $i++) {
            $r = $this->beacon(['t' => $token, 'ev' => 'outbound', 'url' => 'o.test/' . $i]);
            $answers['event ' . $i] = [$r->getStatusCode(), (string) $r->getBody(), $r->getHeaderLine('Cache-Control')];
        }
        $this->assertCount(20, $this->events(), 'the 21st is not written');

        // A final day writes nothing more.
        $this->app()->container()->get(SqlAnalyticsStore::class)->finalise((string) $this->hits()[0]['day']);
        $before = count($this->events());
        $r = $this->beacon(['t' => $token, 'ev' => 'download', 'url' => 'example.test/a.pdf']);
        $answers['final day'] = [$r->getStatusCode(), (string) $r->getBody(), $r->getHeaderLine('Cache-Control')];
        $this->assertSame($before, count($this->events()));

        // Forged tokens and bad fields write nothing.
        foreach ([
            'forged' => ['t' => self::sign($id, time() + 600, 'another-key-for-another-site-0123456789'), 'ev' => 'outbound', 'url' => 'o.test/x'],
            'unknown row' => ['t' => self::sign(bin2hex(random_bytes(16)), time() + 600), 'ev' => 'outbound', 'url' => 'o.test/x'],
            'other ev' => ['t' => $token, 'ev' => 'purchase', 'url' => 'o.test/x'],
            'no url' => ['t' => $token, 'ev' => 'outbound'],
            'array url' => ['t' => $token, 'ev' => 'outbound', 'url' => ['a']],
        ] as $case => $fields) {
            $r = $this->beacon($fields);
            $answers[$case] = [$r->getStatusCode(), (string) $r->getBody(), $r->getHeaderLine('Cache-Control')];
        }
        $this->assertSame($before, count($this->events()));
        $this->assertSame([[204, '', 'no-store']], array_values(array_unique($answers, SORT_REGULAR)));
    }

    #[RunInSeparateProcess]
    public function test_left_beacon_still_works_after_events(): void
    {
        $this->counting();
        $token = (string) self::token($this->get('/with'));
        $this->beacon(['t' => $token, 'ev' => 'outbound', 'url' => 'o.test/x']);
        $this->beacon(['t' => $token, 'left' => '4200', 'engaged' => '1']);
        $this->beacon(['t' => $token, 'ev' => 'download', 'url' => 'example.test/a.pdf']);

        $this->assertSame([4200, 1], [(int) $this->hits()[0]['left_ms'], (int) $this->hits()[0]['engaged']]);
        $this->assertSame(['outbound', 'download'], array_column($this->events(), 'name'));
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        return $this->app()->container()->get(SqlAnalyticsStore::class)->db()->rawQuery('SELECT * FROM analytics_events ORDER BY rowid');
    }

    #[RunInSeparateProcess]
    public function test_same_site_referrer_is_recorded(): void
    {
        $this->counting();

        $this->get('/plain', ['Referer' => 'https://example.test/other']);
        $this->get('/plain', ['Referer' => 'https://EXAMPLE.test/']);
        // Another host of this site (an alias) linked from the site URL's host: still this site.
        $this->get('/plain', ['Referer' => 'https://example.test/x'], 'alias.example.test');
        $this->get('/plain', ['Referer' => 'https://alias.example.test/x'], 'alias.example.test');
        $this->get('/plain', ['Referer' => 'https://news.example.org/story']);
        $this->get('/plain', ['Referer' => 'android-app://example.test']);
        $this->get('/plain', ['Referer' => 'http:///broken']);
        $this->get('/plain');

        $hits = $this->hits();
        $this->assertSame([1, 1, 1, 1, 0, 0, 0, 0], array_map('intval', array_column($hits, 'same_site_ref')));
        $this->assertSame([null, null, 'example.test/x', null, 'news.example.org/story', null, null, null], array_column($hits, 'referrer'), 'the stored referrer keeps its rule: other hosts only');
    }

    /** preflow/auth with a staff guard and a members guard (config/auth.php); sessions only under /admin. */
    private function auth(): void
    {
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => [
                'session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'users', 'population' => 'staff'],
                'members' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'users', 'population' => 'members'],
            ],
            'providers' => ['users' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => []]],
            'session' => ['cookie' => 'analytics_test', 'secure' => false, 'paths' => ['/admin']],
        ], true) . ";\n");
    }

    private function staffMayDoAnything(Application $app): ArrayUser
    {
        $app->container()->get(Access::class)->setResolver(new class implements PermissionResolver {
            public function allows(Authenticatable $user, string $population, string $permission, ?object $subject): bool
            {
                return $population === 'staff';
            }
        });

        return new ArrayUser('staff@example.test', 'staff@example.test', '', []);
    }

    #[RunInSeparateProcess]
    public function test_no_tag_where_the_request_would_not_be_counted(): void
    {
        $this->counting(['script' => true, 'exclude_paths' => ['/intern']]);

        $post = $this->app()->handle($this->request('/form', [], 'example.test', 'POST'));
        $this->assertSame(200, $post->getStatusCode(), 'the form post re-renders the page');
        $this->assertStringContainsString('<h1>Form</h1>', (string) $post->getBody());
        foreach (['POST re-render' => $post, 'excluded path' => $this->get('/intern/with'), 'non-public path' => $this->get('/admin/with')] as $case => $response) {
            $this->assertSame(200, $response->getStatusCode(), $case);
            $this->assertStringNotContainsString('data-analytics', (string) $response->getBody(), $case);
        }
        $this->assertSame([], $this->hits());
        $this->assertNotNull(self::token($this->get('/with')), 'the counted page still gets one');
    }

    #[RunInSeparateProcess]
    public function test_no_tag_for_a_left_out_staff_member(): void
    {
        $this->auth();
        $app = $this->counting();
        $staff = $this->staffMayDoAnything($app);

        $response = $app->handle($this->actingAs($staff, $this->request('/with'), 'session'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('data-analytics', (string) $response->getBody());
        $this->assertSame([], $this->hits());
    }

    #[RunInSeparateProcess]
    public function test_no_tag_for_anyone_signed_in_with_exclude_signed_in(): void
    {
        $this->auth();
        $app = $this->counting(['script' => true, 'exclude_signed_in' => true]);

        $member = new ArrayUser('member@example.test', 'member@example.test', '', []);
        $response = $app->handle($this->actingAs($member, $this->request('/with'), 'members'));
        $this->assertStringNotContainsString('data-analytics', (string) $response->getBody());
        $this->assertSame([], $this->hits());
    }

    #[RunInSeparateProcess]
    public function test_a_cached_hit_for_a_left_out_visitor_gets_no_token(): void
    {
        $this->auth();
        $app = $this->counting();
        $staff = $this->staffMayDoAnything($app);

        $guest = $this->get('/with');
        $this->assertSame('miss', $guest->getHeaderLine('X-Page-Cache'));
        $this->assertNotNull(self::token($guest));
        // The page cache passes a signed-in request by (session cookie, Authorization), so a
        // left-out visitor rarely meets a stored page; when one does, the hit fills the stored
        // page in that visitor's request. /fill does exactly that with the stored /with.
        $stored = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . '/storage/cache/pages', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('#<html>.*</html>#s', (string) file_get_contents($file->getPathname()), $m) === 1) {
                $stored = $m[0];
            }
        }
        $this->assertStringContainsString('<!--pc:v:analytics_token:', $stored);
        $this->fill = $stored;

        $response = $app->handle($this->actingAs($staff, $this->request('/fill'), 'session'));
        $this->assertStringContainsString('<h1>With</h1>', (string) $response->getBody());
        $this->assertStringNotContainsString('<!--pc:v:', (string) $response->getBody());
        $this->assertSame('', self::token($response), 'no token: the script stays idle');
        $this->assertNull($app->container()->get(ScriptTokens::class)->current(), 'none issued');

        // The same stored page filled for a guest gets a fresh token.
        $this->assertNotSame('', (string) self::token($this->get('/fill')));
    }

    #[RunInSeparateProcess]
    public function test_a_request_that_is_not_counted_never_hands_its_token_to_the_next(): void
    {
        // The observer takes the token first, before it decides whether to count: a POST and an
        // excluded path are not counted, and their token must still go.
        $this->counting(['script' => true, 'exclude_paths' => ['/intern']]);

        foreach (['POST' => '/force', 'GET' => '/intern/force'] as $method => $path) {
            $held = self::token($this->app()->handle($this->request($path, [], 'example.test', $method)));
            $this->assertIsString($held, "{$method} {$path} printed a token");
            $this->assertNotSame('', $held);

            $next = (string) self::token($this->get('/with'));
            $this->assertNotSame($held, $next, "{$method} {$path}: the next request gets its own token");
            $hits = $this->hits();
            $last = $hits[count($hits) - 1];
            $this->assertSame('/with', $last['path']);
            $this->assertNotSame($this->idOf($held), $last['id'], "{$method} {$path}: the row never takes its id");
            $this->assertSame($this->idOf($next), $last['id']);
        }
        $this->assertCount(2, $this->hits(), 'neither forced request was counted');
    }

    #[RunInSeparateProcess]
    public function test_a_failing_beacon_warns_once_with_the_class_only(): void
    {
        $this->counting(throttleTable: false);
        $token = (string) self::token($this->get('/with'));

        $this->assertSame(204, $this->beacon(['t' => $token, 'left' => '10', 'engaged' => '1'])->getStatusCode());
        $this->assertSame(204, $this->beacon(['t' => $token, 'left' => '20', 'engaged' => '1'])->getStatusCode());
        $this->assertNull($this->hits()[0]['left_ms'], 'dropped');
        $warnings = $this->warnings();
        $this->assertCount(1, $warnings, 'once per process');
        $this->assertMatchesRegularExpression('/^Analytics dropped a page script beacon \([A-Za-z\\\\]+\); further beacon failures are not logged\.$/', $warnings[0]);
        $log = (string) json_encode($this->logger->records);
        $this->assertStringNotContainsString(explode('.', $token)[0], $log);
        $this->assertStringNotContainsString($this->idOf($token), $log);
    }
}
