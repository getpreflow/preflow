<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\PageCache\PageCacheConfig;
use Preflow\Core\PageCache\PageCacheMiddleware;
use Preflow\Testing\Tests\Fixtures\State\Greeter;
use Preflow\Testing\Tests\Fixtures\State\Note;
use Preflow\Testing\Tests\Fixtures\State\SiteForm;
use Preflow\Testing\Tests\Fixtures\State\Tally;
use Preflow\Testing\Tests\Fixtures\State\Visitor;
use Preflow\Testing\WebApplication;
use Preflow\Testing\ChecksFrameBalance;

require_once __DIR__ . '/Fixtures/State/Tally.php';
require_once __DIR__ . '/Fixtures/State/Greeter.php';
require_once __DIR__ . '/Fixtures/State/Note.php';
require_once __DIR__ . '/Fixtures/State/SiteForm.php';
require_once __DIR__ . '/Fixtures/State/Visitor.php';
require_once __DIR__ . '/Fixtures/State/TenantMarker.php';

final class WebApplicationTest extends TestCase
{
    use ChecksFrameBalance;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_webapp_' . bin2hex(random_bytes(4));
        @mkdir($this->dir . '/config', 0777, true);
        @mkdir($this->dir . '/app/pages', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'web-application-test-key-0123456','url'=>'https://example.com'];\n");
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => true, 'explain' => true];\n");
        file_put_contents($this->dir . '/app/pages/page.twig', '<p>{{ request.query.who|default("") }}</p>');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[RunInSeparateProcess]
    public function test_boots_for_the_web_and_verifies_every_store(): void
    {
        $_SESSION = ['left' => 'by an earlier test'];
        $app = WebApplication::boot($this->dir);
        $this->assertFalse(isset($_SESSION), 'a leftover $_SESSION outside an active session is unset');
        $this->assertTrue($app->container()->bound(PageCacheMiddleware::class), 'the cache serves: web mode');
        $this->assertSame(PageCacheConfig::VERIFY_ALWAYS, $app->container()->get(PageCacheConfig::class)->verify);

        $response = $app->handle(new ServerRequest('GET', 'https://example.com/page'));
        $this->assertSame('miss', $response->getHeaderLine('X-Page-Cache'));
        $this->assertSame('hit', WebApplication::boot($this->dir)->handle(new ServerRequest('GET', 'https://example.com/page'))->getHeaderLine('X-Page-Cache'));
    }

    #[RunInSeparateProcess]
    public function test_assert_page_cacheable_passes_for_a_page_every_visitor_gets_alike(): void
    {
        WebApplication::assertPageCacheable(WebApplication::boot($this->dir), '/page');

        $this->assertNull(WebApplication::boot($this->dir)->handle(new ServerRequest('GET', 'https://example.com/page'))->getHeaderLine('X-Page-Cache-Skip') ?: null);
    }

    #[RunInSeparateProcess]
    public function test_assert_page_cacheable_fails_with_reason(): void
    {
        file_put_contents($this->dir . '/app/pages/random.twig', '<p>{{ random(1000000000) }}</p>');

        try {
            WebApplication::assertPageCacheable(WebApplication::boot($this->dir), '/random');
            $this->fail('A page that differs per visitor must fail the assertion.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $this->assertStringContainsString('/random', $e->getMessage());
            $this->assertStringContainsString('differs', $e->getMessage(), 'the reason');
            $this->assertStringContainsString('live block', $e->getMessage(), 'the hint');
        }
    }

    #[RunInSeparateProcess]
    public function test_assert_page_cacheable_says_when_the_cache_is_off(): void
    {
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");

        try {
            WebApplication::assertPageCacheable(WebApplication::boot($this->dir), '/page');
            $this->fail('With the cache off the assertion must fail.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $this->assertStringContainsString('The page cache is off for this app', $e->getMessage());
        }
    }

    private function statefulApp(): \Preflow\Core\Application
    {
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");
        file_put_contents($this->dir . '/app/pages/tally.twig', '<html><head></head><body>'
            . '{{ component(' . json_encode(Tally::class) . ', {start: 4}) }}</body></html>');

        return WebApplication::boot($this->dir);
    }

    #[RunInSeparateProcess]
    public function test_calls_an_action_on_a_scoped_page_through_the_scopes_middleware(): void
    {
        file_put_contents($this->dir . '/config/scopes.php', "<?php\nreturn ['/t/{tenant}' => [" . var_export(\Preflow\Testing\Tests\Fixtures\State\TenantMarker::class, true) . "]];\n");
        @mkdir($this->dir . '/app/pages/t/[tenant]', 0777, true);
        file_put_contents($this->dir . '/app/pages/t/[tenant]/tally.twig', '<html><head></head><body>{{ component(' . json_encode(Tally::class) . ', {start: 4}) }}</body></html>');
        $app = $this->statefulApp();
        $page = (string) $app->handle(new ServerRequest('GET', 'https://example.com/t/acme/tally'))->getBody();
        \Preflow\Testing\Tests\Fixtures\State\TenantMarker::$seen = [];

        $response = WebApplication::componentAction(WebApplication::boot($this->dir), $page, Tally::class, 'bump', ['by' => 3], scopePrefix: '/t/acme');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('Tally 7', (string) $response->getBody());
        $this->assertSame(['acme'], \Preflow\Testing\Tests\Fixtures\State\TenantMarker::$seen, 'the scope\'s middleware ran for the call');
    }

    private function page(): string
    {
        return (string) $this->statefulApp()->handle(new ServerRequest('GET', 'https://example.com/tally'))->getBody();
    }

    #[RunInSeparateProcess]
    public function test_calls_an_action_like_the_page_does(): void
    {
        $page = $this->page();

        $response = WebApplication::componentAction(WebApplication::boot($this->dir), $page, Tally::class, 'bump', ['by' => 3]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('Tally 7', (string) $response->getBody());
    }

    #[RunInSeparateProcess]
    public function test_missing_component_lists_the_ones_on_the_page(): void
    {
        $page = $this->page();
        $id = (new Tally())->getComponentId();
        $other = new Tally();
        $other->setProps(['key' => 'other']);
        $otherId = $other->getComponentId();

        try {
            WebApplication::componentAction(WebApplication::boot($this->dir), $page, Tally::class, 'bump', [], 'other');
            $this->fail('A component whose state is not on the page must fail.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $this->assertStringContainsString($otherId, $e->getMessage());
            $this->assertStringContainsString($id, $e->getMessage(), 'the ones on the page');
        }
    }

    #[RunInSeparateProcess]
    public function test_returned_state_can_be_used_for_the_next_call(): void
    {
        $page = $this->page();
        $id = (new Tally())->getComponentId();

        $first = (string) WebApplication::componentAction(WebApplication::boot($this->dir), $page, Tally::class, 'bump', ['by' => 2])->getBody();
        $this->assertStringContainsString('Tally 6', $first);
        $next = WebApplication::stateFrom($first, $id);
        $this->assertNotNull($next, 'the answer carries the new state');
        $this->assertNull(WebApplication::stateFrom($page, 'Nope-00000000'));

        // The next call is made from the answer: its state update and its calls (with their CSRF token).
        $again = (string) WebApplication::componentAction(
            WebApplication::boot($this->dir),
            $first,
            Tally::class,
            'bump',
            ['by' => 5],
        )->getBody();

        $this->assertStringContainsString('Tally 11', $again);
    }

    #[RunInSeparateProcess]
    public function test_calls_an_action_of_a_component_without_state_with_its_props(): void
    {
        $app = WebApplication::boot($this->dir);

        // No carrier needed: any page of the app with a call gives the CSRF token.
        $page = $this->page();
        $answer = (string) WebApplication::componentAction($app, $page, Greeter::class, 'greet', ['name' => 'Ada'], props: ['greeting' => 'Hello'])->getBody();
        $this->assertStringContainsString('Hello, Ada', $answer, 'the prop and the param');

        $keyed = (string) WebApplication::componentAction(WebApplication::boot($this->dir), $page, Greeter::class, 'greet', ['name' => 'Bo'], 'k1', props: ['greeting' => 'Hi'])->getBody();
        $this->assertStringContainsString('Hi, Bo', $keyed);
        $this->assertStringContainsString('Greeter-', $keyed);
        $this->assertStringContainsString('-k1', $keyed, 'the key is part of the id');
    }

    #[RunInSeparateProcess]
    public function test_a_localised_page_calls_through_its_prefix(): void
    {
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'web-application-test-key-0123456','url'=>'https://example.com','locale'=>'en'];\n");
        file_put_contents($this->dir . '/config/i18n.php', "<?php\nreturn ['default'=>'en','available'=>['en','de']];\n");
        $page = $this->page();
        $app = WebApplication::boot($this->dir);

        $answer = WebApplication::componentAction($app, $page, Greeter::class, 'greet', ['name' => 'Eva'], localePrefix: '/de', props: ['greeting' => 'Hallo']);

        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $this->assertStringContainsString('Hallo, Eva', (string) $answer->getBody());
    }

    #[RunInSeparateProcess]
    public function test_an_action_sees_the_cookies_it_is_given(): void
    {
        $page = $this->page();
        $with = (string) WebApplication::componentAction(WebApplication::boot($this->dir), $page, Visitor::class, 'hello', cookies: ['visitor' => 'ada', 'theme' => 'dark'])->getBody();
        $this->assertStringContainsString('Visitor ada', $with);
        $this->assertStringContainsString('header visitor=ada; theme=dark', $with, 'the Cookie header carries them as a browser sends them');

        $without = (string) WebApplication::componentAction(WebApplication::boot($this->dir), $page, Visitor::class, 'hello')->getBody();
        $this->assertStringContainsString('Visitor none / header ', $without, 'no cookies by default');
    }

    #[RunInSeparateProcess]
    public function test_props_are_refused_for_a_component_with_state(): void
    {
        try {
            WebApplication::componentAction($this->statefulApp(), $this->page(), Tally::class, 'bump', props: ['start' => 1]);
            $this->fail('Props for a component with state must fail.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $this->assertStringContainsString('has state', $e->getMessage());
        }
    }

    /**
     * A short post call on a component without state sends its token in the body (0.88): its
     * 6000-character prop never reaches the URL, and the action runs as htmx sends it.
     */
    #[RunInSeparateProcess]
    public function test_a_post_call_with_large_props_sends_its_token_in_the_body(): void
    {
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");
        file_put_contents($this->dir . '/app/pages/note.twig', '<html><head></head><body>'
            . '{{ component(' . json_encode(Note::class) . ', {text: "' . str_repeat('x', 6000) . '"}) }}</body></html>');
        $page = (string) WebApplication::boot($this->dir)->handle(new ServerRequest('GET', 'https://example.com/note'))->getBody();

        $this->assertSame(1, preg_match('/<button ([^>]*)>Save/', $page, $button), $page);
        preg_match_all('/([a-z-]+)="([^"]*)"/', $button[1], $found, PREG_SET_ORDER);
        $attributes = [];
        foreach ($found as [, $name, $value]) {
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $this->assertSame('/--component/action', $attributes['hx-post'], 'no token in the URL');
        $body = json_decode($attributes['hx-vals'], true);
        $this->assertIsArray($body);
        $this->assertGreaterThan(6000, strlen($body['_component_token']), 'the token carries the props');

        // As htmx sends it: the hx-vals as the form body, the hx-headers as headers, to the URL of hx-post.
        $answer = WebApplication::boot($this->dir)->handle(
            (new ServerRequest('POST', 'https://example.com' . $attributes['hx-post'], ['HX-Request' => 'true'] + json_decode($attributes['hx-headers'], true)))->withParsedBody($body),
        );
        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $this->assertStringContainsString('Saved 6000 characters, params: tag', (string) $answer->getBody(), 'the action ran with its props; _component_token is no param');
    }

    /** A page rendered before 0.88 has the token in the URL: its calls still run. */
    #[RunInSeparateProcess]
    public function test_a_call_with_the_token_in_the_url_still_runs(): void
    {
        $app = WebApplication::boot($this->dir);
        $note = new Note();
        $note->setProps(['text' => 'short']);
        $token = $app->container()->get(\Preflow\Htmx\ComponentToken::class)->encodeFor($note, 'save');

        $answer = $app->handle((new ServerRequest('POST', 'http://localhost/--component/action?token=' . urlencode($token), ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin']))
            ->withParsedBody(['tag' => 'y']));

        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $this->assertStringContainsString('Saved 5 characters, params: tag', (string) $answer->getBody());
    }

    /** componentAction() sends the token in the body, as the page's post call does. */
    #[RunInSeparateProcess]
    public function test_component_action_sends_the_token_in_the_body(): void
    {
        $answer = WebApplication::componentAction(WebApplication::boot($this->dir), $this->page(), Note::class, 'save', ['tag' => 'y'], props: ['text' => str_repeat('x', 6000)]);

        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $this->assertStringContainsString('Saved 6000 characters, params: tag', (string) $answer->getBody(), '_component_token is no param');
    }

    /**
     * A site's own form token named `_token` in a form that is a call element reaches the action:
     * the call's token travels as `_component_token`, so htmx (whose hx-vals replace form fields of
     * the same name) leaves the site's field alone, and the endpoint passes it on.
     */
    #[RunInSeparateProcess]
    public function test_a_sites_own_token_field_reaches_the_action(): void
    {
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");
        file_put_contents($this->dir . '/app/pages/send.twig', '<html><head></head><body>'
            . '{{ component(' . json_encode(SiteForm::class) . ') }}</body></html>');
        $page = (string) WebApplication::boot($this->dir)->handle(new ServerRequest('GET', 'https://example.com/send'))->getBody();

        $this->assertSame(1, preg_match('/<form ([^>]*)>(.*?)<\/form>/s', $page, $form), $page);
        preg_match_all('/([a-z-]+)="([^"]*)"/', $form[1], $found, PREG_SET_ORDER);
        $attributes = [];
        foreach ($found as [, $name, $value]) {
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $vals = json_decode($attributes['hx-vals'], true);
        $this->assertIsArray($vals);
        $this->assertArrayHasKey(\Preflow\Core\Http\Hypermedia\ActionCall::TOKEN_FIELD, $vals);
        $this->assertArrayNotHasKey('_token', $vals, "the call's token never takes the site's field name");

        // As htmx sends it: the form's fields, then the hx-vals over them; the page's CSRF token.
        $csrf = WebApplication::csrfTokenFrom($page);
        $this->assertNotNull($csrf);
        $answer = WebApplication::boot($this->dir)->handle(
            (new ServerRequest('POST', 'https://example.com' . $attributes['hx-post'], ['HX-Request' => 'true', 'X-CSRF-Token' => $csrf]))
                ->withParsedBody(array_replace(['_token' => 'site-form-token'], $vals)),
        );
        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $this->assertStringContainsString('Sent with form token site-form-token', (string) $answer->getBody());
    }

    /**
     * componentAction() sends the CSRF token the page's calls carry, as the browser does (0.104):
     * with a session the call passes on it, and fails on another one.
     */
    #[RunInSeparateProcess]
    public function test_component_action_sends_the_pages_csrf_token(): void
    {
        file_put_contents($this->dir . '/config/auth.php', "<?php\nreturn ['session' => ['cookie' => 'webapp_test', 'secure' => false]];\n");
        $app = $this->statefulApp();
        $page = (string) $app->handle(new ServerRequest('GET', 'https://example.com/tally'))->getBody();
        $session = $app->container()->get(\Preflow\Core\Http\Session\SessionInterface::class);
        $token = WebApplication::csrfTokenFrom($page);
        $this->assertSame(\Preflow\Core\Http\Csrf\CsrfToken::fromSession($session)?->getValue(), $token, "the session's token, read from the page");

        // The same app: one PHP session per process, resumed by its cookie.
        $cookies = ['webapp_test' => $session->getId()];
        $answer = WebApplication::componentAction($app, $page, Tally::class, 'bump', ['by' => 3], cookies: $cookies);
        $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $this->assertStringContainsString('Tally 7', (string) $answer->getBody());

        $forged = str_replace((string) $token, str_repeat('0', 64), $page);
        $this->assertSame(403, WebApplication::componentAction($app, $forged, Tally::class, 'bump', cookies: $cookies)->getStatusCode(), 'another token is refused');
    }

    #[RunInSeparateProcess]
    public function test_component_action_needs_a_page_with_a_csrf_token(): void
    {
        try {
            WebApplication::componentAction(WebApplication::boot($this->dir), '<p>no calls here</p>', Greeter::class, 'greet', props: ['greeting' => 'Hi']);
            $this->fail('A page without a CSRF token must fail.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $this->assertStringContainsString('no CSRF token', $e->getMessage());
            $this->assertStringContainsString('X-CSRF-Token', $e->getMessage());
        }
    }
}
