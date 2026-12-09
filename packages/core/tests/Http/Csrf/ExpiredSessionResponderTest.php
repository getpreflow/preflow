<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http\Csrf;

require_once __DIR__ . '/../../Fixtures/Pluggable/SignalDriver.php';

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\Csrf\ExpiredSessionResponder;
use Preflow\Core\Http\OldInput;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\I18n\Translator;
use Preflow\Testing\ArraySession;
use Psr\Http\Message\ServerRequestInterface;

final class ExpiredSessionResponderTest extends TestCase
{
    private ArraySession $session;

    private ?string $langDir = null;

    protected function setUp(): void
    {
        $this->session = new ArraySession();
        $this->session->start();
    }

    protected function tearDown(): void
    {
        if ($this->langDir !== null) {
            array_map('unlink', glob($this->langDir . '/*/*.php') ?: []);
            array_map('rmdir', glob($this->langDir . '/*') ?: []);
            rmdir($this->langDir);
        }
    }

    public function test_full_post_redirects_back_with_flash_and_old_input(): void
    {
        $response = (new ExpiredSessionResponder('en'))($this->post(['Referer' => 'https://site.test/contact?topic=help#form']));

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/contact?topic=help', $response->getHeaderLine('Location'));
        $this->assertSame('Your session had expired. Please send the form again.', $this->session->getFlash('warning'));
        $this->assertSame(['name' => 'Ada'], $this->session->getFlash(OldInput::FLASH_KEY));
    }

    /** A form that promises to store nothing (config/csrf.php forget_input) comes back empty, with the warning. */
    public function test_a_forgotten_path_keeps_no_old_input(): void
    {
        $config = \Preflow\Core\Http\Csrf\CsrfConfig::fromArray(['forget_input' => ['/contact']]);

        $response = (new ExpiredSessionResponder('en', config: $config))($this->post(['Referer' => 'https://site.test/contact']));

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('Your session had expired. Please send the form again.', $this->session->getFlash('warning'));
        $this->assertNull($this->session->getFlash(OldInput::FLASH_KEY), 'the message and e-mail are not kept');

        $other = \Preflow\Core\Http\Csrf\CsrfConfig::fromArray(['forget_input' => ['/con']]);
        (new ExpiredSessionResponder('en', config: $other))($this->post([]));
        $this->assertSame(['name' => 'Ada'], $this->session->getFlash(OldInput::FLASH_KEY), 'whole path segments only');
    }

    public function test_forgotten_fields_are_never_kept(): void
    {
        $config = \Preflow\Core\Http\Csrf\CsrfConfig::fromArray(['forget_fields' => ['name']]);
        $request = $this->post([])->withParsedBody(['name' => 'Ada', 'topic' => 'help', '_csrf_token' => 'old']);

        (new ExpiredSessionResponder('en', config: $config))($request);

        $this->assertSame(['topic' => 'help'], $this->session->getFlash(OldInput::FLASH_KEY));
    }

    /** The component call's own fields (state, token, values, region) are plumbing, not what the visitor typed. */
    public function test_an_expired_component_call_keeps_no_component_fields_as_old_input(): void
    {
        $request = $this->post([])->withParsedBody([
            'name' => 'Ada',
            \Preflow\Core\Http\Hypermedia\DrivesComponentActions::STATE_FIELD => ['Tally' => 'state'],
            \Preflow\Core\Http\Hypermedia\ActionCall::TOKEN_FIELD => 'token',
        ]);

        (new ExpiredSessionResponder('en'))($request);

        $this->assertSame(['name' => 'Ada'], $this->session->getFlash(OldInput::FLASH_KEY));
    }

    public function test_foreign_referer_redirects_home(): void
    {
        $responder = new ExpiredSessionResponder('en');

        foreach (['https://evil.test/contact', 'http://site.test/contact', 'https://site.test:8443/contact', ''] as $referer) {
            $response = $responder($this->post($referer !== '' ? ['Referer' => $referer] : []));
            $this->assertSame(303, $response->getStatusCode());
            $this->assertSame('/', $response->getHeaderLine('Location'), $referer);
        }
        // Same-origin paths that a browser would read as another host.
        $this->assertSame('/evil.test/x', $responder($this->post(['Referer' => 'https://site.test//evil.test/x']))->getHeaderLine('Location'));
        $this->assertSame('/evil.test/x', $responder($this->post(['Referer' => 'https://site.test/\\evil.test/x']))->getHeaderLine('Location'));
    }

