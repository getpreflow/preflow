<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Console;

use Preflow\Analytics\Console\ExportCommand;
use Preflow\Analytics\Tests\AnalyticsAppTestCase;
use Preflow\Core\Application;

/** analytics:export writes one table of a period as CSV, to stdout or a file. */
final class ExportCommandTest extends AnalyticsAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics(['enabled' => true, 'timezone' => 'Europe/Zurich']);
        $this->migrate();
        $this->hitAt('2026-11-10 10:00');
        $this->hitAt('2026-11-10 11:00', '203.0.113.9');
    }

    public function test_export_command_writes_file(): void
    {
        $file = $this->dir . '/out/pages.csv';
        @mkdir(dirname($file));

        [$code, $out] = $this->export(['pages', '2026-11-10', '2026-11-10', '--output=' . $file]);

        $this->assertSame(0, $code, $out);
        $this->assertSame("host,path,views,visitors\r\nexample.test,/,2,2\r\n", file_get_contents($file));
        $this->assertStringContainsString($file, $out);
        $this->assertStringNotContainsString('example.test', $out, 'the table went to the file, not the screen');
    }

    public function test_without_output_it_writes_to_stdout_and_to_defaults_to_from(): void
    {
        [$code, $out] = $this->export(['devices', '2026-11-10']);

        $this->assertSame(0, $code, $out);
        $this->assertSame("name,visitors\r\ndesktop,2\r\n", $out);
    }

    /** Errors go to stderr: without --output stdout is the CSV, and an error there would look like a line of it. */
    public function test_it_refuses_an_unknown_table_a_missing_date_and_a_bad_range(): void
    {
        [$code, $out, $err] = $this->export(['users', '2026-11-10']);
        $this->assertSame(1, $code);
        $this->assertSame('', $out, 'nothing on stdout');
        $this->assertStringContainsString('table must be one of', $err);
        $this->assertStringContainsString('pages', $err);

        [$code, $out, $err] = $this->export(['pages']);
        $this->assertSame(1, $code);
        $this->assertSame('', $out);
        $this->assertStringContainsString('Usage: preflow analytics:export', $err);

        [$code, $out, $err] = $this->export(['pages', '2026-11-12', '2026-11-10']);
        $this->assertSame(1, $code);
        $this->assertSame('', $out);
        $this->assertStringContainsString('"from" (2026-11-12) is after "to" (2026-11-10).', $err);

        [$code, $out, $err] = $this->export(['--help']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Usage: preflow analytics:export', $out, '--help asked for the usage: stdout');
        $this->assertSame('', $err);
    }

    public function test_it_says_when_analytics_is_off(): void
    {
        $this->analytics(['enabled' => false]);

        [$code, $out, $err] = $this->export(['pages', '2026-11-10']);

        $this->assertSame(0, $code);
        $this->assertSame('', $out);
        $this->assertStringContainsString('Analytics is off', $err);
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function export(array $args): array
    {
        $dir = $this->dir;
        $stderr = fopen('php://memory', 'w+b');
        $command = new ExportCommand(static function () use ($dir): Application {
            $app = Application::create($dir);
            $app->boot();

            return $app;
        }, $stderr);
        ob_start();
        try {
            $code = $command->execute($args);
        } finally {
            $out = (string) ob_get_clean();
        }
        rewind($stderr);
        $err = (string) stream_get_contents($stderr);
        fclose($stderr);

        return [$code, $out, $err];
    }
}
