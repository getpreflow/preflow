<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Testing\CarriesCookies;
use Preflow\Testing\ChecksFrameBalance;
use Preflow\Testing\Tests\Fixtures\State\Remember;
use Preflow\Testing\WebApplication;

require_once __DIR__ . '/Fixtures/State/Remember.php';

/** Whole-request tests: a session carries from one request to the next by its cookie. */
final class WebApplicationSessionTest extends TestCase
{
    use CarriesCookies;
    use ChecksFrameBalance;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_websession_' . bin2hex(random_bytes(4));
        @mkdir($this->dir . '/config', 0777, true);
        @mkdir($this->dir . '/app/pages', 0777, true);
        file_put_contents($this->dir . '/config/app.php', "<?php\nreturn ['name'=>'t','debug'=>0,'engine'=>'twig','key'=>'web-session-test-key-0123456789ab','url'=>'https://example.com'];\n");
        file_put_contents($this->dir . '/config/page_cache.php', "<?php\nreturn ['enabled' => false];\n");
        file_put_contents($this->dir . '/config/auth.php', "<?php\nreturn ['session' => ['cookie' => 'websession_test', 'secure' => false]];\n");
        file_put_contents($this->dir . '/app/pages/remember.twig', '<html><head></head><body>'
            . '{{ component(' . json_encode(Remember::class) . ') }}</body></html>');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** No ini_set() and no session_id(): the cookie the first response sets is all the next request needs. */
    #[RunInSeparateProcess]
    public function test_a_signed_in_session_carries_to_the_next_request_by_its_cookie(): void
    {
        $app = WebApplication::boot($this->dir);

        $first = $this->cookieJar()->send($app, new ServerRequest('GET', 'https://example.com/remember'));
        $page = (string) $first->getBody();
        $this->assertNotNull($this->cookieJar()->value('websession_test'), 'the response set the session cookie');

        $cookies = $this->cookieJar()->for('/--component/action');
        $kept = WebApplication::componentAction($app, $page, Remember::class, 'keep', cookies: $cookies);
        $this->assertStringContainsString('Remembered ada', (string) $kept->getBody());

        $said = WebApplication::componentAction($app, $page, Remember::class, 'say', cookies: $cookies);
        $this->assertSame(200, $said->getStatusCode(), (string) $said->getBody());
        $this->assertStringContainsString('Remembered ada', (string) $said->getBody(), 'the second request resumed the session');

        // handle(): the same cookie, the same session (its CSRF token is the page's).
        $again = $this->cookieJar()->send($app, new ServerRequest('GET', 'https://example.com/remember'));
        $this->assertSame(WebApplication::csrfTokenFrom($page), WebApplication::csrfTokenFrom((string) $again->getBody()));

        // Without the cookie it is another visitor.
        $stranger = WebApplication::componentAction($app, (string) (new \Preflow\Testing\CookieJar())->send($app, new ServerRequest('GET', 'https://example.com/remember'))->getBody(), Remember::class, 'say');
        $this->assertStringContainsString('Remembered nobody', (string) $stranger->getBody());
    }
}