    public function test_referer_of_the_app_url_goes_back_behind_a_tls_proxy(): void
    {
        // The proxy forwards http://internal:8080, the browser sent the public page as Referer.
        $responder = new ExpiredSessionResponder('en', null, 'https://example.com');
        $request = fn (string $referer) => (new Psr17Factory())->createServerRequest('POST', 'http://internal:8080/contact')
            ->withHeader('Referer', $referer)
            ->withAttribute(SessionInterface::class, $this->session);

        $this->assertSame('/contact?topic=help', $responder($request('https://example.com/contact?topic=help'))->getHeaderLine('Location'));
        $this->assertSame('/contact', $responder($request('http://internal:8080/contact'))->getHeaderLine('Location'));
        $this->assertSame('/', $responder($request('https://evil.test/contact'))->getHeaderLine('Location'));
    }

    public function test_htmx_gets_refresh(): void
    {
        $response = (new ExpiredSessionResponder('en', null, null, self::htmx()))($this->post(['HX-Request' => 'true', 'Referer' => 'https://site.test/contact']));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('true', $response->getHeaderLine('HX-Refresh'));
        $this->assertSame('', $response->getHeaderLine('Location'));
        $this->assertSame('Your session had expired. Please send the form again.', $this->session->getFlash('warning'));
        $this->assertSame(['name' => 'Ada'], $this->session->getFlash(OldInput::FLASH_KEY));
    }

    public function test_another_clients_request_is_told_to_reload_its_way(): void
    {
        $clients = new \Preflow\Core\Http\Hypermedia\HypermediaProtocols();
        $clients->add(new \Preflow\Core\Tests\Fixtures\Pluggable\SignalDriver(new \Preflow\View\AssetCollector(new \Preflow\View\NonceGenerator())));
        $responder = new ExpiredSessionResponder('en', null, null, $clients);

        $told = $responder($this->post(['Signal-Request' => 'true', 'Referer' => 'https://site.test/contact']));
        $this->assertSame(204, $told->getStatusCode());
        $this->assertSame('reload', $told->getHeaderLine('Signal-Location'));
        $this->assertSame('', $told->getHeaderLine('HX-Refresh'));

        // An htmx header means nothing to this app: back to the form.
        $this->assertSame(303, $responder($this->post(['HX-Request' => 'true', 'Referer' => 'https://site.test/contact']))->getStatusCode());
    }

    public function test_json_gets_409(): void
    {
        $response = (new ExpiredSessionResponder('en'))($this->post(['Accept' => 'application/json']));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(['error' => 'session_expired'], json_decode((string) $response->getBody(), true));
        $this->assertNull($this->session->getFlash('warning'));
    }

    public function test_message_follows_the_request_locale_then_the_app_locale(): void
    {
        $responder = new ExpiredSessionResponder('fr');

        $responder($this->post([])->withAttribute('locale', 'de'));
        $this->assertSame('Deine Sitzung war abgelaufen. Bitte sende das Formular noch einmal.', $this->session->getFlash('warning'));

        $responder($this->post([])->withAttribute('locale', 'it'));
        $this->assertSame('La sessione era scaduta. Invia di nuovo il modulo.', $this->session->getFlash('warning'));

        $responder($this->post([]));
        $this->assertSame('Votre session avait expiré. Veuillez renvoyer le formulaire.', $this->session->getFlash('warning'));

        $responder($this->post([])->withAttribute('locale', 'ja'));
        $this->assertSame('Your session had expired. Please send the form again.', $this->session->getFlash('warning'));
    }

    public function test_site_translation_wins(): void
    {
        $this->langDir = sys_get_temp_dir() . '/preflow-expired-' . bin2hex(random_bytes(4));
        mkdir($this->langDir . '/de', 0777, true);
        file_put_contents($this->langDir . '/de/csrf.php', "<?php\nreturn ['session_expired' => 'Zu lange gewartet.'];\n");
        $translator = new Translator($this->langDir, 'de', 'de');
        $responder = new ExpiredSessionResponder('de', static fn () => $translator);

        $responder($this->post([])->withAttribute('locale', 'de'));
        $this->assertSame('Zu lange gewartet.', $this->session->getFlash('warning'));

        // No site text in English: the built-in one.
        $responder($this->post([])->withAttribute('locale', 'en'));
        $this->assertSame('Your session had expired. Please send the form again.', $this->session->getFlash('warning'));
    }

    /** @param array<string, string> $headers */
    private function post(array $headers): ServerRequestInterface
    {
        $request = (new Psr17Factory())->createServerRequest('POST', 'https://site.test/contact')
            ->withParsedBody(['name' => 'Ada', 'password' => 'secret', '_csrf_token' => 'old'])
            ->withAttribute(SessionInterface::class, $this->session);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /** htmx as the app's hypermedia client (what core binds by default). */
    private static function htmx(): \Preflow\Core\Http\Hypermedia\HypermediaProtocols
    {
        $protocols = new \Preflow\Core\Http\Hypermedia\HypermediaProtocols();
        $protocols->add(new \Preflow\Htmx\HtmxDriver(new \Preflow\Htmx\ResponseHeaders()));

        return $protocols;
    }
}
