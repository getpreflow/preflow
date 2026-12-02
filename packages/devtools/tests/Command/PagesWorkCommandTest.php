<?php

declare(strict_types=1);

namespace Preflow\DevTools\Tests\Command;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\PageCache\Refresher;
use Preflow\Core\Work\BackgroundWork;
use Preflow\Core\Work\BackgroundWorks;
use Preflow\DevTools\Command\PagesRefreshCommand;
use Preflow\DevTools\Command\PagesWorkCommand;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/** pages:work runs the background work the app registered, after the page cache's queue. */
final class PagesWorkCommandTest extends TestCase
{
    use ChecksFrameBalance;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pages_work_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config', 0777, true);
        mkdir($this->dir . '/app/pages', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'pages-work-command-test-key-0123456789','url'=>'https://example.com'];\n");
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => true, 'verify' => 'off'];\n");
        foreach (['a', 'b'] as $name) {
            file_put_contents($this->dir . "/app/pages/{$name}.twig", "<p>{$name}</p>");
        }
        ini_set('error_log', $this->dir . '/php.log');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @param list<BackgroundWork> $works
     */
    private function console(array $works = [], ?LoggerInterface $logger = null, ?\Closure $after = null): \Closure
    {
        $dir = $this->dir;

        return static function () use ($dir, $works, $logger, $after): Application {
            $app = Application::create($dir);
            $app->boot();
            if ($logger !== null) {
                $app->container()->instance(LoggerInterface::class, $logger);
            }
            if ($after !== null) {
                $after($app);
            }
            foreach ($works as $work) {
                $app->container()->get(BackgroundWorks::class)->add($work);
            }

            return $app;
        };
    }

    /** @param list<string> $args */
    private function exec(object $command, array $args): array
    {
        ob_start();
        try {
            $code = $command->execute($args);
        } finally {
            $out = (string) ob_get_clean();
        }

        return [$code, $out];
    }

    private static function work(string $name, \Closure $run): BackgroundWork
    {
        return new class($name, $run) implements BackgroundWork {
            public function __construct(private readonly string $name, private readonly \Closure $run) {}

            public function name(): string
            {
                return $this->name;
            }

            public function run(float $budgetSeconds): void
            {
                ($this->run)($budgetSeconds);
            }
        };
    }

    #[RunInSeparateProcess]
    public function test_background_work_runs_after_the_queue_with_the_remaining_budget(): void
    {
        $app = Application::create($this->dir);
        $app->setRunningInConsole(false);
        $app->boot();
        foreach (['/a', '/b'] as $path) {
            $app->handle(new ServerRequest('GET', 'https://example.com' . $path));
        }
        // Forget both and leave them queued for pages:work.
        $this->exec(new PagesRefreshCommand($this->console()), ['--all', '--budget=0.000001']);

        $budgets = [];
        $record = static function (string $name) use (&$budgets): \Closure {
            return static function (float $budget) use ($name, &$budgets): void {
                echo "[{$name} ran]\n";
                $budgets[$name] = $budget;
            };
        };
        $command = new PagesWorkCommand($this->console([self::work('first', $record('first')), self::work('second', $record('second'))]));

        [$code, $out] = $this->exec($command, ['--budget=30']);

        $this->assertSame(0, $code, $out);
        $rebuilt = strpos($out, 'Rebuilt 1 page(s)');
        $this->assertNotFalse($rebuilt, $out);
        $first = strpos($out, '[first ran]');
        $second = strpos($out, '[second ran]');
        $this->assertNotFalse($first, $out);
        $this->assertNotFalse($second, $out);
        $this->assertTrue($rebuilt < $first && $first < $second, 'the queue first, then the works in the order added: ' . $out);
        $this->assertLessThan(30.0, $budgets['first']);
        $this->assertGreaterThan(20.0, $budgets['first']);
        $this->assertLessThanOrEqual($budgets['first'], $budgets['second']);
    }

    #[RunInSeparateProcess]
    public function test_a_throwing_work_does_not_stop_the_next_and_exits_non_zero(): void
    {
        // With the page cache off, the background work still runs.
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        $ran = [];
        $command = new PagesWorkCommand($this->console([
            self::work('broken', static function (): void {
                throw new \RuntimeException('the lists are locked');
            }),
            self::work('next', static function () use (&$ran): void {
                $ran[] = 'next';
            }),
        ], $logger));

        [$code, $out] = $this->exec($command, []);

        $this->assertSame(1, $code, $out);
        $this->assertSame(['next'], $ran);
        $this->assertStringContainsString('The page cache is off: nothing to rebuild.', $out);
        $this->assertStringContainsString('broken', $out);
        $this->assertStringContainsString('the lists are locked', $out);
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0][0]);
        $this->assertStringContainsString('broken', $logger->records[0][1]);
        $this->assertStringContainsString('the lists are locked', $logger->records[0][1]);
    }

    #[RunInSeparateProcess]
    public function test_a_failing_logger_does_not_stop_the_next_work(): void
    {
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");
        $logger = new class extends AbstractLogger {
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                throw new \RuntimeException('the log disk is full');
            }
        };
        $ran = [];
        $command = new PagesWorkCommand($this->console([
            self::work('broken', static function (): void {
                throw new \RuntimeException('the lists are locked');
            }),
            self::work('next', static function () use (&$ran): void {
                $ran[] = 'next';
            }),
        ], $logger));

        [$code, $out] = $this->exec($command, []);

        $this->assertSame(1, $code, $out);
        $this->assertSame(['next'], $ran, 'the next work runs although logging the failure failed');
        $this->assertStringContainsString('the lists are locked', $out);
        $this->assertStringContainsString('The logger failed too: the log disk is full', $out);
    }

    #[RunInSeparateProcess]
    public function test_a_failing_queue_still_runs_the_background_work_and_exits_non_zero(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        $ran = [];
        $command = new PagesWorkCommand($this->console(
            [self::work('after', static function () use (&$ran): void {
                $ran[] = 'after';
            })],
            $logger,
            static function (Application $app): void {
                $app->container()->bind(Refresher::class, static function (): never {
                    throw new \RuntimeException('the queue table is locked');
                });
            },
        ));

        [$code, $out] = $this->exec($command, []);

        $this->assertSame(1, $code, $out);
        $this->assertSame(['after'], $ran, 'the background work runs although the queue failed');
        $this->assertStringContainsString('the queue table is locked', $out);
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0][0]);
        $this->assertStringContainsString('the queue table is locked', $logger->records[0][1]);
    }
}
