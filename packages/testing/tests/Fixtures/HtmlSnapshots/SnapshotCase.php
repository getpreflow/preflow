<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests\Fixtures\HtmlSnapshots;

use PHPUnit\Framework\TestCase;
use Preflow\Testing\MatchesHtmlSnapshots;

/**
 * Run as a subprocess by MatchesHtmlSnapshotsTest (named *Case so the suite does not collect it).
 * The snapshot folder and the HTML come from the environment.
 */
final class SnapshotCase extends TestCase
{
    use MatchesHtmlSnapshots;

    protected function htmlSnapshotDirectory(): string
    {
        return (string) getenv('FIXTURE_SNAPSHOT_DIR');
    }

    private function html(): string
    {
        return (string) (getenv('FIXTURE_HTML') ?: '<p>hello</p>');
    }

    public function test_page(): void
    {
        $this->assertMatchesHtmlSnapshot($this->html());
    }

    public function test_twice(): void
    {
        $this->assertMatchesHtmlSnapshot('<p>one</p>');
        $this->assertMatchesHtmlSnapshot('<p>two</p>');
    }

    public function test_same_name_twice(): void
    {
        $this->assertMatchesHtmlSnapshot('<p>one</p>', 'shared');
        $this->assertMatchesHtmlSnapshot('<p>two</p>', 'shared');
    }

    public function test_named(): void
    {
        $this->assertMatchesHtmlSnapshot($this->html(), 'my name');
    }

    /** @return iterable<string, array{string}> */
    public static function dataSets(): iterable
    {
        yield 'with space' => ['a'];
        yield 'a/../b' => ['b'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dataSets')]
    public function test_data(string $value): void
    {
        $this->assertMatchesHtmlSnapshot('<p>' . $value . '</p>');
    }

    public function test_collide_a(): void
    {
        $this->assertMatchesHtmlSnapshot('<p>a</p>', 'shared');
    }

    public function test_collide_b(): void
    {
        $this->assertMatchesHtmlSnapshot('<p>b</p>', 'shared');
    }

    /** @return iterable<string, array{string}> */
    public static function collidingDataSets(): iterable
    {
        yield 'page 1' => ['a'];
        yield 'page/1' => ['b'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('collidingDataSets')]
    public function test_colliding_data(string $value): void
    {
        $this->assertMatchesHtmlSnapshot('<p>' . $value . '</p>');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dataSets')]
    public function test_named_data(string $value): void
    {
        $this->assertMatchesHtmlSnapshot('<p>' . $value . '</p>', 'part');
    }

    /** Named like the automatic name of test_page. */
    public function test_named_like_page(): void
    {
        $this->assertMatchesHtmlSnapshot('<p>x</p>', 'test_page');
    }
}
