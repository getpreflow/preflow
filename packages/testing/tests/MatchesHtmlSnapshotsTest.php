<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Each case runs tests/Fixtures/HtmlSnapshots/SnapshotCase.php in its own PHPUnit process, with
 * its own snapshot folder and environment, so the outcome (exit code, output, files) is what a
 * site would see.
 */
final class MatchesHtmlSnapshotsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow-html-snapshots-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    public function test_a_missing_snapshot_is_written_and_passes(): void
    {
        [$code, $output] = $this->runFixture('test_page');

        $this->assertSame(0, $code, $output);
        $this->assertSame("<p>hello</p>\n", file_get_contents($this->dir . '/SnapshotCase/test_page.html'));
        $this->assertStringContainsString('OK (1 test, 1 assertion)', $output);
    }

    public function test_a_missing_snapshot_fails_under_ci_and_writes_nothing(): void
    {
        [$code, $output] = $this->runFixture('test_page', ['CI' => 'true']);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('No HTML snapshot', $output);
        $this->assertStringContainsString('SnapshotCase/test_page.html', $output);
        $this->assertStringContainsString('Run the test locally to write it, and commit it.', $output);
        $this->assertFileDoesNotExist($this->dir . '/SnapshotCase/test_page.html');
    }

    public function test_ci_set_to_zero_or_false_does_not_count_as_ci(): void
    {
        foreach (['0', 'false'] as $value) {
            [$code, $output] = $this->runFixture('test_page', ['CI' => $value]);
            $this->assertSame(0, $code, $output);
            $this->remove($this->dir);
            mkdir($this->dir);
        }
    }

    public function test_a_mismatch_fails_with_the_path_and_the_update_hint(): void
    {
        $this->runFixture('test_page');
        [$code, $output] = $this->runFixture('test_page', ['FIXTURE_HTML' => '<p>changed</p>']);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('SnapshotCase/test_page.html differs.', $output);
        $this->assertStringContainsString('Run with UPDATE_SNAPSHOTS=1 to accept the new HTML.', $output);
        $this->assertSame("<p>hello</p>\n", file_get_contents($this->dir . '/SnapshotCase/test_page.html'));
    }

    public function test_update_snapshots_rewrites_and_the_next_run_passes(): void
    {
        $this->runFixture('test_page');
        [$code, $output] = $this->runFixture('test_page', ['FIXTURE_HTML' => '<p>changed</p>', 'UPDATE_SNAPSHOTS' => '1']);
        $this->assertSame(0, $code, $output);
        $this->assertSame("<p>changed</p>\n", file_get_contents($this->dir . '/SnapshotCase/test_page.html'));

        [$code, $output] = $this->runFixture('test_page', ['FIXTURE_HTML' => '<p>changed</p>']);
        $this->assertSame(0, $code, $output);
    }

    public function test_update_snapshots_writes_even_under_ci(): void
    {
        [$code, $output] = $this->runFixture('test_page', ['CI' => '1', 'UPDATE_SNAPSHOTS' => '1']);

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->dir . '/SnapshotCase/test_page.html');
    }

    public function test_second_call_in_one_test_gets_suffix_2(): void
    {
        [$code, $output] = $this->runFixture('test_twice');

        $this->assertSame(0, $code, $output);
        $this->assertSame("<p>one</p>\n", file_get_contents($this->dir . '/SnapshotCase/test_twice.html'));
        $this->assertSame("<p>two</p>\n", file_get_contents($this->dir . '/SnapshotCase/test_twice-2.html'));
    }

    public function test_a_given_name_replaces_the_test_name(): void
    {
        [$code, $output] = $this->runFixture('test_named');

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->dir . '/SnapshotCase/my_name.html');
    }

    public function test_data_set_names_are_reduced_to_safe_file_names(): void
    {
        [$code, $output] = $this->runFixture('test_data');

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->dir . '/SnapshotCase/test_data.with_space.html');
        $this->assertFileExists($this->dir . '/SnapshotCase/test_data.a_b.html');
        $this->assertSame(['SnapshotCase'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
    }

    public function test_the_same_name_twice_in_one_test_fails(): void
    {
        [$code, $output] = $this->runFixture('test_same_name_twice');

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('shared', $output);
        $this->assertStringContainsString('already used', $output);
        $this->assertStringContainsString('SnapshotCase/shared.html', $output);
    }

    public function test_a_mismatch_on_a_page_with_the_debug_toolbar_says_to_render_with_debug_off(): void
    {
        $this->runFixture('test_page');
        [$code, $output] = $this->runFixture('test_page', ['FIXTURE_HTML' => '<div id="preflow-debug-toolbar">12 ms</div>']);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('The page holds the debug toolbar, whose timings change on every run: render with APP_DEBUG=0.', $output);

        [, $plain] = $this->runFixture('test_page', ['FIXTURE_HTML' => '<p>changed</p>']);
        $this->assertStringNotContainsString('debug toolbar', $plain);
    }

    public function test_data_set_names_that_reduce_to_one_file_fail_naming_both(): void
    {
        [$code, $output] = $this->runFixture('test_colliding_data');

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('SnapshotCase/test_colliding_data.page_1.html', $output);
        $this->assertStringContainsString('test_colliding_data#page 1', $output);
        $this->assertStringContainsString('test_colliding_data#page/1', $output);
        $this->assertStringContainsString('distinct names', $output);
    }

    public function test_the_same_name_in_two_methods_fails_naming_both(): void
    {
        [$code, $output] = $this->runFixture('test_collide_a|test_collide_b');

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('SnapshotCase/shared.html', $output);
        $this->assertStringContainsString('::test_collide_a/shared', $output);
        $this->assertStringContainsString('::test_collide_b/shared', $output);
        $this->assertStringContainsString('distinct names', $output);
    }

    public function test_a_given_name_keeps_the_data_set_in_a_provider_test(): void
    {
        [$code, $output] = $this->runFixture('test_named_data');

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->dir . '/SnapshotCase/part.with_space.html');
        $this->assertFileExists($this->dir . '/SnapshotCase/part.a_b.html');
    }

    public function test_a_name_equal_to_another_calls_automatic_name_fails(): void
    {
        [$code, $output] = $this->runFixture('test_page|test_named_like_page');

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('SnapshotCase/test_page.html', $output);
        $this->assertStringContainsString('::test_page', $output);
        $this->assertStringContainsString('::test_named_like_page/test_page', $output);
    }

    public function test_an_unwritable_folder_names_the_folder_and_the_next_step(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can write anywhere');
        }
        chmod($this->dir, 0555);
        try {
            [$code, $output] = $this->runFixture('test_page');
        } finally {
            chmod($this->dir, 0775);
        }

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Cannot create the HTML snapshot folder', $output);
        $this->assertStringContainsString('Check the folder\'s permissions, or override htmlSnapshotDirectory()', $output);
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function runFixture(string $filter, array $env = []): array
    {
        $vendor = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2);
        $base = array_filter(getenv(), static fn ($v, $k): bool => !in_array($k, ['CI', 'UPDATE_SNAPSHOTS', 'FIXTURE_HTML'], true), ARRAY_FILTER_USE_BOTH);
        $process = proc_open(
            [
                PHP_BINARY, $vendor . '/phpunit/phpunit/phpunit', '--no-configuration', '--no-progress',
                '--colors=never', '--do-not-cache-result', '--bootstrap', $vendor . '/autoload.php',
                '--filter', '/::(' . $filter . ')( |$)/',
                __DIR__ . '/Fixtures/HtmlSnapshots/SnapshotCase.php',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['FIXTURE_SNAPSHOT_DIR' => $this->dir] + $env + $base,
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
