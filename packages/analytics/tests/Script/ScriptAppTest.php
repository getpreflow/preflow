<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Script;

use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Preflow\Analytics\Script\ScriptTokens;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Core\Application;
use Preflow\Core\Throttle\Throttle;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The page script through the whole app: the tag analytics_script() prints, the signed
 * single-use token (also on pages the page cache serves), the beacon endpoint and what it may
 * write, and the same-site referrer flag.
 */
final class ScriptAppTest extends AnalyticsAppTestCase
{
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
    }

    protected function beforeBoot(Application $app): void
    {
        $app->setRunningInConsole(false);
    }

    /** @param array<string, mixed> $config */
    private function counting(array $config = ['script' => true]): Application
    {
        $this->analytics(['enabled' => true] + $config);
        $app = $this->app();
        $app->runAfterResponseInHandle();
        $this->migrate();
        // Core's throttle table, as `preflow migrate` makes it (the beacon is throttled per client).
        $pdo = new \PDO('sqlite:' . $this->dir . '/storage/app.sqlite');
        \Preflow\Data\Driver\SqliteDialect::prepare($pdo);
        foreach (glob(dirname(__DIR__, 3) . '/core/migrations/*preflow_throttle*.php') ?: [] as $file) {
            (require $file)->up(new \Preflow\Data\Migration\Schema($pdo));
        }

        return $app;
    }

    /** @param array<string, string> $headers */
    private function get(string $path, array $headers = [], string $host = 'example.test'): ResponseInterface
    {
        $headers += ['User-Agent' => self::CHROME, 'Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'de-CH,de;q=0.9'];
        $request = new ServerRequest('GET', 'https://' . $host . $path, [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.4']);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->handle($request);
    }

    /** @param array<string, mixed> $fields */
    private function beacon(array $fields, string $ip = '192.0.2.4'): ResponseInterface
    {
        $body = http_build_query($fields);
        $request = (new ServerRequest('POST', 'https://example.test/--analytics/event', [], null, '1.1', ['REMOTE_ADDR' => $ip]))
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
        $this->assertSame(1, preg_match('#<script src="/--analytics/script\.js" nonce="([^"]+)" data-analytics="([A-Za-z0-9_.-]+)" defer></script>#', $body, $m), $body);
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
        $this->assertStringNotContainsString('/--analytics/', (string) $response->getBody());
        $this->assertStringNotContainsString('data-analytics', (string) $response->getBody());
        $this->assertSame(404, $this->get('/--analytics/script.js')->getStatusCode(), 'no route');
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
        $this->assertSame(404, $this->get('/--analytics/script.js')->getStatusCode());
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
        $request = new ServerRequest('POST', 'https://example.test/--analytics/event', [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.4']);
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

        $this->assertSame(200, $this->get('/--analytics/script.js')->getStatusCode());
        $this->beacon(['t' => 'x']);
        $this->get('/--analytics/event');
        $this->get('/--analytics/anything');
        $this->assertSame([], $this->hits());
        $this->assertTrue($this->app()->container()->get(\Preflow\Core\Http\NonPublicPaths::class)->matches('/--analytics/event'));
    }

    #[RunInSeparateProcess]
    public function test_script_js_is_served_under_1_kb(): void
    {
        $this->counting();

        $response = $this->get('/--analytics/script.js');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/javascript; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('public, max-age=86400', $response->getHeaderLine('Cache-Control'));
        $file = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/script.js');
        $this->assertSame($file, (string) $response->getBody());
        $this->assertLessThan(1024, strlen($file));
        $this->assertSame([], $response->getHeader('Set-Cookie'));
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
}
