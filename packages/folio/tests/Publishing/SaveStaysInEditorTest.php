<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Publishing;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Publishing\Publisher;
use Psr\Http\Message\ResponseInterface;
use Preflow\Testing\ChecksFrameBalance;

/**
 * "Save draft" and "Publish" keep the editor open on the same record (0.102): the answer is a
 * redirect back to the edit page (a fresh form, CSRF token and unsaved state), with a notice that
 * says what happened. A new record goes to its own edit page. "Save and leave" (_folio_next) still
 * leaves, and the drawer still hands back to the editor below.
 */
final class SaveStaysInEditorTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

    use ChecksFrameBalance;

    use PublishingScaffold;

    private ?Application $session = null;
    private string $token = '';

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->writeModel('story', [
            'label' => 'Stories',
            'publishing' => true,
            'fields' => ['title' => ['type' => 'string', 'translatable' => true, 'validate' => ['required']]],
        ]);
        $this->writeModel('memo', [
            'label' => 'Memos',
            'fields' => ['text' => ['type' => 'string']],
        ]);
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'config']],
            'providers' => ['config' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => [
                ['email' => 'admin@site.test', 'password_hash' => $hash, 'roles' => ['admin']],
            ]]],
            'session' => ['cookie' => 'folio_stays_test', 'path' => '/', 'secure' => false],
        ], true) . ";\n");
        $this->write('config/roles.php', "<?php\nreturn " . var_export(['staff' => ['admin' => ['*']]], true) . ";\n");
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\Roles\\RolesServiceProvider::class];\n");
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    #[RunInSeparateProcess]
    public function test_save_draft_stays_on_the_record_and_says_so(): void
    {
        $this->signIn();
        $this->seed('story', 's1', ['title' => ['en' => 'One'], '_version' => 1]);

        $res = $this->send('POST', '/folio/story/s1', ['_locale' => 'en', 'title' => 'Changed', '_version' => '1']);

        $this->assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $this->assertSame('/folio/story/s1/edit?locale=en', $res->getHeaderLine('Location'));
        $page = (string) $this->send('GET', '/folio/story/s1/edit?locale=en')->getBody();
        $this->assertStringContainsString('<div class="folio-alert folio-alert-success" role="status">Draft saved.</div>', $page);
        $this->assertStringContainsString('value="Changed"', $page, 'the editor shows what was saved');
        $this->assertNull($this->publisher()->snapshot('story', 's1'), 'a draft is not published');
    }

    #[RunInSeparateProcess]
    public function test_publish_stays_on_the_record_and_says_so(): void
    {
        $this->signIn();
        $this->seed('story', 's1', ['title' => ['en' => 'One'], '_version' => 1]);

        $res = $this->send('POST', '/folio/story/s1', ['_locale' => 'en', 'title' => 'Live', '_version' => '1', '_action' => 'publish']);

        $this->assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $this->assertSame('/folio/story/s1/edit?locale=en', $res->getHeaderLine('Location'));
        $this->assertStringContainsString('<div class="folio-alert folio-alert-success" role="status">Published.</div>', (string) $this->send('GET', '/folio/story/s1/edit?locale=en')->getBody());
        $this->assertSame('Live', $this->publisher()->snapshot('story', 's1')?->get('title')['en'] ?? null);
    }

    #[RunInSeparateProcess]
    public function test_schedule_stays_on_the_record_and_names_the_date(): void
    {
        $this->signIn();
        $this->seed('story', 's1', ['title' => ['en' => 'One'], '_version' => 1]);

        $res = $this->send('POST', '/folio/story/s1', ['_locale' => 'en', 'title' => 'Later', '_version' => '1', '_action' => 'schedule', '_publish_at' => '2030-01-15T09:30']);

        $this->assertSame('/folio/story/s1/edit?locale=en', $res->getHeaderLine('Location'), (string) $res->getBody());
        $page = (string) $this->send('GET', '/folio/story/s1/edit?locale=en')->getBody();
        preg_match('~folio-alert-success" role="status">([^<]*)<~', $page, $m);
        // The date as the side panel writes it (folio_date(…, 'datetime')), not "Draft saved.".
        $this->assertSame('Scheduled to publish on ' . (new \Preflow\Folio\Http\AdminFormat())->date('2030-01-15T09:30', 'datetime') . '.', html_entity_decode($m[1] ?? '', ENT_QUOTES));
    }

    #[RunInSeparateProcess]
    public function test_the_last_requests_notice_does_not_hide_this_ones(): void
    {
        $this->signIn();
        $this->seed('story', 's1', ['title' => ['en' => 'One'], '_version' => 1]);

        // Two saves without a page in between (a second tab, a quick publish after the draft): the
        // first save's "Draft saved." is the previous request's flash while the second runs.
        $this->send('POST', '/folio/story/s1', ['_locale' => 'en', 'title' => 'Two', '_version' => '1']);
        $this->send('POST', '/folio/story/s1', ['_locale' => 'en', 'title' => 'Three', '_version' => '2', '_action' => 'publish']);

        $page = (string) $this->send('GET', '/folio/story/s1/edit?locale=en')->getBody();
        preg_match('~folio-alert-success" role="status">([^<]*)<~', $page, $m);
        $this->assertSame('Published.', $m[1] ?? null);
    }

    #[RunInSeparateProcess]
    public function test_a_new_record_goes_to_its_own_edit_page_and_a_type_without_publishing_says_saved(): void
    {
        $this->signIn();

        $res = $this->send('POST', '/folio/memo', ['_locale' => 'en', 'text' => 'Hello']);

        $this->assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $items = $this->session->container()->get(DataManager::class)->queryType('memo')->get()->items();
        $this->assertCount(1, $items);
        $id = (string) $items[0]->getId();
        $this->assertSame('/folio/memo/' . $id . '/edit', $res->getHeaderLine('Location'));
        $this->assertStringContainsString('<div class="folio-alert folio-alert-success" role="status">Saved.</div>', (string) $this->send('GET', '/folio/memo/' . $id . '/edit')->getBody());
    }

    #[RunInSeparateProcess]
    public function test_save_and_leave_still_goes_where_the_editor_was_going(): void
    {
        $this->signIn();
        $this->seed('story', 's1', ['title' => ['en' => 'One'], '_version' => 1]);

        $res = $this->send('POST', '/folio/story/s1', ['_locale' => 'en', 'title' => 'Changed', '_version' => '1', '_folio_next' => '/folio/memo']);

        $this->assertSame('/folio/memo', $res->getHeaderLine('Location'));
    }

    #[RunInSeparateProcess]
    public function test_a_singleton_stays_on_its_page(): void
    {
        $this->signIn();

        $res = $this->send('POST', '/folio/site/site', ['_locale' => 'en', 'tagline' => 'Hello']);

        $this->assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $this->assertSame('/folio/site?locale=en', $res->getHeaderLine('Location'));
        $page = (string) $this->send('GET', '/folio/site?locale=en')->getBody();
        preg_match('~folio-alert-success" role="status">([^<]*)<~', $page, $m);
        $this->assertSame('Draft saved.', $m[1] ?? null, 'the site settings publish too');
        // 0.102.1 (review): a framed editor with a side panel (site settings, a type without a
        // preview) lays main out as a flex row from 1280px too; the notice is the region above it.
        $this->assertStringNotContainsString('<div class="folio-split"', $page, 'a singleton has no split editor');
        $this->assertStringContainsString('folio-editor-frame has-side', $page, 'the framed editor with its side panel');
        $this->assertMatchesRegularExpression(
            '~<main class="folio-content[^"]*" id="folio-main" tabindex="-1"><div class="folio-flashes" data-folio-flashes><div class="folio-alert folio-alert-success" role="status">Draft saved.</div></div>~',
            $page,
        );
        $this->assertLessThan(strpos($page, '<div class="folio-editor-frame'), strpos($page, 'Draft saved.'));
    }

    /**
     * Every layout that makes main a flex container (the split editor; from 1280px the framed editor
     * with a side panel) keeps the notices region above it: one general rule stacks main whenever it
     * holds the region, and no .folio-content rule turns the direction back to a row.
     */
    public function test_main_stacks_the_notices_region_in_every_flex_layout(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../../assets/admin.css');

        $this->assertMatchesRegularExpression('~\.folio-content:has\(> \.folio-flashes\)\s*\{[^}]*flex-direction:\s*column~', $css);
        $this->assertMatchesRegularExpression('~\.folio-content > \.folio-flashes\s*\{[^}]*flex:\s*none~', $css);
        preg_match_all('~([^{}]*\.folio-content[^{}]*)\{([^}]*)\}~', $css, $rules, PREG_SET_ORDER);
        $flexMains = 0;
        foreach ($rules as [, $selector, $body]) {
            $this->assertDoesNotMatchRegularExpression('~flex-direction:\s*row|flex-flow:\s*row~', $body, trim($selector) . ' must not turn main back into a row');
            if (preg_match('~^\s*\.folio-content:has\([^{]*\)\s*$~', $selector) === 1 && preg_match('~display:\s*flex~', $body) === 1) {
                $flexMains++;
            }
        }
        $this->assertGreaterThanOrEqual(2, $flexMains, 'the split editor and the framed editor with a side panel (1280px+) both make main a flex container');
        $this->assertMatchesRegularExpression('~\.folio-content:has\(> \.folio-editor-frame\.has-side\) > \.folio-flashes\s*\{[^}]*padding~', $css, 'the framed editor zeroes main\'s padding; the region keeps its own');
    }

    #[RunInSeparateProcess]
    public function test_the_notice_after_a_save_sits_above_the_split_editor_not_in_it(): void
    {
        // 0.102.1: the flash was a flex item of main.folio-content, which the split editor lays out as
        // a row, so it took a column left of the form and narrowed it. It is now in its own region,
        // above the editor, and the block cards keep their summaries.
        $this->signIn();
        $a = 'aaaaaaaaaaaaaaaa';
        $this->seed('post', 'p1', ['title' => ['en' => 'One'], 'slug' => ['en' => 'one'], '_version' => 1,
            'sections' => ['_order' => [$a], $a => ['_block' => 'hero', 'headline' => ['en' => 'Welcome aboard']]]]);

        $res = $this->send('POST', '/folio/post/p1', ['_locale' => 'en', 'title' => 'Changed', 'slug' => 'one', '_version' => '1',
            'sections' => ['_order' => [$a], $a => ['_block' => 'hero', 'headline' => 'Welcome aboard']]]);
        $this->assertSame('/folio/post/p1/edit?locale=en', $res->getHeaderLine('Location'), (string) $res->getBody());

        $page = (string) $this->send('GET', '/folio/post/p1/edit?locale=en')->getBody();
        $this->assertStringContainsString('data-folio-split', $page, 'a routed type gets the split editor');
        $this->assertMatchesRegularExpression(
            '~<main class="folio-content[^"]*" id="folio-main" tabindex="-1"><div class="folio-flashes" data-folio-flashes><div class="folio-alert folio-alert-success" role="status">Draft saved.</div></div>~',
            $page,
            'the notice is in the notices region, the first thing in main',
        );
        $this->assertLessThan(strpos($page, '<div class="folio-split"'), strpos($page, 'Draft saved.'), 'above the editor, not inside it');
        $this->assertMatchesRegularExpression('~<span class="folio-block-summary">Welcome aboard</span>~', $page, 'the card names its block');

        $css = (string) file_get_contents(__DIR__ . '/../../assets/admin.css');
        $this->assertMatchesRegularExpression('~\.folio-content:has\(\.folio-split\)\s*\{[^}]*flex-direction:\s*column~', $css, 'the notices region stacks above the split, it is no column of it');
    }

    /** @param array<string, mixed> $data */
    private function seed(string $type, string $id, array $data): void
    {
        $dm = $this->session->container()->get(DataManager::class);
        $dm->saveType(DynamicRecord::fromArray($dm->getTypeRegistry()->get($type), ['uuid' => $id] + $data), false);
    }

    private function signIn(): void
    {
        $this->session = $this->app();
        $this->cookieJar()->clear(); // a new app: a new browser
        $f = new Psr17Factory();
        $page = (string) $this->cookieJar()->send($this->session, $f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
        $this->token = $m[1] ?? '';
        $login = $this->cookieJar()->send($this->session, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $this->token, 'email' => 'admin@site.test', 'password' => 'secret',
        ]));
        $this->assertSame(302, $login->getStatusCode());
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $uri, array $body = []): ResponseInterface
    {
        $req = (new Psr17Factory())->createServerRequest($method, $uri);
        if ($method !== 'GET') {
            $req = $req->withHeader('Sec-Fetch-Site', 'same-origin');
        }
        if ($method === 'POST') {
            $req = $req->withParsedBody(['_csrf_token' => $this->token] + $body);
        }

        return $this->cookieJar()->send($this->session, $req);
    }

    private function publisher(): Publisher
    {
        return $this->session->container()->get(Publisher::class);
    }
}
