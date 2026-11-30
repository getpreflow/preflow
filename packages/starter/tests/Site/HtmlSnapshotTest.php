<?php

declare(strict_types=1);

namespace Tests\Site;

use App\Components\JobSearch\JobSearch;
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
        // /jobs holds the JobSearch component: its state carrier and its component token are in its HTML.
        $page = $this->get('/jobs?remote=full')->assertOk()->body();
        $id = $this->container()->make(JobSearch::class)->getComponentId();
        $html = $this->elementWithId($page, $id);

        $this->assertStringContainsString('_state[' . $id . ']', $html);
        $this->assertMatchesHtmlSnapshot($html);
    }

    /**
     * The element that has id $id, cut from $html as printed (not parsed and written again): from
     * its opening tag to its matching closing tag.
     */
    private function elementWithId(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('#<([a-z][a-z0-9]*)\b[^>]*(?<![\w-])id="' . preg_quote($id, '#') . '"#', $html, $open, PREG_OFFSET_CAPTURE), "no element with id $id");
        $tag = $open[1][0];
        $start = $open[0][1];
        $depth = 0;
        preg_match_all('#<(/?)' . $tag . '\b[^>]*>#', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $start);
        foreach ($tags as $match) {
            $depth += $match[1][0] === '/' ? -1 : 1;
            if ($depth === 0) {
                return substr($html, $start, $match[0][1] + strlen($match[0][0]) - $start);
            }
        }
        $this->fail("element with id $id is not closed");
    }
}
