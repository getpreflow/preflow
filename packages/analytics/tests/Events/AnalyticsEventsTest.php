<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Events;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Preflow\Analytics\Behaviour\DayScoring;
use Preflow\Analytics\Events\AnalyticsEvents;
use Preflow\Analytics\Store\EventStore;
use Preflow\Analytics\Store\SqlAnalyticsStore;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Auth\Access\Access;
use Preflow\Auth\Access\PermissionResolver;
use Preflow\Auth\ArrayUser;
use Preflow\Auth\Authenticatable;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Http\NonPublicPaths;
use Preflow\Testing\AuthTestHelpers;
use Preflow\Testing\ChecksFrameBalance;
use Preflow\Testing\ContextFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

/**
 * Events an app records with AnalyticsEvents::record() while a request runs, through the whole
 * app: tied to the request's visitor (and its page view when it is one), classed as the request
 * looks, never recorded where a page view would not be, never carried to the next request.
 */
final class AnalyticsEventsTest extends AnalyticsAppTestCase
{
    use AuthTestHelpers;
    use ChecksFrameBalance;

    private const string CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const string FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';
    private const string IP = '192.0.2.4';

    /** @var object{records: list<array{string, string, array<mixed>}>} */
    private object $logger;

    /** @var object{fn: ?\Closure} what the app does while a request runs: fn(AnalyticsEvents) */
    private object $hook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('app/pages/about.twig', '<html><head><title>About</title></head><body><main><h1>About</h1></main></body></html>');
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
        $this->hook = new class {
            public ?\Closure $fn = null;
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
        // The app's own code: runs the hook (as a page, a controller or a form handler would),
        // then answers /form, /admin, /intern, a component action, an API route and the script's
        // prefix itself, whatever the method; other paths go to the pages.
        $app->addMiddleware(new class($this->hook, $app) implements MiddlewareInterface {
            public function __construct(private readonly object $hook, private readonly Application $app)
            {
            }

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                if ($this->hook->fn !== null) {
                    ($this->hook->fn)($this->app->container()->get(AnalyticsEvents::class));
                }
                $path = $request->getUri()->getPath();
                if (in_array($path, ['/form', '/admin', '/intern', '/--component/signup', '/api/signups', '/--p/x'], true)) {
                    return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<p>thanks</p>');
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
    private function request(string $path, string $method = 'GET', array $headers = []): ServerRequestInterface
    {
        $headers += ['User-Agent' => self::CHROME, 'Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'de-CH,de;q=0.9'];
        $request = new ServerRequest($method, 'https://example.test' . $path, [], null, '1.1', ['REMOTE_ADDR' => self::IP]);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /** @param array<string, string> $headers */
    private function send(string $path, string $method = 'GET', array $headers = [], ?\Closure $app = null): ResponseInterface
    {
        $this->hook->fn = $app;
        try {
            return $this->app()->handle($this->request($path, $method, $headers));
        } finally {
            $this->hook->fn = null;
        }
    }

    private function store(): SqlAnalyticsStore
    {
        return $this->app()->container()->get(SqlAnalyticsStore::class);
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        return $this->store()->db()->rawQuery('SELECT * FROM analytics_events ORDER BY ts, rowid');
    }

    /** @return list<array<string, mixed>> */
    private function hits(): array
    {
        return $this->store()->db()->rawQuery('SELECT * FROM analytics_hits ORDER BY ts, rowid');
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(static fn (array $r): string => $r[1], array_filter($this->logger->records, static fn (array $r): bool => $r[0] === 'warning')));
    }

    #[RunInSeparateProcess]
    public function test_app_event_on_a_counted_page_names_the_page_view(): void
    {
        $this->counting();

        $response = $this->send('/about', app: static fn (AnalyticsEvents $events) => $events->record('signup', ['plan' => 'pro']));

        $this->assertSame(200, $response->getStatusCode());
        $hits = $this->hits();
        $events = $this->events();
        $this->assertCount(1, $hits);
        $this->assertCount(1, $events);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $events[0]['page_view_id']);
        $this->assertSame($hits[0]['id'], $events[0]['page_view_id']);
        $this->assertSame(
            [$hits[0]['day'], $hits[0]['visitor'], 'visitor', 'app', 'signup', ['plan' => 'pro'], (int) $hits[0]['ts']],
            [$events[0]['day'], $events[0]['visitor'], $events[0]['class'], $events[0]['origin'], $events[0]['name'], json_decode((string) $events[0]['props'], true), (int) $events[0]['ts']],
        );
        $day = (string) $hits[0]['day'];
        $this->assertSame([['name' => 'signup', 'count' => 1, 'visitors' => 1]], $this->store()->events($day, $day, 10, 0));
        $this->assertSame([['property' => 'plan', 'value' => 'pro', 'count' => 1, 'visitors' => 1]], $this->store()->eventProperties($day, $day, 'signup', 10, 0));
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_app_event_on_a_post_is_recorded_with_its_own_class(): void
    {
        $this->counting();
        $signup = static fn (AnalyticsEvents $events) => $events->record('signup');

        $this->assertSame(200, $this->send('/form', 'POST', ['User-Agent' => 'curl/8.4.0', 'Accept' => '*/*', 'Accept-Language' => ''], $signup)->getStatusCode());
        $this->assertSame(200, $this->send('/form', 'POST', ['User-Agent' => self::FIREFOX], $signup)->getStatusCode());

        $this->assertSame([], $this->hits(), 'a POST is no page view');
        $events = $this->events();
        $this->assertCount(2, $events);
        $this->assertSame(['bot', 'visitor'], array_column($events, 'class'), 'what the request looks like, never visitor by default');
        $this->assertContains('ua:lib', json_decode((string) $events[0]['signals'], true));
        $this->assertSame([null, null], array_column($events, 'page_view_id'));
        $day = (string) $events[0]['day'];
        $this->assertSame([['name' => 'signup', 'count' => 1, 'visitors' => 1]], $this->store()->events($day, $day, 10, 0), 'the bot is not counted');
        $days = $this->store()->days($day, $day);
        $this->assertSame(0, array_sum($days[0]->visitors), 'no visitor counted for a POST');
    }

    #[RunInSeparateProcess]
    public function test_event_moves_with_its_visitor_day_when_scored(): void
    {
        $this->counting(['behaviour' => ['volume' => 5, 'timing' => null, 'crawl' => null, 'no_script' => null, 'swarm' => null]]);
        $signup = static fn (AnalyticsEvents $events) => $events->record('signup');

        $this->send('/about', app: $signup);
        for ($i = 0; $i < 5; $i++) {
            $this->send('/about');
        }
        // Another visitor (another browser) with one page view and an event stays a visitor.
        $this->send('/about', headers: ['User-Agent' => self::FIREFOX], app: $signup);
        // A form post from a script: no page view of its visitor that day, so its event keeps its own class.
        $this->send('/form', 'POST', ['User-Agent' => 'curl/8.4.0', 'Accept' => '*/*', 'Accept-Language' => ''], $signup);
        $day = (string) $this->hits()[0]['day'];
        $this->assertSame(['visitor', 'visitor', 'bot'], array_column($this->events(), 'class'));
        $this->assertSame([['name' => 'signup', 'count' => 2, 'visitors' => 2]], $this->store()->events($day, $day, 10, 0));

        $scoring = $this->app()->container()->get(DayScoring::class);
        $scoring->apply($day, $scoring->plan($day));

        $this->assertSame(['suspected', 'visitor', 'bot'], array_column($this->events(), 'class'));
        $this->assertSame([['name' => 'signup', 'count' => 1, 'visitors' => 1]], $this->store()->events($day, $day, 10, 0), 'the reader counts visitor events only');

        // Scoring again and rebuilding twice: every event keeps the class it has.
        $scoring->apply($day, $scoring->plan($day));
        $this->store()->rebuild($day);
        $this->store()->rebuild($day);
        $this->assertSame(['suspected', 'visitor', 'bot'], array_column($this->events(), 'class'));
        $this->assertSame([['name' => 'signup', 'count' => 1, 'visitors' => 1]], $this->store()->events($day, $day, 10, 0));
    }

    /**
     * The way forms usually record: a component's action, posted to the real component endpoint
     * (/--component/…, through the kernel, CSRF check included), records with the AnalyticsEvents
     * the component was given. The event is the visitor's, with no page view (a component call is
     * never one); the page that holds the form is the page view.
     */
    #[RunInSeparateProcess]
    public function test_a_component_action_records_through_the_component_endpoint(): void
    {
        $this->write('app/pages/join.twig', '<html><head><title>Join</title></head><body><main>{{ component("' . addslashes(Fixtures\SignupForm::class) . '") }}</main></body></html>');
        $this->counting();

        $page = $this->send('/join');
        $this->assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        $this->assertSame(1, preg_match('/<button ([^>]*)>/', (string) $page->getBody(), $button), (string) $page->getBody());
        preg_match_all('/([a-z-]+)="([^"]*)"/', $button[1], $found, PREG_SET_ORDER);
        $attributes = [];
        foreach ($found as [, $name, $value]) {
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $url = $attributes['hx-post'] ?? '';
        $this->assertStringStartsWith('/--component/', $url, 'the real component endpoint');
        $request = $this->request($url, 'POST', ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'] + (array) json_decode($attributes['hx-headers'] ?? '{}', true))
            ->withParsedBody((array) json_decode($attributes['hx-vals'] ?? '{}', true));

        $answer = $this->app()->handle($request);

        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $this->assertStringContainsString('Thanks', (string) $answer->getBody(), 'the action ran');
        $hits = $this->hits();
        $this->assertSame(['/join'], array_column($hits, 'path'), 'the component call is no page view');
        $events = $this->events();
        $this->assertSame(
            [['signup', ['plan' => 'pro'], 'visitor', 'app', null, $hits[0]['visitor']]],
            array_map(static fn (array $e): array => [$e['name'], json_decode((string) $e['props'], true), $e['class'], $e['origin'], $e['page_view_id'], $e['visitor']], $events),
        );
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_invalid_events_are_dropped_with_one_warning(): void
    {
        $this->counting();
        $plain = $this->send('/form', 'POST');

        $response = $this->send('/form', 'POST', app: static function (AnalyticsEvents $events): void {
            $events->record('signup', array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], 'x'));
            $events->record('signup', ['email' => 'person@example.test' . str_repeat('x', 282)]);
            $events->record('signup', ['plan' => ['pro']]);
            $events->record('outbound', ['url' => 'example.org/']);
            $events->record('Sign Up');
            // Wrong types under this file's strict_types: dropped too, never a TypeError.
            $events->record(null, ['plan' => 'pro']);
            $events->record(42);
            $events->record('x', 'y');
            $events->record('x', null);
            $events->record('signup', ['plan' => 'pro']);
        });

        $this->assertSame($plain->getStatusCode(), $response->getStatusCode());
        $this->assertSame((string) $plain->getBody(), (string) $response->getBody());
        $this->assertSame(array_keys($plain->getHeaders()), array_keys($response->getHeaders()));
        $this->assertSame([['signup', ['plan' => 'pro']]], array_map(
            static fn (array $e): array => [$e['name'], json_decode((string) $e['props'], true)],
            $this->events(),
        ), 'only the valid event');
        $warnings = $this->warnings();
        $this->assertCount(1, $warnings, 'one warning per process');
        $this->assertStringContainsString('at most 5 properties', $warnings[0]);
        $this->assertStringNotContainsString('person', json_encode($this->logger->records, JSON_THROW_ON_ERROR));

        $this->send('/form', 'POST', app: static fn (AnalyticsEvents $events) => $events->record('Sign Up'));
        $this->assertCount(1, $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_events_are_not_recorded_for_staff_or_excluded_paths_or_when_off(): void
    {
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'users', 'population' => 'staff']],
            'providers' => ['users' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => []]],
            'session' => ['cookie' => 'analytics_test', 'secure' => false],
        ], true) . ";\n");
        $app = $this->counting(['exclude_paths' => ['/intern']]);
        $app->container()->get(Access::class)->setResolver(new class implements PermissionResolver {
            public function allows(Authenticatable $user, string $population, string $permission, ?object $subject): bool
            {
                return true;
            }
        });
        $record = static fn (string $name): \Closure => static fn (AnalyticsEvents $events) => $events->record($name);
        $staff = new ArrayUser('staff@example.test', 'staff@example.test', '', []);

        // Staff (analytics.view) record nothing, on a page or a form post.
        $this->hook->fn = $record('staff');
        $app->handle($this->actingAs($staff, $this->request('/about'), 'session'));
        $app->handle($this->actingAs($staff, $this->request('/--component/signup', 'POST'), 'session'));
        $this->hook->fn = null;
        // exclude_paths and the page script's own prefix record nothing.
        $this->send('/intern', 'POST', app: $record('excluded'));
        $this->send('/--p/x', 'POST', app: $record('script_prefix'));
        $this->assertSame([], $this->events());

        // A component action, an API route and a non-public path record their events (forms
        // usually post to /--component), though none of them is ever a page view.
        $this->send('/--component/signup', 'POST', app: $record('component'));
        $this->send('/api/signups', 'POST', app: $record('api'));
        $this->send('/admin', 'POST', app: $record('admin'));
        $this->send('/form', 'POST', app: $record('form'));
        $this->assertSame(['component', 'api', 'admin', 'form'], array_column($this->events(), 'name'));
        $this->assertSame([], $this->hits());
        $this->send('/admin', app: $record('admin_page'));
        $this->assertSame([], $this->hits(), 'a non-public GET is still no page view');
        $this->assertNull($this->events()[4]['page_view_id']);

        // Off: the service is still there for the app's code, and records nothing.
        $this->analytics(['enabled' => false]);
        $off = Application::create($this->dir);
        $this->beforeBoot($off);
        $off->boot();
        $off->runAfterResponseInHandle();
        $this->hook->fn = $record('off');
        $response = $off->handle($this->request('/form', 'POST'));
        $this->hook->fn = null;
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotInstanceOf(EventStore::class, $off->container()->get(\Preflow\Analytics\Store\AnalyticsStore::class));
        $this->assertCount(5, $this->events());
        $this->assertSame([], $this->warnings());
    }

    #[RunInSeparateProcess]
    public function test_events_never_leak_to_the_next_request(): void
    {
        $this->counting(['exclude_paths' => ['/intern']]);
        $events = $this->app()->container()->get(AnalyticsEvents::class);

        // Outside every request: nothing to tie it to, dropped.
        $events->record('outside');
        // On an excluded path: dropped with its request.
        $this->send('/intern', 'POST', app: static fn (AnalyticsEvents $e) => $e->record('excluded'));
        // A request that fails after recording is still answered (its error page): its events go with it, once.
        $failed = $this->send('/form', 'POST', app: static function (AnalyticsEvents $e): void {
            $e->record('failed');

            throw new \RuntimeException('the handler failed');
        });
        $this->assertSame(500, $failed->getStatusCode());
        $this->send('/about');
        $this->send('/form', 'POST', app: static fn (AnalyticsEvents $e) => $e->record('first'));
        $this->send('/form', 'POST', app: static fn (AnalyticsEvents $e) => $e->record('second'));
        $this->send('/form', 'POST');

        $this->assertSame(['failed', 'first', 'second'], array_column($this->events(), 'name'), 'each request records its own, once');
    }

    /** A name that is no string or properties that are no array: the one warning, no TypeError, nothing held. */
    public function test_wrong_types_are_dropped_with_the_warning(): void
    {
        foreach ([[null, []], [42, []], ['x', 'y'], ['x', null]] as [$name, $properties]) {
            $warnings = [];
            $events = new AnalyticsEvents(true, static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            });
            $held = Contexts::run(ContextFactory::forTest(), static function () use ($events, $name, $properties): array {
                $events->record($name, $properties);

                return $events->take();
            });
            $this->assertSame([], $held);
            $this->assertCount(1, $warnings);
            $this->assertStringStartsWith('Analytics dropped an event: the ', $warnings[0]);
        }
    }

    public function test_held_events_belong_to_the_frame_of_their_request(): void
    {
        $events = new AnalyticsEvents(true, static fn (string $message) => null);
        $request = ContextFactory::forTest();

        // A request whose end was never observed (it failed past its error page): its events stay behind…
        Contexts::run($request, static fn () => $events->record('stale'));
        // …and never reach the next request.
        $this->assertSame([['name' => 'fresh', 'properties' => []]], Contexts::run($request, static function () use ($events): array {
            $events->record('fresh');

            return $events->take();
        }));
        $this->assertSame([], Contexts::run($request, static fn (): array => $events->take()));

        // Renders the app makes of itself, nested renders and no request at all record nothing.
        $this->assertSame([], Contexts::run($request->because(Purpose::Rebuild), static function () use ($events): array {
            $events->record('rebuild');

            return $events->take();
        }));
        $this->assertSame([], Contexts::run($request, static function () use ($events, $request): array {
            Contexts::run($request, static fn () => $events->record('nested'));

            return $events->take();
        }));
        $events->record('outside');
        $this->assertSame([], $events->take());
        $off = new AnalyticsEvents(false);
        $this->assertSame([], Contexts::run($request, static function () use ($off): array {
            $off->record('signup');

            return $off->take();
        }));
    }
}
