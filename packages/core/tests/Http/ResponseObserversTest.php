<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Core\Http\ResponseObserver;
use Preflow\Core\Http\ResponseObservers;
use Preflow\Core\PageCache\Refresher;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/** Response observers see the final response of every request the app receives from outside. */
final class ResponseObserversTest extends TestCase
{
    use ChecksFrameBalance;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/response_observers_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config', 0777, true);
        mkdir($this->dir . '/app/pages', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'response-observers-test-key-0123456789','url'=>'https://example.com'];\n");
        file_put_contents($this->dir . '/app/pages/a.twig', '<p>a</p>');
        ini_set('error_log', $this->dir . '/php.log');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** An observer that records the status, path and response it saw. */
    private static function recorder(): ResponseObserver
    {
        return new class implements ResponseObserver {
            /** @var list<array{string, ResponseInterface}> */
            public array $seen = [];

            public function observe(ServerRequestInterface $request, ResponseInterface $response): void
            {
                $this->seen[] = [$request->getUri()->getPath(), $response];
            }
        };
    }

    /** @param list<ResponseObserver> $observers */
    private function app(array $observers, ?LoggerInterface $logger = null, ?MiddlewareInterface $middleware = null): Application
    {
        $app = Application::create($this->dir);
        $app->setRunningInConsole(false);
        $app->registerProvider(new class($observers, $logger) extends ServiceProvider {
            /** @param list<ResponseObserver> $observers */
            public function __construct(private readonly array $observers, private readonly ?LoggerInterface $logger) {}

            public function register(Container $container): void
            {
                if ($this->logger !== null) {
                    $container->instance(LoggerInterface::class, $this->logger);
                }
            }

            public function boot(Container $container): void
            {
                foreach ($this->observers as $observer) {
                    $container->get(ResponseObservers::class)->add($observer);
                }
            }
        });
        if ($middleware !== null) {
            $app->addMiddleware($middleware);
        }
        $app->boot();

        return $app;
    }

    private static function get(Application $app, string $path): ResponseInterface
    {
        return $app->handle(new ServerRequest('GET', 'https://example.com' . $path, [], null, '1.1', ['REMOTE_ADDR' => '192.0.2.4']));
    }

    #[RunInSeparateProcess]
    public function test_an_observer_sees_the_final_response_of_a_page_answered_by_an_outer_middleware(): void
    {
        $observer = self::recorder();
        $answering = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $request->getUri()->getPath() === '/llms.txt'
                    ? new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'site summary')
                    : $handler->handle($request);
            }
        };
        $app = $this->app([$observer], middleware: $answering);

        $answered = self::get($app, '/llms.txt');
        $page = self::get($app, '/a');

        $this->assertCount(2, $observer->seen);
        $this->assertSame('/llms.txt', $observer->seen[0][0]);
        $this->assertSame($answered, $observer->seen[0][1], 'the very response the client gets');
        $this->assertSame('site summary', (string) $observer->seen[0][1]->getBody());
        $this->assertSame('/a', $observer->seen[1][0]);
        $this->assertSame($page, $observer->seen[1][1]);
        $this->assertSame(200, $page->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_an_observer_sees_a_404_error_page(): void
    {
        $observer = self::recorder();
        $app = $this->app([$observer]);

        $response = self::get($app, '/no-such-page');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertCount(1, $observer->seen);
        $this->assertSame($response, $observer->seen[0][1]);
        $this->assertStringStartsWith('text/html', $observer->seen[0][1]->getHeaderLine('Content-Type'));
    }

    #[RunInSeparateProcess]
    public function test_a_throwing_observer_is_logged_and_the_response_is_unchanged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        $throwing = new class implements ResponseObserver {
            public function observe(ServerRequestInterface $request, ResponseInterface $response): void
            {
                throw new \RuntimeException('the store is locked');
            }
        };
        $after = self::recorder();
        $plain = self::get($this->app([]), '/a');

        $response = self::get($this->app([$throwing, $after], $logger), '/a');

        $this->assertSame($plain->getStatusCode(), $response->getStatusCode());
        $this->assertSame((string) $plain->getBody(), (string) $response->getBody());
        $this->assertSame(array_keys($plain->getHeaders()), array_keys($response->getHeaders()), 'the same headers (the nonce differs per request)');
        $this->assertCount(1, $after->seen, 'the next observer still runs');
        $this->assertSame($response, $after->seen[0][1], 'the response the observers saw goes out as it was');
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0][0]);
        $this->assertStringContainsString('the store is locked', $logger->records[0][1]);
        $this->assertStringNotContainsString('192.0.2.4', $logger->records[0][1]);
    }

    #[RunInSeparateProcess]
    public function test_a_throwing_logger_leaves_the_response_unchanged(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                throw new \RuntimeException('the log file is not writable');
            }
        };
        $throwing = new class implements ResponseObserver {
            public function observe(ServerRequestInterface $request, ResponseInterface $response): void
            {
                throw new \RuntimeException('the store is locked');
            }
        };
        $after = self::recorder();
        $plain = self::get($this->app([]), '/a');

        $response = self::get($this->app([$throwing, $after], $logger), '/a');

        $this->assertSame($plain->getStatusCode(), $response->getStatusCode());
        $this->assertSame((string) $plain->getBody(), (string) $response->getBody());
        $this->assertCount(1, $after->seen, 'the next observer still runs');
        $log = (string) @file_get_contents($this->dir . '/php.log');
        $this->assertStringContainsString('the store is locked', $log, 'PHP\'s error log gets the same message');
        $this->assertStringNotContainsString('192.0.2.4', $log);
    }

    #[RunInSeparateProcess]
    public function test_without_observers_nothing_is_called(): void
    {
        $app = $this->app([]);
        // An observer added after boot is not called: with none at boot the kernel has no registry.
        $late = self::recorder();
        $app->container()->get(ResponseObservers::class)->add($late);

        $this->assertSame(200, self::get($app, '/a')->getStatusCode());
        $this->assertSame([], $late->seen);
        $this->assertSame([], (new ResponseObservers())->all());
    }

    #[RunInSeparateProcess]
    public function test_internal_renders_are_not_observed(): void
    {
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => true, 'verify' => 'off'];\n");
        $observer = self::recorder();
        $app = $this->app([$observer]);

        $this->assertSame('miss', self::get($app, '/a')->getHeaderLine('X-Page-Cache'));
        $refresher = $app->container()->get(Refresher::class);
        $this->assertSame(1, $refresher->refresh('/a'));
        $this->assertSame(1, $refresher->work(5.0), 'the page was rebuilt through the whole app');

        $this->assertCount(1, $observer->seen, 'only the visit, not the rebuild');
        $this->assertSame('hit', self::get($app, '/a')->getHeaderLine('X-Page-Cache'));
        $this->assertCount(2, $observer->seen, 'a page cache hit is observed');
    }
}
