<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Analytics;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Data\Migration\MigrationRegistry;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Testing\ChecksFrameBalance;
use Psr\Http\Message\ResponseInterface;

/**
 * GET {prefix}/analytics (Analytics\Dashboard, the built-in extension "analytics"): in the sidebar
 * under Dashboard for those holding analytics.view, 403 for everyone else; off and not-migrated
 * say what to do; a wrong custom period falls back to 30 days with a message.
 */
final class DashboardScreenTest extends TestCase
{
    use ChecksFrameBalance;

    use PublishingScaffold;

    private ?Application $session = null;

    /** @var list<string> */
    private array $permissions = ['folio.dashboard', 'analytics.view'];

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    /** @param array<string, mixed> $analytics config/analytics.php */
    private function install(array $analytics, bool $migrate): void
    {
        $this->write('vendor/composer/installed.json', '{"packages": [{"name": "preflow/analytics"}]}');
        $this->write('config/folio/extensions.json', '{"enabled": {"analytics": {"disabled_parts": []}}}');
        $this->write('config/analytics.php', "<?php\nreturn " . var_export($analytics, true) . ";\n");
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Folio\\FolioServiceProvider::class, \\Preflow\\Roles\\RolesServiceProvider::class, \\Preflow\\Analytics\\AnalyticsServiceProvider::class];\n");
        $this->configureAuth();
        if ($migrate) {
            $steps = $this->app()->container()->get(MigrationRegistry::class)->steps();
            $steps['analytics.tables']();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }
    }

    #[RunInSeparateProcess]
    public function test_staff_with_analytics_view_see_it_under_dashboard(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $dashboard = $this->screen('/folio');
        $this->assertMatchesRegularExpression('#<a href="/folio/analytics"[^>]*>.*?<span>Analytics</span>.*?</a>#s', $dashboard, 'the sidebar item');
        $nav = (string) substr($dashboard, (int) strpos($dashboard, '<nav'), 3000);
        $this->assertLessThan((int) strpos($nav, '/folio/analytics'), (int) strpos($nav, '/folio"'), 'directly after the Dashboard link');

        $html = $this->screen('/folio/analytics');
        $this->assertStringContainsString('<title>Folio — Analytics</title>', $html);
        $this->assertStringContainsString('<form class="folio-analytics-period" method="get" action="/folio/analytics" data-folio-autosubmit>', $html);
        $this->assertStringContainsString('<option value="30d" selected>', $html, 'the default period');
        $this->assertStringContainsString('<option value="visitors" selected>', $html);
        $this->assertStringNotContainsString('style=', $html);
    }

    #[RunInSeparateProcess]
    public function test_without_the_permission_there_is_no_item_and_403(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard']);

        $this->assertStringNotContainsString('/folio/analytics', $this->screen('/folio'));
        $this->assertSame(403, $this->send('/folio/analytics')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_off_says_how_to_turn_it_on(): void
    {
        $this->install(['enabled' => false], migrate: false);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $html = html_entity_decode($this->screen('/folio/analytics'), ENT_QUOTES);

        $this->assertStringContainsString('Analytics is off.', $html);
        $this->assertStringContainsString("'enabled' => true", $html);
        $this->assertStringContainsString('config/analytics.php', $html);
        $this->assertStringNotContainsString('folio-analytics-chart', $html);
        $this->assertStringNotContainsString('folio-analytics-period', $html);
    }

    #[RunInSeparateProcess]
    public function test_not_migrated_says_to_migrate(): void
    {
        $this->install(['enabled' => true], migrate: false);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $html = $this->screen('/folio/analytics');

        $this->assertStringContainsString('php preflow migrate', $html);
        $this->assertStringNotContainsString('Analytics is off.', $html);
        $this->assertStringNotContainsString('folio-analytics-chart', $html);
    }

    #[RunInSeparateProcess]
    public function test_a_wrong_custom_period_falls_back_with_a_message(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $html = $this->screen('/folio/analytics?period=custom&from=2026-12-05&to=2026-12-01');

        $this->assertStringContainsString('<p class="folio-analytics-problem" role="alert">The start date is after the end date. Showing the last 30 days.</p>', $html);
        $this->assertStringContainsString('<option value="30d" selected>', $html);
        $this->assertStringNotContainsString('<option value="custom" selected>', $html);
    }

    #[RunInSeparateProcess]
    public function test_the_chart_marks_today_as_provisional(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $html = $this->screen('/folio/analytics');

        $this->assertMatchesRegularExpression('#<svg[^>]*class="folio-analytics-chart"[^>]*role="img"[^>]*aria-label="[^"]+"#', $html);
        $this->assertSame(30, substr_count($html, 'class="folio-analytics-bar'), 'one bar per day, an empty period too');
        $this->assertSame(1, substr_count($html, 'folio-analytics-bar folio-analytics-bar--provisional'), 'only today');
        $this->assertStringContainsString('0 visitors (may still change)</title>', $html);
        $this->assertStringNotContainsString('style=', $html);
    }

    private function screen(string $uri): string
    {
        $response = $this->send($uri);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    private function send(string $uri): ResponseInterface
    {
        $request = (new Psr17Factory())->createServerRequest('GET', $uri)->withHeader('Accept', 'text/html');
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return $this->session->handle($request->withQueryParams($query));
    }

    /** @param list<string> $permissions the one role's permissions */
    private function signIn(array $permissions): void
    {
        $this->permissions = $permissions;
        $this->configureAuth();
        $this->session = $this->app();
        $f = new Psr17Factory();
        $page = (string) $this->session->handle($f->createServerRequest('GET', '/folio/login'))->getBody();
        preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
        $login = $this->session->handle($f->createServerRequest('POST', '/folio/login')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody([
            '_csrf_token' => $m[1] ?? '', 'email' => 'admin@site.test', 'password' => 'secret',
        ]));
        $this->assertSame(302, $login->getStatusCode());
    }

    private function configureAuth(): void
    {
        $permissions = $this->permissions;
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $this->write('config/auth.php', "<?php\nreturn " . var_export([
            'default_guard' => 'session',
            'guards' => ['session' => ['class' => \Preflow\Auth\SessionGuard::class, 'provider' => 'config']],
            'providers' => ['config' => ['class' => \Preflow\Auth\ConfigUserProvider::class, 'users' => [
                ['email' => 'admin@site.test', 'password_hash' => $hash, 'roles' => ['admin']],
            ]]],
            'session' => ['cookie' => 'folio_analytics_test', 'path' => '/', 'secure' => false],
        ], true) . ";\n");
        $this->write('config/roles.php', "<?php\nreturn " . var_export(['staff' => ['admin' => $permissions]], true) . ";\n");
    }
}
