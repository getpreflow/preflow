<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Analytics;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\FrozenClock;
use Preflow\Data\Migration\MigrationRegistry;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Testing\ChecksFrameBalance;
use Preflow\Testing\ContextFactory;
use Psr\Http\Message\ResponseInterface;

/**
 * GET {prefix}/analytics (Analytics\Dashboard, the built-in extension "analytics"): in the sidebar
 * under Dashboard for those holding analytics.view, 403 for everyone else; off and not-migrated
 * say what to do; a wrong custom period falls back to 30 days with a message.
 */
final class DashboardScreenTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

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
    private function install(array $analytics, bool $migrate, bool $listed = true): void
    {
        $this->write('vendor/composer/installed.json', '{"packages": [{"name": "preflow/analytics"}]}');
        $this->write('config/folio/extensions.json', $listed ? '{"enabled": {"analytics": {"disabled_parts": []}}}' : '{"enabled": {}}');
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

    /**
     * The state every site is in after the upgrade: analytics installed and on, the extension
     * "analytics" not listed in config/folio/extensions.json. No screen, but the package's own
     * permission stays active, so REST and GraphQL still answer those who hold it.
     */
    #[RunInSeparateProcess]
    public function test_installed_but_not_listed_has_no_screen_and_keeps_the_permission(): void
    {
        $this->install(['enabled' => true], migrate: true, listed: false);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $this->assertStringNotContainsString('/folio/analytics', $this->screen('/folio'), 'no sidebar item');
        $this->assertSame(404, $this->send('/folio/analytics')->getStatusCode());
        $this->assertNull($this->session->container()->get(\Preflow\Auth\Access\PermissionRegistry::class)->disabledReason('analytics.view'));

        $api = $this->send('/api/analytics/summary', 'application/json');
        $this->assertSame(200, $api->getStatusCode(), (string) $api->getBody());
        $this->assertArrayHasKey('totals', json_decode((string) $api->getBody(), true)['data'] ?? []);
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

        // Midday: after midnight and before the nightly finalise, yesterday is provisional too.
        $zurich = new \DateTimeZone('Europe/Zurich');
        $midday = (new \DateTimeImmutable('now', $zurich))->setTime(12, 0);
        $html = Contexts::run(
            ContextFactory::forTest()->withClock(new FrozenClock($midday)),
            fn (): string => $this->screen('/folio/analytics'),
        );

        $this->assertMatchesRegularExpression('#<svg[^>]*class="folio-analytics-chart"[^>]*role="img"[^>]*aria-label="[^"]+"#', $html);
        $this->assertSame(30, substr_count($html, 'class="folio-analytics-bar'), 'one bar per day, an empty period too');
        $this->assertSame(1, substr_count($html, 'folio-analytics-bar folio-analytics-bar--provisional'), 'only today');
        $this->assertStringContainsString('0 visitors (may still change)</title>', $html);
        $this->assertStringNotContainsString('style=', $html);
    }

    /**
     * Readable labels at any width: the plot is an inner SVG stretched over the chart, the axis
     * labels are in the outer SVG without a viewBox (real pixels), and on phones every other
     * date label is hidden.
     */
    #[RunInSeparateProcess]
    public function test_the_axis_labels_are_in_real_pixels(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $html = $this->screen('/folio/analytics');

        $this->assertMatchesRegularExpression('#<svg class="folio-analytics-chart" role="img" [^>]*>#', $html);
        preg_match('#<svg class="folio-analytics-chart"[^>]*>#', $html, $outer);
        $this->assertStringNotContainsString('viewBox', $outer[0], 'no viewBox: the labels are not scaled down');
        $this->assertStringContainsString('<svg class="folio-analytics-plot" viewBox="0 0 1000 240" preserveAspectRatio="none" width="100%" height="100%">', $html);
        $this->assertMatchesRegularExpression('#<text class="folio-analytics-axis folio-analytics-axis-x" x="[0-9.]+%" y="100%" dy="8" text-anchor="start">#', $html);
        $this->assertSame(3, substr_count($html, 'folio-analytics-axis-x--minor'), 'of seven date labels, 2, 4 and 6 are minor');
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.css');
        $this->assertMatchesRegularExpression('#\.folio-analytics-axis \{[^}]*font-size: 12px#', $css);
        // On a phone the minor date labels go: inside a (max-width: 600px) block, wherever in it.
        $this->assertContains(true, array_map(
            static fn (string $block): bool => str_contains($block, '.folio-analytics-axis-x--minor { display: none; }'),
            self::mediaBlocks($css, '(max-width: 600px)'),
        ));
        // The y labels stand in the panel's left padding. .folio-panel sets padding later in the file, so the
        // chart panel's rule must be more specific than it, or the labels spill over the panel's edge.
        $this->assertMatchesRegularExpression('#\.folio-panel\.folio-analytics-chart-panel \{[^}]*padding: [0-9]+px [0-9]+px [0-9]+px (4[4-9]|[5-9][0-9])px#', $css);
    }

    /**
     * The bodies of the stylesheet's @media blocks with $query, read brace by brace (a block holds
     * rules, so its end is not the first "}").
     *
     * @return list<string>
     */
    private static function mediaBlocks(string $css, string $query): array
    {
        $blocks = [];
        $offset = 0;
        while (($start = strpos($css, '@media ' . $query . ' {', $offset)) !== false) {
            $open = strpos($css, '{', $start);
            $depth = 0;
            for ($i = $open, $n = strlen($css); $i < $n; $i++) {
                $depth += $css[$i] === '{' ? 1 : ($css[$i] === '}' ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
            }
            $blocks[] = substr($css, $open + 1, $i - $open - 1);
            $offset = $i;
        }

        return $blocks;
    }

    private const string GPT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.1; +https://openai.com/gptbot)';
    private const string GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
    private const string FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';
    private const string CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /** Records one request through the app's Recorder, $ago seconds before now (today, in the default period). */
    private function hit(string $ip, string $userAgent = self::CHROME, string $path = '/', string $kind = 'html', int $ago = 0, string $host = 'example.test', ?string $referrer = null, string $query = ''): void
    {
        $this->session->container()->get(\Preflow\Analytics\Counting\Recorder::class)->record([
            'ip' => $ip, 'userAgent' => $userAgent, 'accept' => 'text/html', 'acceptLanguage' => 'de-CH',
            'host' => $host, 'path' => $path, 'query' => $query, 'referrer' => $referrer, 'kind' => $kind, 'at' => time() - $ago,
        ]);
    }

    /** The label's stat: [value, change text]. */
    private function stat(string $html, string $label): array
    {
        $this->assertMatchesRegularExpression('#<li class="folio-analytics-stat">\s*<span class="folio-analytics-stat-label">' . preg_quote($label, '#') . '</span>\s*<strong class="folio-analytics-stat-value">([^<]*)</strong>\s*<span class="folio-analytics-stat-change[^"]*">([^<]*)</span>#', $html, "the $label stat");
        preg_match('#<span class="folio-analytics-stat-label">' . preg_quote($label, '#') . '</span>\s*<strong class="folio-analytics-stat-value">([^<]*)</strong>\s*<span class="folio-analytics-stat-change[^"]*">([^<]*)</span>#', $html, $m);

        return [$m[1], $m[2]];
    }

    private function seeded(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->hit('198.51.100.1', self::CHROME, '/', ago: 60);
        $this->hit('198.51.100.1', self::CHROME, '/about', ago: 30);
        $this->hit('198.51.100.2', self::FIREFOX, '/');
        $this->hit('203.0.113.9', self::GOOGLEBOT, '/robots');
        $this->hit('203.0.113.10', self::GPT, '/guide');
        $this->hit('198.51.100.3', self::CHROME, '/gone', 'not_found');
    }

    #[RunInSeparateProcess]
    public function test_top_row_shows_totals_and_changes(): void
    {
        $this->seeded();
        $html = $this->screen('/folio/analytics');

        $this->assertSame(['2', 'new'], $this->stat($html, 'Visitors'));
        $this->assertSame(['2', 'new'], $this->stat($html, 'Visits'));
        $this->assertSame(['3', 'new'], $this->stat($html, 'Page views'));
        $this->assertSame(['1', 'new'], $this->stat($html, 'AI agent requests'));
        $this->assertSame(['1', 'new'], $this->stat($html, 'Other bot requests'));
        $this->assertSame(['0', '–'], $this->stat($html, 'Suspected requests'));
        $this->assertSame(['1', 'new'], $this->stat($html, 'Pages not found'));
    }

    /**
     * Records one counted row straight in the store (a hit with a script id), $daysAgo days back.
     * $leftMs null means the page never reported, so the visit is not measured.
     *
     * @param list<string> $signals
     */
    private function row(string $visitor, ?int $leftMs = null, bool $engaged = false, string $class = 'visitor', array $signals = [], int $daysAgo = 0): void
    {
        $store = $this->session->container()->get(\Preflow\Analytics\Store\AnalyticsStore::class);
        $at = time() - $daysAgo * 86400;
        $id = bin2hex(random_bytes(16));
        $store->record(new \Preflow\Analytics\Hit(
            day: (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d'),
            at: $at, host: 'example.test', path: '/', query: '', kind: 'html', visitor: md5($visitor),
            class: $class, family: null, agentKind: null, botName: null, signals: $signals, userAgent: self::CHROME,
            referrer: null, network: null, asn: null, browser: null, os: null, device: null,
            id: $id, script: $leftMs !== null,
        ));
        if ($leftMs !== null) {
            $store->beacon($id, $leftMs, $engaged);
        }
    }

    /** Four visits, two measured: one engaged for 125 s, one bounce of 5 s (average 1:05, bounce 50 %). */
    private function measured(int $daysAgo = 0, int $longMs = 125000): void
    {
        $this->row('a', $longMs, true, daysAgo: $daysAgo);
        $this->row('b', 5000, false, daysAgo: $daysAgo);
        $this->row('c', daysAgo: $daysAgo);
        $this->row('d', daysAgo: $daysAgo);
    }

    #[RunInSeparateProcess]
    public function test_duration_and_bounce_shown_with_measured_line(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->measured();

        $html = $this->screen('/folio/analytics');

        $this->assertSame(['1:05', 'new'], $this->stat($html, 'Visit duration'));
        $this->assertSame(['50%', 'new'], $this->stat($html, 'Bounce rate'));
        $this->assertStringContainsString('<p class="folio-analytics-note folio-analytics-note--measured">Measured for 50 % of visits</p>', $html);
        // A rise in bounce rate is bad, but no stat has a "lower is better" notion: change colours stay neutral.
        $this->assertDoesNotMatchRegularExpression('#folio-analytics-stat-change--(up|down|good|bad)#', $html);
    }

    #[RunInSeparateProcess]
    public function test_duration_and_bounce_change_against_the_previous_period(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->measured(daysAgo: 31, longMs: 25000); // before: average 15 s
        $this->measured();                            // now: average 65 s

        $html = $this->screen('/folio/analytics');

        $this->assertSame(['1:05', '+333.3%'], $this->stat($html, 'Visit duration'));
        $this->assertSame(['50%', '0%'], $this->stat($html, 'Bounce rate'));
    }

    #[RunInSeparateProcess]
    public function test_no_duration_or_bounce_without_engagement(): void
    {
        $this->seeded();

        $html = $this->screen('/folio/analytics');

        $this->assertStringNotContainsString('Visit duration', $html);
        $this->assertStringNotContainsString('Bounce rate', $html);
        $this->assertStringNotContainsString('Measured for', $html);
        $this->assertStringContainsString('Visitors', $html, 'the other stats stay');
    }

    #[RunInSeparateProcess]
    public function test_why_suspected_panel_lists_groups_with_views(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->row('a', class: 'suspected', signals: ['ua:short', 'beh:volume']);
        $this->row('b', class: 'suspected', signals: ['beh:volume']);
        $this->row('c', class: 'suspected', signals: ['net:dc:Cloud']);

        $html = $this->screen('/folio/analytics');
        $panel = $this->panel($html, 'suspected');

        $this->assertStringContainsString('<h2 class="folio-panel-title">Why suspected</h2>', $panel);
        $this->assertStringContainsString('<span class="folio-analytics-row-name">many pages</span>', $panel);
        $this->assertStringContainsString('2 views', $panel);
        $this->assertStringContainsString('<span class="folio-analytics-row-name">user-agent rule</span>', $panel);
        $this->assertStringContainsString('<span class="folio-analytics-row-name">datacenter network</span>', $panel);
        foreach (['missing headers', 'machine timing', 'crawl pattern', 'no script signal', 'crowd of one-page visitors'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel, 'a group without page views has no row');
        }
        $this->assertLessThan(strpos($html, 'folio-analytics-panel-suspected'), strpos($html, 'folio-analytics-panel-bots'), 'after the bots panel');
        $this->assertSame(1, substr_count($panel, 'width="100'), 'the largest row fills the meter');
        if (preg_match_all('#<rect [^>]*width="([0-9.]+)%"#', $panel, $m)) {
            $this->assertContains('50.0', $m[1]);
        }
    }

    #[RunInSeparateProcess]
    public function test_why_suspected_panel_is_empty_without_suspected_views(): void
    {
        $this->seeded();

        $panel = $this->panel($this->screen('/folio/analytics'), 'suspected');

        $this->assertStringContainsString('<p class="folio-analytics-empty">Nothing in this period yet.</p>', $panel);
    }

    #[RunInSeparateProcess]
    public function test_a_german_admin_sees_the_new_texts_in_german(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->write('config/folio.php', "<?php\nreturn ['path' => '/folio', 'locale' => 'de'];\n");
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->measured();
        $this->row('s', class: 'suspected', signals: ['beh:no_script']);

        $html = $this->screen('/folio/analytics');

        $this->assertStringContainsString('Gemessen bei 50 % der Besuche', $html);
        $this->assertStringContainsString('Warum verdächtig', $html);
        $this->assertStringNotContainsString('Why suspected', $html);
        $this->assertStringNotContainsString('Measured for', $html);
    }

    #[RunInSeparateProcess]
    public function test_a_percentage_change_comes_from_the_previous_period(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->hit('198.51.100.1', ago: 31 * 86400);
        $this->hit('198.51.100.1');
        $this->hit('198.51.100.2');

        $html = $this->screen('/folio/analytics');

        $this->assertSame(['2', '+100%'], $this->stat($html, 'Visitors'));
        $this->assertSame(['2', '+100%'], $this->stat($html, 'Page views'));
    }

    #[RunInSeparateProcess]
    public function test_a_previous_period_of_zero_shows_new_not_infinity(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->hit('198.51.100.1');

        $html = $this->screen('/folio/analytics');

        $this->assertSame(['1', 'new'], $this->stat($html, 'Visitors'));
        $this->assertSame(['0', '–'], $this->stat($html, 'Other bot requests'));
        $this->assertStringNotContainsStringIgnoringCase('inf', preg_replace('#<(style|svg|form)\b.*?</\1>#s', '', $html));
        $this->assertStringNotContainsString('NAN', $html);
    }

    #[RunInSeparateProcess]
    public function test_the_note_and_the_provisional_line(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $html = $this->screen('/folio/analytics');

        $this->assertStringContainsString('<p class="folio-analytics-note">A person who comes back on another day counts again.</p>', $html);
        $this->assertStringContainsString('<p class="folio-analytics-note folio-analytics-note--provisional">This period includes days that may still change.</p>', $html);

        $past = $this->screen('/folio/analytics?period=custom&from=2020-01-01&to=2020-01-31');
        $this->assertStringContainsString('counts again.</p>', $past);
        $this->assertStringNotContainsString('may still change.</p>', $past);
    }

    /** The provisional line is about the period shown, not the previous period it is compared with. */
    #[RunInSeparateProcess]
    public function test_no_provisional_line_when_only_the_previous_period_is_open(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->hit('198.51.100.1', ago: 31 * 86400); // a day that FinaliseDays has not finalised yet
        $reader = $this->session->container()->get(\Preflow\Analytics\AnalyticsReader::class);
        [, $today] = $reader->range(null, null);
        $from = (new \DateTimeImmutable($today))->modify('-40 days')->format('Y-m-d');
        $to = (new \DateTimeImmutable($today))->modify('-20 days')->format('Y-m-d');
        $open = array_values(array_filter($reader->summary($from, $to)['provisional_days'], static fn (string $d): bool => $d >= $from && $d <= $to));
        $this->assertCount(1, $open);
        $next = (new \DateTimeImmutable($open[0]))->modify('+1 day')->format('Y-m-d');

        $html = $this->screen('/folio/analytics?period=custom&from=' . $next . '&to=' . $next);
        $this->assertStringNotContainsString('may still change.</p>', $html, 'only the previous period has an open day');
        $this->assertStringContainsString('may still change.</p>', $this->screen('/folio/analytics?period=custom&from=' . $open[0] . '&to=' . $open[0]));
    }

    /** A German admin: the note, the AI kinds, the device "unknown" and "declared" are German. */
    #[RunInSeparateProcess]
    public function test_a_german_admin_sees_every_text_in_german(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->write('config/folio.php', "<?php\nreturn ['path' => '/folio', 'locale' => 'de'];\n");
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->hit('203.0.113.10', self::GPT, '/guide');
        $this->hit('203.0.113.11', 'Mozilla/5.0 (compatible; ChatGPT-User/1.0; +https://openai.com/bot)', '/guide');
        [, $today] = $this->session->container()->get(\Preflow\Analytics\AnalyticsReader::class)->range(null, null);
        $this->session->container()->get(\Preflow\Analytics\Store\AnalyticsStore::class)->record(new \Preflow\Analytics\Hit(
            day: $today, at: time(), host: 'example.test', path: '/', query: '', kind: 'html', visitor: str_repeat('a', 32),
            class: 'visitor', family: null, agentKind: null, botName: null, signals: [], userAgent: 'Mozilla/5.0',
            referrer: null, network: null, asn: null, browser: null, os: null, device: null,
        ));

        $html = $this->screen('/folio/analytics');

        $this->assertStringContainsString('<p class="folio-analytics-note">Wer an einem anderen Tag wiederkommt, zählt noch einmal.</p>', $html);
        $this->assertStringNotContainsString('counts again', $html);
        $this->assertStringContainsString('Deklarierte KI-Agenten', $html);
        $ai = $this->panel($html, 'ai');
        $this->assertStringContainsString('<span class="folio-analytics-row-host">Crawler</span>', $ai);
        $this->assertStringContainsString('<span class="folio-analytics-row-host">Für eine Person</span>', $ai);
        $devices = $this->panel($html, 'devices');
        $this->assertStringContainsString('<span class="folio-analytics-row-name">unbekannt</span>', $devices);
        $this->assertStringNotContainsString('>unknown<', $devices);
        $this->assertStringContainsString('aria-label="Besucher pro Tag vom ', $html);
    }

    #[RunInSeparateProcess]
    public function test_the_chart_label_names_the_metric(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $this->assertStringContainsString('aria-label="Page views per day from ', $this->screen('/folio/analytics?metric=page_views'));
        $this->assertStringContainsString('aria-label="Visitors per day from ', $this->screen('/folio/analytics'));
    }

    #[RunInSeparateProcess]
    public function test_pages_default_to_top_and_the_entry_tab_lists_entry_pages(): void
    {
        $this->seeded();

        $top = $this->screen('/folio/analytics');
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?pages=entry"', $top);
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?pages=exit"', $top);
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?pages=top" aria-current="page">', $top, 'top is the current tab');

        $entry = $this->screen('/folio/analytics?pages=entry');
        $panel = $this->panel($entry, 'pages');
        $this->assertMatchesRegularExpression('#<span class="folio-analytics-row-name">/about</span>#', $this->panel($top, 'pages'), 'top pages has /about');
        $this->assertStringNotContainsString('>/about<', $panel, 'an exit page is no entry page');
        $this->assertStringContainsString('>/<', $panel);
        $this->assertStringContainsString('visits', $panel);

        $exit = $this->panel($this->screen('/folio/analytics?pages=exit'), 'pages');
        $this->assertStringContainsString('>/about<', $exit);

        $fallback = $this->screen('/folio/analytics?pages=nonsense');
        $this->assertSame($this->panel($top, 'pages'), $this->panel($fallback, 'pages'), 'an unknown tab is top');
    }

    #[RunInSeparateProcess]
    public function test_tabs_keep_the_other_parameters_and_the_form_keeps_the_tabs(): void
    {
        $this->seeded();

        $html = $this->screen('/folio/analytics?period=7d&metric=visits&devices=os');

        $this->assertStringContainsString('href="?period=7d&amp;metric=visits&amp;pages=entry&amp;devices=os"', $html);
        $this->assertStringContainsString('href="?period=7d&amp;metric=visits&amp;devices=browser"', $html);
        $this->assertStringContainsString('<input type="hidden" name="devices" value="os">', $html);
        $this->assertStringContainsString('<input type="hidden" name="pages" value="top">', $html);
    }

    #[RunInSeparateProcess]
    public function test_devices_tab_browser(): void
    {
        $this->seeded();

        $device = $this->panel($this->screen('/folio/analytics'), 'devices');
        $browser = $this->panel($this->screen('/folio/analytics?devices=browser'), 'devices');

        $this->assertStringNotContainsString('>Firefox<', $device);
        $this->assertStringContainsString('>Firefox<', $browser);
        $this->assertStringContainsString('>Chrome<', $browser);
        $this->assertStringContainsString('visitors', $browser);
    }

    #[RunInSeparateProcess]
    public function test_ai_panel_lists_families_with_their_split(): void
    {
        $this->seeded();
        $this->hit('203.0.113.10', self::GPT, '/guide.md', 'markdown');

        $panel = $this->panel($this->screen('/folio/analytics'), 'ai');

        $this->assertStringContainsString('>OpenAI<', $panel);
        $this->assertStringContainsString('HTML 1 · Markdown 1 · llms.txt 0 · feeds 0', $panel);
        $this->assertStringContainsString('<span class="folio-analytics-row-host">Crawler</span>', $panel);
        $this->assertStringContainsString('2 requests', $panel);
        $this->assertMatchesRegularExpression('#<rect [^>]*width="100(\.0)?%"#', $panel, 'the largest row fills the meter');
        $this->assertStringContainsString('>Googlebot<', $this->panel($this->screen('/folio/analytics'), 'bots'));
        $this->assertStringContainsString('>/gone<', $this->panel($this->screen('/folio/analytics'), 'not-found'));
    }

    #[RunInSeparateProcess]
    public function test_an_empty_period_says_nothing_yet_in_every_panel(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);

        $html = $this->screen('/folio/analytics');

        foreach (['pages', 'devices', 'ai', 'bots', 'not-found'] as $name) {
            $this->assertStringContainsString('<p class="folio-analytics-empty">Nothing in this period yet.</p>', $this->panel($html, $name), $name);
        }
        $this->assertSame(['0', '–'], $this->stat($html, 'Visitors'));
        $this->assertStringNotContainsString('style=', $html);
    }

    #[RunInSeparateProcess]
    public function test_a_path_is_escaped_and_the_host_shows_only_with_several_hosts(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->hit('198.51.100.1', path: '/<script>alert(1)</script>');

        $html = $this->screen('/folio/analytics');
        $this->assertStringContainsString('/&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<a href="/&lt;', $html, 'never a link to the live site');
        $this->assertStringNotContainsString('folio-analytics-row-host', $html);

        $this->hit('198.51.100.2', path: '/x', host: 'other.test');
        $this->assertStringContainsString('<span class="folio-analytics-row-host">other.test</span>', $this->screen('/folio/analytics'));
    }

    /** Records an event of the app for $visitor on today's date. */
    private function event(string $visitor, string $name, array $properties = [], string $origin = 'app', ?string $day = null): void
    {
        $reader = $this->session->container()->get(\Preflow\Analytics\AnalyticsReader::class);
        $this->session->container()->get(\Preflow\Analytics\Store\AnalyticsStore::class)
            ->recordEvent(new \Preflow\Analytics\Events\EventHit($day ?? $reader->range(null, null)[1], time(), md5($visitor), 'visitor', [], $origin, $name, $properties));
    }

    /** Every address lies in Switzerland from now on. */
    private function countryFile(): void
    {
        $this->session->container()->get(\Preflow\Analytics\Store\AnalyticsStore::class)
            // Every IPv4 address (stored IPv4-mapped); an IPv6 address has no country.
            ->replaceCountries([['start_hex' => str_repeat('0', 20) . 'ffff' . str_repeat('0', 8), 'end_hex' => str_repeat('0', 20) . str_repeat('f', 12), 'code' => 'CH']]);
    }

    #[RunInSeparateProcess]
    public function test_sources_panel_with_tabs(): void
    {
        $this->seeded();
        $this->hit('198.51.100.7', self::CHROME, '/', referrer: 'www.google.ch/search');
        $this->hit('198.51.100.8', self::CHROME, '/', query: 'utm_source=newsletter&utm_campaign=spring');

        $sources = $this->panel($this->screen('/folio/analytics'), 'sources');
        $this->assertStringContainsString('<h2 class="folio-panel-title">Sources</h2>', $sources);
        $this->assertStringContainsString('>Google<', $sources);
        $this->assertStringContainsString('>Direct<', $sources, '"(direct)" is shown as Direct');
        $this->assertStringNotContainsString('(direct)', $sources);
        $this->assertStringContainsString('visitors', $sources);
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?sources=referrers"', $sources);
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?sources=campaigns"', $sources);
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?sources=sources" aria-current="page">', $sources);

        $this->assertStringContainsString('www.google.ch', $this->panel($this->screen('/folio/analytics?sources=referrers'), 'sources'));
        $campaigns = $this->panel($this->screen('/folio/analytics?sources=campaigns'), 'sources');
        $this->assertStringContainsString('>spring<', $campaigns, 'campaigns list utm_campaign');
        $this->assertSame($this->panel($this->screen('/folio/analytics'), 'sources'), $this->panel($this->screen('/folio/analytics?sources=nonsense'), 'sources'));

        $html = $this->screen('/folio/analytics?period=7d&pages=entry&sources=referrers');
        $this->assertStringContainsString('<input type="hidden" name="sources" value="referrers">', $html);
        $this->assertStringContainsString('<input type="hidden" name="events" value="events">', $html);
        $this->assertStringContainsString('href="?period=7d&amp;pages=entry&amp;sources=campaigns"', $html);
    }

    #[RunInSeparateProcess]
    public function test_countries_panel_hidden_when_not_available(): void
    {
        $this->seeded();

        $this->assertStringNotContainsString('folio-analytics-panel-countries', $this->screen('/folio/analytics'));
        $this->assertStringNotContainsString('analytics/export/countries.csv', $this->screen('/folio/analytics'));
    }

    #[RunInSeparateProcess]
    public function test_countries_show_names_and_not_recorded_line(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard', 'analytics.view']);
        $this->hit('198.51.100.1', ago: 3 * 86400);
        $this->countryFile();
        $this->hit('198.51.100.2');
        $this->hit('198.51.100.3');

        $panel = $this->panel($this->screen('/folio/analytics'), 'countries');

        $this->assertStringContainsString('<h2 class="folio-panel-title">Countries</h2>', $panel);
        $this->assertStringContainsString(class_exists(\Locale::class) ? '>Switzerland<' : '>CH<', $panel);
        $this->assertStringNotContainsString('>Unknown<', $panel, 'a day before the file has no country totals, not a fake Unknown');

        // On a day with countries, a visitor whose address the file does not know is Unknown.
        $this->hit('2001:db8::5');
        $this->assertStringContainsString('>Unknown<', $this->panel($this->screen('/folio/analytics'), 'countries'));
        $this->assertMatchesRegularExpression('#<p class="folio-analytics-note folio-analytics-note--since">Not recorded before \d{4}-\d{2}-\d{2}\.</p>#', $panel);
        $this->assertStringNotContainsString('Not recorded before', $this->panel($this->screen('/folio/analytics?period=today'), 'countries'), 'a period inside the recorded days has no line');
    }

    #[RunInSeparateProcess]
    public function test_events_panel_with_outbound_and_downloads_tabs(): void
    {
        $this->seeded();
        $this->event('a', 'signup', ['plan' => 'pro']);
        $this->event('b', 'signup');
        $this->event('a', 'outbound', ['url' => 'https://example.org/docs'], 'script');
        $this->event('a', 'download', ['url' => '/files/guide.pdf'], 'script');

        $events = $this->panel($this->screen('/folio/analytics'), 'events');
        $this->assertStringContainsString('<h2 class="folio-panel-title">Events</h2>', $events);
        $this->assertStringContainsString('>signup<', $events);
        $this->assertStringContainsString('2 events', $events);
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?events=outbound">Outbound links</a>', $events);
        $this->assertStringContainsString('<a class="folio-analytics-tab" href="?events=download">Downloads</a>', $events);
        $this->assertStringNotContainsString('guide.pdf', $events);

        $outbound = $this->panel($this->screen('/folio/analytics?events=outbound'), 'events');
        $this->assertStringContainsString('>https://example.org/docs<', $outbound);
        $this->assertStringNotContainsString('guide.pdf', $outbound);
        $this->assertStringContainsString('>/files/guide.pdf<', $this->panel($this->screen('/folio/analytics?events=download'), 'events'));
        $this->assertMatchesRegularExpression('#Not recorded before \d{4}-\d{2}-\d{2}\.#', $events);
    }

    #[RunInSeparateProcess]
    public function test_csv_link_downloads_the_panel_table(): void
    {
        $this->seeded();
        $this->hit('198.51.100.7', self::CHROME, '/', referrer: 'www.google.ch/');
        $day = $this->session->container()->get(\Preflow\Analytics\AnalyticsReader::class)->range(null, null);

        $html = $this->screen('/folio/analytics?sources=referrers&pages=entry');
        $query = 'from=' . $day[0] . '&amp;to=' . $day[1];
        $this->assertStringContainsString('<a class="folio-analytics-csv" href="/folio/analytics/export/referrers.csv?' . $query . '"', $this->panel($html, 'sources'));
        $this->assertStringContainsString('href="/folio/analytics/export/entry_pages.csv?' . $query . '"', $this->panel($html, 'pages'));
        $this->assertStringContainsString('href="/folio/analytics/export/days.csv?' . $query . '"', $html, 'under the chart');

        $response = $this->send('/folio/analytics/export/sources.csv?from=' . $day[0] . '&to=' . $day[1]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="analytics-sources-' . $day[0] . '-' . $day[1] . '.csv"', $response->getHeaderLine('Content-Disposition'));
        $body = (string) $response->getBody();
        $lines = explode("\n", trim($body));
        $this->assertSame(implode(',', \Preflow\Analytics\AnalyticsReader::EXPORT_COLUMNS['sources']), trim($lines[0]));
        $this->assertStringContainsString('Google', $body);

        $this->assertSame(404, $this->send('/folio/analytics/export/nonsense.csv')->getStatusCode());
        $this->assertSame(422, $this->send('/folio/analytics/export/sources.csv?from=2026-02-01&to=2026-01-01')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_the_csv_needs_the_permission_of_the_page(): void
    {
        $this->install(['enabled' => true], migrate: true);
        $this->signIn(['folio.dashboard']);

        $this->assertSame(403, $this->send('/folio/analytics/export/pages.csv')->getStatusCode());
    }

    /** The HTML of the panel section with the id folio-analytics-panel-$name. */
    private function panel(string $html, string $name): string
    {
        $this->assertMatchesRegularExpression('#<section class="folio-panel folio-analytics-panel" id="folio-analytics-panel-' . $name . '".*?</section>#s', $html, "panel $name");
        preg_match('#<section class="folio-panel folio-analytics-panel" id="folio-analytics-panel-' . $name . '".*?</section>#s', $html, $m);

        return $m[0];
    }

    private function screen(string $uri): string
    {
        $response = $this->send($uri);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    private function send(string $uri, string $accept = 'text/html'): ResponseInterface
    {
        $request = (new Psr17Factory())->createServerRequest('GET', $uri)->withHeader('Accept', $accept);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return $this->cookieJar()->send($this->session, $request->withQueryParams($query));
    }

    /** @param list<string> $permissions the one role's permissions */
    private function signIn(array $permissions): void
    {
        $this->permissions = $permissions;
        $this->configureAuth();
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
