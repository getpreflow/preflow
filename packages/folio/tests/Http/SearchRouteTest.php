<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Media\MediaLibrary;
use Preflow\Testing\ChecksFrameBalance;

/**
 * GET {prefix}/_search?q= (the ⌘K palette's records, SearchController): records of the types the
 * person may view ({type}.view) that the sidebar lists, at most 5 per type and 40 in all, then the
 * assets with assets.view. Any signed-in staff member reaches it; what they may not open is never in
 * the answer (Review Focus 1).
 */
final class SearchRouteTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

    use ChecksFrameBalance;

    use PublishingScaffold;

    private ?Application $session = null;

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->writeModel('event', [
            'label' => 'Events',
            'fields' => ['name' => ['type' => 'string']],
        ]);
        $this->writeModel('hidden_thing', [
            'label' => 'Hidden things',
            'nav' => false,
            'fields' => ['name' => ['type' => 'string']],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    private function seed(): void
    {
        $this->working('post', 'p1', ['title' => ['en' => 'Spring launch'], 'slug' => ['en' => 'spring']]);
        $this->working('post', 'p2', ['title' => ['en' => 'Autumn notes'], 'slug' => ['en' => 'autumn']]);
        $this->working('event', 'e1', ['name' => 'Spring fair']);
        $this->working('hidden_thing', 'h1', ['name' => 'Spring secret']);
        $this->working('site', 'site', ['tagline' => ['en' => 'Spring everywhere']]);
        $f = new Psr17Factory();
        $png = (function (): string {
            $image = imagecreatetruecolor(20, 10);
            ob_start();
            imagepng($image);

            return (string) ob_get_clean();
        })();
        $this->app()->container()->get(MediaLibrary::class)->upload(
            $f->createUploadedFile($f->createStream($png), strlen($png), UPLOAD_ERR_OK, 'spring-meadow.png'),
            null,
        );
    }

    /** @return array{groups: list<array{type: string, label: string, family: ?string, icon: string, items: list<array{id: string, title: string, url: string}>}>} */
    private function search(string $q): array
    {
        $res = $this->cookieJar()->send($this->session, (new Psr17Factory())->createServerRequest('GET', '/folio/_search?q=' . rawurlencode($q))->withHeader('Accept', 'application/json'));
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $this->assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));

        return json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function types(array $answer): array
    {
        return array_column($answer['groups'], 'type');
    }

    #[RunInSeparateProcess]
    public function test_hits_only_for_viewable_types(): void
    {
        $this->seed();

        $this->signIn(['post.view']);
        $answer = $this->search('spring');
        $this->assertSame(['post'], self::types($answer), 'no events, no assets, no type outside the sidebar, no singleton');
        $this->assertSame([['id' => 'p1', 'title' => 'Spring launch', 'url' => '/folio/post/p1/edit']], $answer['groups'][0]['items']);
        $this->assertSame('Posts', $answer['groups'][0]['label']);
        $this->assertSame('page', $answer['groups'][0]['family']);
        $body = json_encode($answer);
        foreach (['Spring fair', 'Spring secret', 'spring-meadow', 'Spring everywhere'] as $other) {
            $this->assertStringNotContainsString($other, (string) $body, 'nothing the person cannot open');
        }
    }

    #[RunInSeparateProcess]
    public function test_every_viewable_type_then_the_assets(): void
    {
        $this->seed();
        $this->signIn(['event.view', 'post.view', 'assets.view', 'hidden_thing.view', 'site.view']);
        $answer = $this->search('Spring');

        $this->assertSame(['event', 'post', 'assets'], self::types($answer), 'records in sidebar order (one section, by name), assets last');
        $this->assertSame('Spring fair', $answer['groups'][0]['items'][0]['title']);
        $assets = $answer['groups'][2];
        $this->assertSame('Assets', $assets['label']);
        $this->assertSame('asset', $assets['family']);
        $this->assertCount(1, $assets['items']);
        $this->assertStringStartsWith('/folio/assets/', $assets['items'][0]['url']);
        $this->assertStringContainsString('spring-meadow', $assets['items'][0]['title']);
    }

    #[RunInSeparateProcess]
    public function test_a_short_term_finds_nothing_and_caps_hold(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->working('post', "p{$i}", ['title' => ['en' => "Spring {$i}"], 'slug' => ['en' => "s{$i}"]]);
        }
        $this->signIn(['post.view']);

        $this->assertSame(['groups' => []], $this->search('s'));
        $this->assertSame(['groups' => []], $this->search('  '));
        $this->assertCount(5, $this->search('spring')['groups'][0]['items'], 'at most 5 per type');
    }

    #[RunInSeparateProcess]
    public function test_any_signed_in_person_reaches_it(): void
    {
        $this->seed();
        $this->signIn([]);
        $this->assertSame(['groups' => []], $this->search('spring'), 'no permission: an empty answer, not a 403');
    }

    #[RunInSeparateProcess]
    public function test_signed_out_is_refused_like_other_staff_routes(): void
    {
        $this->seed();
        $this->writeAuth(['post.view', 'assets.view']);
        $res = $this->cookieJar()->send($this->app(), (new Psr17Factory())->createServerRequest('GET', '/folio/_search?q=spring')->withHeader('Accept', 'application/json'));

        $this->assertNotSame(200, $res->getStatusCode());
        $this->assertContains($res->getStatusCode(), [302, 401, 403], 'to the login, or refused');
        $this->assertStringNotContainsString('Spring launch', (string) $res->getBody());
    }

    /**
     * A type that searches its values (0.95, "searchValues") with a field its show_when hides: the
     * hidden-field re-ask (RecordSearch) keeps the search text, so a word in a block of a blocks
     * field or of the page's areas finds the record; a hidden block field's word does not.
     */
    #[RunInSeparateProcess]
    public function test_folio_search_finds_a_block_word(): void
    {
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\HeroBlock\\HeroBlock::class, \\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\TradeoffNoteBlock::class, \\Preflow\\Folio\\Tests\\Fixtures\\Blocks\\OfferBlock::class], "
            . "'layouts' => [\\Preflow\\Folio\\Tests\\Fixtures\\Layouts\\Standard::class]];\n");
        $fields = [
            'name' => ['type' => 'string'],
            'kind' => ['type' => 'select', 'options' => ['text' => 'Text', 'link' => 'Link']],
            'button_url' => ['type' => 'string', 'show_when' => ['field' => 'kind', '=' => 'link']],
        ];
        // Words in a blocks field, and words only in the page's areas (no field of the type gives words).
        $this->writeModel('story', ['label' => 'Stories', 'searchValues' => true, 'fields' => $fields + ['sections' => ['type' => 'blocks']]]);
        $this->writeModel('landing', ['label' => 'Landings', 'searchValues' => true, 'layouts' => ['allowed' => ['standard'], 'default' => 'standard'], 'fields' => $fields]);
        $hero = static fn (string $uid, string $headline): array => ['_uid' => $uid, '_block' => 'hero', 'headline' => ['en' => $headline], 'intro' => ['en' => ''], 'tradeoff' => []];
        // Each has the address hidden (kind text), so RecordSearch asks again on the shown fields.
        $this->working('story', 's1', ['name' => 'Harbour', 'kind' => 'text', 'button_url' => '/x', 'sections' => [$hero('a1a1a1a1a1a1a1a1', 'Lighthouse tours')]]);
        $this->working('story', 's2', ['name' => 'Bay', 'kind' => 'text', 'button_url' => '/z', 'sections' => [
            ['_uid' => 'c3c3c3c3c3c3c3c3', '_block' => 'offer', 'kind' => 'text', 'button_url' => '/lighthouse-path', 'button_label' => ['en' => 'Lighthouse hidden']],
        ]]);
        $this->working('landing', 'l1', ['name' => 'Coast', 'kind' => 'text', 'button_url' => '/y', '_layout' => 'standard', '_areas' => ['main' => [$hero('b2b2b2b2b2b2b2b2', 'Pelican lighthouse')]]]);
        $this->signIn(['landing.view', 'story.view']);

        $answer = $this->search('lighthouse');
        $found = [];
        foreach ($answer['groups'] as $group) {
            foreach ($group['items'] as $item) {
                $found[] = $group['type'] . '/' . $item['id'];
            }
        }
        sort($found);
        $this->assertSame(['landing/l1', 'story/s1'], $found, 'a block word and an area\'s block word find the record; a hidden block field\'s word does not');
    }

    /** @param list<string> $permissions the one role's permissions */
    private function signIn(array $permissions): void
    {
        $this->writeAuth($permissions);
        $this->login();
    }

    /** @param list<string> $permissions */
    private function writeAuth(array $permissions): void
    {
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'config']],
            'providers' => ['config' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => [
                ['email' => 'admin@site.test', 'password_hash' => $hash, 'roles' => ['admin']],
            ]]],
            'session' => ['cookie' => 'folio_search_test', 'path' => '/', 'secure' => false],
        ], true) . ";\n");
        $this->write('config/roles.php', "<?php\nreturn " . var_export(['staff' => ['admin' => $permissions]], true) . ";\n");
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\Roles\\RolesServiceProvider::class];\n");
    }

    private function login(): void
    {
        $this->session = $this->app();
        $this->cookieJar()->clear(); // a new app: a new browser
        $f = new Psr17Factory();
        $page = (string) $this->cookieJar()->send($this->session, $f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
        $login = $this->cookieJar()->send($this->session, $f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $m[1] ?? '', 'email' => 'admin@site.test', 'password' => 'secret',
        ]));
        $this->assertSame(302, $login->getStatusCode());
    }
}
