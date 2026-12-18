<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Http;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Preflow\Analytics\AnalyticsReader;
use Preflow\Analytics\Behaviour\SignalGroups;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Auth\Access\Access;
use Preflow\Auth\Access\PermissionResolver;
use Preflow\Auth\ArrayUser;
use Preflow\Auth\Authenticatable;
use Preflow\Core\Application;
use Preflow\Testing\AuthTestHelpers;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;

/** The stats over REST, under the first API prefix, for whoever holds analytics.view. */
final class AnalyticsApiTest extends AnalyticsAppTestCase
{
    use AuthTestHelpers;
    use ChecksFrameBalance;

    private const string FROM = '2026-01-10';
    private const string TO = '2026-01-11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => [
                'session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'users', 'population' => 'staff'],
            ],
            'providers' => ['users' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => []]],
            'session' => ['cookie' => 'analytics_test', 'secure' => false],
        ], true) . ";\n");
    }

    protected function beforeBoot(Application $app): void
    {
        $app->setRunningInConsole(false);
    }

    /** Analytics on, its tables made, and a resolver that grants analytics.view to viewer@ only. */
    private function on(): Application
    {
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich']);
        $app = $this->app();
        $this->migrate();
        $app->container()->get(Access::class)->setResolver(new class implements PermissionResolver {
            public function allows(Authenticatable $user, string $population, string $permission, ?object $subject): bool
            {
                return $permission !== 'analytics.view' || $user->getAuthId() === 'viewer@example.test';
            }
        });

        return $app;
    }

    private function get(string $pathAndQuery, ?string $as = null, ?Application $app = null): ResponseInterface
    {
        $request = new ServerRequest('GET', 'https://example.test' . $pathAndQuery, ['Accept' => 'application/json']);
        $parts = parse_url('https://example.test' . $pathAndQuery);
        parse_str($parts['query'] ?? '', $query);
        $request = $request->withQueryParams($query);
        if ($as !== null) {
            $request = $this->actingAs(new ArrayUser($as, $as, '', []), $request, 'session');
        }

        return ($app ?? $this->app())->handle($request);
    }

    /** @return array<string, mixed> */
    private static function json(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    #[RunInSeparateProcess]
    public function test_each_route_answers_the_reader_json_for_analytics_view(): void
    {
        $app = $this->on();
        $this->hitAt('2026-01-10 10:00');
        $this->hitAt('2026-01-11 10:00', '203.0.113.9');
        $reader = $app->container()->get(AnalyticsReader::class);
        $range = '?from=' . self::FROM . '&to=' . self::TO;
        $period = ['period' => ['from' => self::FROM, 'to' => self::TO]];
        $perDay = ['visitors_counted_per_day' => true, 'note' => AnalyticsReader::NOTE];

        $routes = [
            '/api/analytics/summary' . $range => [$reader->summary(self::FROM, self::TO), null],
            '/api/analytics/overview' . $range => [$reader->overview(self::FROM, self::TO), null],
            '/api/analytics/timeline' . $range => [$reader->timeline(self::FROM, self::TO), $period],
            '/api/analytics/pages' . $range => [$reader->topPages(self::FROM, self::TO), $period + $perDay],
            '/api/analytics/pages' . $range . '&class=ai&family=OpenAI&limit=5&offset=1' => [$reader->topPages(self::FROM, self::TO, 'ai', 'OpenAI', 5, 1), $period + $perDay],
            '/api/analytics/ai' . $range => [$reader->aiAgents(self::FROM, self::TO), $period],
            '/api/analytics/bots' . $range . '&limit=3' => [$reader->bots(self::FROM, self::TO, 3), $period],
            '/api/analytics/not-found' . $range => [$reader->notFound(self::FROM, self::TO), $period + $perDay],
            '/api/analytics/suspected' . $range => [$reader->suspectedReasons(self::FROM, self::TO), $period],
        ];
        foreach ($routes as $path => [$data, $meta]) {
            $response = $this->get($path, 'viewer@example.test');
            $this->assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getBody());
            $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'), $path);
            $expected = ['data' => $data] + ($meta === null ? [] : ['meta' => $meta]);
            $this->assertSame(json_encode($expected), json_encode(self::json($response)), $path);
        }
        $this->assertSame(2, self::json($this->get('/api/analytics/summary' . $range, 'viewer@example.test'))['data']['totals']['visitor']['visitors']);
        $overview = self::json($this->get('/api/analytics/overview' . $range, 'viewer@example.test'))['data'];
        $this->assertSame(2, $overview['summary']['totals']['visitor']['visitors']);
        $this->assertSame([self::FROM, self::TO], array_column($overview['timeline'], 'day'));
        $this->assertSame(['2026-01-08', '2026-01-09'], array_column($overview['previous_timeline'], 'day'));

        // Without from and to: the last 30 days ending today.
        $summary = self::json($this->get('/api/analytics/summary', 'viewer@example.test'))['data'];
        [$from, $to] = $reader->range(null, null);
        $this->assertSame(['from' => $from, 'to' => $to], $summary['period']);
    }

    #[RunInSeparateProcess]
    public function test_suspected_route_answers_the_reader(): void
    {
        $app = $this->on();
        $range = '?from=' . self::FROM . '&to=' . self::TO;

        $data = self::json($this->get('/api/analytics/suspected' . $range, 'viewer@example.test'))['data'];

        $this->assertSame(array_keys(SignalGroups::GROUPS), array_keys($data));
        $this->assertSame($app->container()->get(AnalyticsReader::class)->suspectedReasons(self::FROM, self::TO), $data);
    }

    #[RunInSeparateProcess]
    public function test_summary_carries_engagement(): void
    {
        $this->on();
        $this->hitAt('2026-01-10 10:00');

        $data = self::json($this->get('/api/analytics/summary?from=' . self::FROM . '&to=' . self::TO, 'viewer@example.test'))['data'];

        $this->assertArrayHasKey('engagement', $data);
        $this->assertNull($data['engagement']);
        $this->assertArrayHasKey('previous_engagement', $data);
    }

    #[RunInSeparateProcess]
    public function test_suspected_route_needs_analytics_view(): void
    {
        $this->on();

        $this->assertSame(401, $this->get('/api/analytics/suspected')->getStatusCode());
        $this->assertSame(403, $this->get('/api/analytics/suspected', 'editor@example.test')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_entry_pages_route(): void
    {
        $app = $this->on();
        $this->hitAt('2026-01-10 10:00');
        $this->hitAt('2026-01-11 10:00', '203.0.113.9');
        $reader = $app->container()->get(AnalyticsReader::class);
        $range = '?from=' . self::FROM . '&to=' . self::TO;
        // Entry and exit pages count visits, not visitors: no per-day note. Devices count visitors.
        $visits = ['period' => ['from' => self::FROM, 'to' => self::TO]];
        $meta = $visits + ['visitors_counted_per_day' => true, 'note' => AnalyticsReader::NOTE];

        $routes = [
            '/api/analytics/entry-pages' . $range => [$reader->entryPages(self::FROM, self::TO), $visits],
            '/api/analytics/entry-pages' . $range . '&limit=1&offset=1' => [$reader->entryPages(self::FROM, self::TO, 1, 1), $visits],
            '/api/analytics/exit-pages' . $range => [$reader->exitPages(self::FROM, self::TO), $visits],
            '/api/analytics/devices' . $range => [$reader->devices(self::FROM, self::TO), $meta],
            '/api/analytics/devices' . $range . '&dimension=browser&limit=1' => [$reader->devices(self::FROM, self::TO, 'browser', 1), $meta],
        ];
        foreach ($routes as $path => [$data, $expectedMeta]) {
            $response = $this->get($path, 'viewer@example.test');
            $this->assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getBody());
            $this->assertSame(json_encode(['data' => $data, 'meta' => $expectedMeta]), json_encode(self::json($response)), $path);
        }
        $this->assertSame(2, self::json($this->get('/api/analytics/entry-pages' . $range, 'viewer@example.test'))['data'][0]['visits']);
    }

    #[RunInSeparateProcess]
    public function test_devices_route_refuses_an_unknown_dimension_with_422(): void
    {
        $this->on();
        $response = $this->get('/api/analytics/devices?dimension=screen', 'viewer@example.test');
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('dimension must be one of device, browser, os; "screen" is not.', self::json($response)['message']);
        $this->assertSame(422, $this->get('/api/analytics/entry-pages?limit=0', 'viewer@example.test')->getStatusCode());
        $this->assertSame(422, $this->get('/api/analytics/exit-pages?offset=-1', 'viewer@example.test')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_source_event_and_country_routes_answer_the_reader(): void
    {
        $app = $this->on();
        $this->hitAt('2026-01-10 10:00');
        $this->hitAt('2026-01-11 10:00', '203.0.113.9');
        $reader = $app->container()->get(AnalyticsReader::class);
        $range = '?from=' . self::FROM . '&to=' . self::TO;
        $visits = ['period' => ['from' => self::FROM, 'to' => self::TO]];
        $meta = $visits + ['visitors_counted_per_day' => true, 'note' => AnalyticsReader::NOTE];

        $routes = [
            '/api/analytics/sources' . $range => [$reader->sources(self::FROM, self::TO), $meta],
            '/api/analytics/sources' . $range . '&limit=1&offset=1' => [$reader->sources(self::FROM, self::TO, 1, 1), $meta],
            '/api/analytics/referrers' . $range => [$reader->referrers(self::FROM, self::TO), $meta],
            '/api/analytics/campaigns' . $range => [$reader->campaigns(self::FROM, self::TO), $meta],
            '/api/analytics/campaigns' . $range . '&dimension=utm_term' => [$reader->campaigns(self::FROM, self::TO, 'utm_term'), $meta],
            '/api/analytics/countries' . $range . '&limit=5' => [$reader->countries(self::FROM, self::TO, 5), $meta],
            '/api/analytics/events' . $range => [$reader->events(self::FROM, self::TO), $meta],
            '/api/analytics/events/properties' . $range . '&name=signup&limit=3' => [$reader->eventProperties(self::FROM, self::TO, 'signup', 3), $meta],
            '/api/analytics/availability' => [$reader->availability(), null],
        ];
        foreach ($routes as $path => [$data, $expectedMeta]) {
            $response = $this->get($path, 'viewer@example.test');
            $this->assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getBody());
            $expected = ['data' => $data] + ($expectedMeta === null ? [] : ['meta' => $expectedMeta]);
            $this->assertSame(json_encode($expected), json_encode(self::json($response)), $path);
        }
        $this->assertSame(2, array_sum(array_column(self::json($this->get('/api/analytics/sources' . $range, 'viewer@example.test'))['data'], 'visits')));
    }

    #[RunInSeparateProcess]
    public function test_the_new_routes_refuse_a_bad_query_with_422(): void
    {
        $this->on();
        $cases = [
            '/api/analytics/campaigns?dimension=source' => 'dimension must be one of utm_medium, utm_campaign, utm_content, utm_term; "source" is not.',
            '/api/analytics/events/properties' => 'name must not be empty.',
            '/api/analytics/sources?limit=0' => 'limit must be 1 to 100; 0 is not.',
            '/api/analytics/events?offset=-1' => 'offset must be 0 or more; -1 is not.',
            '/api/analytics/export/pages.csv?from=2026-11-12&to=2026-11-10' => '"from" (2026-11-12) is after "to" (2026-11-10).',
        ];
        foreach ($cases as $path => $reason) {
            $response = $this->get($path, 'viewer@example.test');
            $this->assertSame(422, $response->getStatusCode(), $path);
            $this->assertSame($reason, self::json($response)['message'], $path);
        }
    }

    #[RunInSeparateProcess]
    public function test_export_streams_a_table_as_csv(): void
    {
        $this->on();
        $this->hitAt('2026-01-10 10:00');
        $this->hitAt('2026-01-11 10:00', '203.0.113.9');

        $response = $this->get('/api/analytics/export/pages.csv?from=' . self::FROM . '&to=' . self::TO, 'viewer@example.test');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="analytics-pages-2026-01-10-2026-01-11.csv"', $response->getHeaderLine('Content-Disposition'));
        $this->assertFalse($response->getBody()->isSeekable(), 'a stream pulled while the response goes out, not a string built in full');
        $this->assertNull($response->getBody()->getSize());
        $this->assertSame("host,path,views,visitors\r\nexample.test,/,2,2\r\n", (string) $response->getBody());
    }

    #[RunInSeparateProcess]
    public function test_export_of_an_unknown_table_is_404(): void
    {
        $this->on();

        $this->assertSame(404, $this->get('/api/analytics/export/users.csv', 'viewer@example.test')->getStatusCode());
        $this->assertSame(404, $this->get('/api/analytics/export/' . 'pages', 'viewer@example.test')->getStatusCode(), 'only the .csv path exists');
    }

    #[RunInSeparateProcess]
    public function test_401_signed_out_403_without_permission(): void
    {
        $this->on();
        foreach (['summary', 'timeline', 'pages', 'ai', 'bots', 'not-found', 'entry-pages', 'exit-pages', 'devices', 'suspected', 'sources', 'referrers', 'campaigns', 'countries', 'events', 'events/properties?name=x', 'availability', 'export/pages.csv'] as $route) {
            $signedOut = $this->get('/api/analytics/' . $route);
            $this->assertSame(401, $signedOut->getStatusCode(), $route);
            $this->assertStringStartsWith('application/json', $signedOut->getHeaderLine('Content-Type'));
            $this->assertArrayNotHasKey('data', self::json($signedOut));

            $editor = $this->get('/api/analytics/' . $route, 'editor@example.test');
            $this->assertSame(403, $editor->getStatusCode(), $route);
            $this->assertArrayNotHasKey('data', self::json($editor));
        }
    }

    #[RunInSeparateProcess]
    public function test_422_on_a_bad_range(): void
    {
        $this->on();
        $cases = [
            '/api/analytics/summary?from=2026-11-12&to=2026-11-10' => '"from" (2026-11-12) is after "to" (2026-11-10).',
            '/api/analytics/timeline?from=yesterday&to=2026-11-10' => '"from" is not a date (Y-m-d): "yesterday".',
            '/api/analytics/ai?from=2025-01-01&to=2026-01-02' => 'The range is 367 days; at most 366 are read at once.',
            '/api/analytics/pages?class=human' => 'class must be one of visitor, ai, bot, suspected; "human" is not.',
            '/api/analytics/pages?limit=0' => 'limit must be 1 to 100; 0 is not.',
            '/api/analytics/pages?limit=abc' => 'limit must be a whole number.',
            '/api/analytics/pages?offset=-1' => 'offset must be 0 or more; -1 is not.',
            '/api/analytics/bots?limit=101' => 'limit must be 1 to 100; 101 is not.',
            '/api/analytics/not-found?from[]=x' => '"from" must be a date (Y-m-d).',
        ];
        foreach ($cases as $path => $reason) {
            $response = $this->get($path, 'viewer@example.test');
            $this->assertSame(422, $response->getStatusCode(), $path . ': ' . $response->getBody());
            $this->assertSame($reason, self::json($response)['message'], $path);
        }
    }

    #[RunInSeparateProcess]
    public function test_routes_absent_without_an_api_prefix(): void
    {
        // On, with auth, but the site has no API prefix (config/api.php): nowhere to put them.
        $this->write('config/api.php', "<?php\nreturn ['prefixes' => []];\n");
        $app = $this->on();

        foreach (['/api/analytics/summary', '/analytics/summary'] as $path) {
            $this->assertSame(404, $this->get($path, 'viewer@example.test', $app)->getStatusCode(), $path);
        }
        // The reader is still there for PHP.
        $this->assertInstanceOf(AnalyticsReader::class, $app->container()->get(AnalyticsReader::class));
    }

    #[RunInSeparateProcess]
    public function test_routes_absent_when_off(): void
    {
        // Off (no config/analytics.php): no routes, though auth is there.
        $response = $this->get('/api/analytics/summary', 'viewer@example.test');
        $this->assertSame(404, $response->getStatusCode());

        // On, but without preflow/auth configured: nobody could hold analytics.view, so no routes either.
        unlink($this->dir . '/config/auth.php');
        $this->analytics(['enabled' => true]);
        $app = Application::create($this->dir);
        $app->setRunningInConsole(false);
        $app->boot();
        $this->assertSame(404, $this->get('/api/analytics/summary', null, $app)->getStatusCode());
        // The reader is still there for PHP.
        $this->assertInstanceOf(AnalyticsReader::class, $app->container()->get(AnalyticsReader::class));
    }
}
