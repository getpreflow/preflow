<?php

declare(strict_types=1);

namespace Tests\Site;

use PHPUnit\Framework\TestCase;
use Preflow\Testing\HtmlSnapshot;
use Preflow\Testing\MatchesHtmlSnapshots;
use Tests\Support\StarterApp;

/**
 * Two pages as committed HTML (tests/Site/__snapshots__/HtmlSnapshotTest). When a page changes on
 * purpose, run `UPDATE_SNAPSHOTS=1 composer test`, read the diff of the files and commit them.
 */
final class HtmlSnapshotTest extends TestCase
{
    use MatchesHtmlSnapshots;
    use StarterApp;

    protected function setUp(): void
    {
        // The demo seeder refuses to run with debug off, so seed first, then render as production
        // does: without the debug toolbar, whose timings differ on every run.
        $this->bootStarter();
        $this->setEnv('APP_DEBUG', '0');
    }

    protected function tearDown(): void
    {
        $this->removeStarter();
    }

    public function test_the_home_page_matches_its_snapshot_across_two_boots(): void
    {
        $first = $this->get('/')->assertOk()->body();
        // A second boot renders the same page: what differs is a per-run value that needs a placeholder.
        $second = $this->get('/')->assertOk()->body();

        $this->assertSame(HtmlSnapshot::normalize($first), HtmlSnapshot::normalize($second));
        $this->assertMatchesHtmlSnapshot($first);
    }

    public function test_the_job_search_component_matches_its_snapshot(): void
    {
        // /jobs holds the JobSearch component: its state carrier and its component token are in the HTML.
        $html = $this->get('/jobs?remote=full')->assertOk()->body();

        $this->assertStringContainsString('_state[', $html);
        $this->assertMatchesHtmlSnapshot($html);
    }
}
