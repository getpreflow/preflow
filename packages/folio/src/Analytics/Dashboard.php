<?php

declare(strict_types=1);

namespace Preflow\Folio\Analytics;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\AnalyticsReader;
use Preflow\Analytics\Export\Csv;
use Preflow\Analytics\Export\CsvStream;
use Preflow\Analytics\Store\AnalyticsStore;
use Nyholm\Psr7\Response;
use Preflow\Core\Exceptions\HttpException;
use Preflow\Core\Exceptions\NotFoundHttpException;
use Preflow\Folio\Http\AdminLocaleMiddleware;
use Psr\Http\Message\ResponseInterface;
use Preflow\Folio\Extension\Attributes\FolioScreen;
use Preflow\Folio\Extension\Screen\ScreenView;
use Preflow\Routing\Attributes\Get;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET {prefix}/analytics: the site's analytics under Dashboard (order 110: the Dashboard item itself has 100). The period and metric come from
 * the query (Period). Analytics off, or on but not migrated yet, each show one line saying what
 * to do instead of the page. Every number the page shows comes from the AnalyticsReader; this
 * screen counts and queries nothing.
 *
 * GET {prefix}/analytics/export/{table}.csv: one table of the period (AnalyticsReader::export()) as a download, for those who may see the page.
 *
 * The view's data: state ('off', 'not_migrated' or 'ready'), period (Period), periods (the preset
 * and metric names the form offers) and, once ready, what the reader answered: chart (TimelineChart::build()), stats (the top row), per_day (whether the note on visitors counted per day applies), provisional (the period shown has a day that may still change), tabs, pages_tabs, devices_tabs, sources_tabs, events_tabs, export (the CSV table of each panel's current tab), and the panels' rows with a meter width (pages, devices, sources, countries (null when the data has none), events, agents, bots, not_found, suspected, show_host), countries_since and events_since (the day their data starts, when the period starts before it: the line under the panel, else null), and measured_share (percent of visits the script measured, null without).
 *
 * @since 0.99.0
 */
#[FolioScreen('analytics', 'analytics-admin.screen.label', icon: 'ui-spark', section: 'dashboard', order: 110, permission: 'analytics.view')]
final class Dashboard
{
    public function __construct(
        private readonly AnalyticsReader $reader,
        private readonly AnalyticsConfig $config,
        private readonly AnalyticsStore $store,
    ) {}

    #[Get('/')]
    public function index(ServerRequestInterface $request): ScreenView
    {
        if (!$this->config->enabled) {
            return $this->view('off');
        }
        if (!$this->store->ready()) {
            return $this->view('not_migrated');
        }

        $period = Period::fromQuery($request->getQueryParams(), $this->reader);
        // The totals and both periods' days in one read (the chart draws the days).
        $overview = $this->reader->overview($period->from, $period->to);
        $summary = $overview['summary'];
        $chart = TimelineChart::build($overview['timeline'], $overview['previous_timeline'], $period->metric);

        $query = $request->getQueryParams();
        $tabs = [
            'pages' => Panels::tab($query['pages'] ?? null, Panels::PAGES),
            'devices' => Panels::tab($query['devices'] ?? null, Panels::DEVICES),
            'sources' => Panels::tab($query['sources'] ?? null, Panels::SOURCES),
            'events' => Panels::tab($query['events'] ?? null, Panels::EVENTS),
        ];
        [$from, $to, $limit] = [$period->from, $period->to, Panels::ROWS];
        $pages = match ($tabs['pages']) {
            'entry' => $this->reader->entryPages($from, $to, $limit),
            'exit' => $this->reader->exitPages($from, $to, $limit),
            default => $this->reader->topPages($from, $to, 'visitor', null, $limit),
        };
        $notFound = $this->reader->notFound($from, $to, $limit);
        $devices = $this->reader->devices($from, $to, $tabs['devices'], $limit);
        $sources = match ($tabs['sources']) {
            'referrers' => $this->reader->referrers($from, $to, $limit),
            'campaigns' => $this->reader->campaigns($from, $to, 'utm_campaign', $limit),
            default => $this->reader->sources($from, $to, $limit),
        };
        $available = $this->reader->availability();
        $events = match ($tabs['events']) {
            'outbound', 'download' => array_map(
                static fn (array $row): array => ['name' => $row['value']] + $row,
                $this->reader->eventProperties($from, $to, $tabs['events'], $limit),
            ),
            default => $this->reader->events($from, $to, $limit),
        };
        $locale = (string) $request->getAttribute(AdminLocaleMiddleware::LOCALE, 'en');

        return $this->view('ready', $period, [
            'chart' => $chart,
            'stats' => $this->stats($summary),
            // Null without measured visits (no script, or an older analytics package): no stat, no line.
            'measured_share' => isset($summary['engagement']) ? (int) round($summary['engagement']['measured_share'] * 100) : null,
            // The reader says whether its visitor note applies; Folio shows it in the admin's language.
            'per_day' => $summary['visitors_counted_per_day'],
            // provisional_days covers the previous period too; the line is about the period shown.
            'provisional' => array_filter($summary['provisional_days'], static fn (string $day): bool => $day >= $period->from && $day <= $period->to) !== [],
            'tabs' => $tabs,
            'pages_tabs' => Panels::links($query, $tabs, 'pages'),
            'devices_tabs' => Panels::links($query, $tabs, 'devices'),
            'sources_tabs' => Panels::links($query, $tabs, 'sources'),
            'events_tabs' => Panels::links($query, $tabs, 'events'),
            'export' => self::exports($tabs),
            'pages' => Panels::meter($pages, $tabs['pages'] === 'top' ? 'views' : 'visits'),
            'devices' => Panels::meter($devices, 'visitors'),
            'sources' => Panels::meter($sources, 'visitors'),
            // Null without country data (no list loaded, geo off, a store that keeps none): no panel.
            'countries' => $available['countries'] ? Panels::meter(self::countries($this->reader->countries($from, $to, $limit), $locale), 'visitors') : null,
            'events' => Panels::meter($events, 'count'),
            'countries_since' => $available['countries'] && $available['countries_since'] !== null && $period->from < $available['countries_since'] ? $available['countries_since'] : null,
            'events_since' => $available['events_since'] !== null && $period->from < $available['events_since'] ? $available['events_since'] : null,
            'agents' => Panels::meter($this->reader->aiAgents($from, $to), 'requests'),
            'bots' => Panels::meter($this->reader->bots($from, $to, $limit), 'requests'),
            'not_found' => Panels::meter($notFound, 'views'),
            'suspected' => $this->suspected($from, $to),
            'show_host' => Panels::severalHosts($pages, $notFound),
        ]);
    }

    /**
     * One CSV table per panel, for its current tab (the links of the panels and of the chart).
     *
     * @param array<string, string> $tabs
     * @return array<string, string>
     */
    private static function exports(array $tabs): array
    {
        $tables = [];
        foreach (Panels::EXPORT as $panel => $byTab) {
            $tables[$panel] = $byTab[$tabs[$panel]];
        }

        return $tables;
    }

    /**
     * Each row with "label": the country's name in the admin's language (its code without the
     * intl extension), null for "unknown" (the template says Unknown in the admin's language).
     *
     * @param list<array{name: string, visitors: int, visits: int}> $rows
     * @return list<array{name: string, visitors: int, visits: int, label: ?string}>
     */
    private static function countries(array $rows, string $locale): array
    {
        return array_map(static function (array $row) use ($locale): array {
            $code = $row['name'];
            $name = null;
            if ($code !== 'unknown') {
                $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-' . $code, $locale) : $code;
                $name = is_string($name) && $name !== '' ? $name : $code;
            }

            return $row + ['label' => $name];
        }, $rows);
    }

    /**
     * The top row: label key, value, and the change against the previous period ("kind": percent
     * from the reader's change(), "new" when there was nothing before, "none" when both are 0).
     *
     * @param array<string, mixed> $summary AnalyticsReader::summary()
     * "display" is the text for a value that is not a count (a duration, a rate); a count has none
     * and the template formats "value".
     *
     * @return list<array{label: string, value: int|float, display: ?string, kind: string, percent: ?float}>
     */
    private function stats(array $summary): array
    {
        $now = $summary['totals'];
        $before = $summary['previous_totals'];
        $pairs = [
            'visitors' => [$now['visitor']['visitors'], $before['visitor']['visitors']],
            'visits' => [$now['visitor']['visits'], $before['visitor']['visits']],
            'page_views' => [$now['visitor']['page_views'], $before['visitor']['page_views']],
            'ai' => [$now['ai']['page_views'], $before['ai']['page_views']],
            'bot' => [$now['bot']['page_views'], $before['bot']['page_views']],
            'suspected' => [$now['suspected']['page_views'], $before['suspected']['page_views']],
            'not_found' => [$now['not_found'], $before['not_found']],
        ];
        $stats = [];
        foreach ($pairs as $label => [$value, $previous]) {
            $stats[] = self::stat($label, $value, null, AnalyticsReader::change($value, $previous));
        }

        // An older analytics package has no "engagement" in its summary; no measured visits is null.
        $engagement = $summary['engagement'] ?? null;
        if ($engagement !== null) {
            $before = $summary['previous_engagement'] ?? null;
            $seconds = $engagement['duration_seconds'];
            $rate = $engagement['bounce_rate'];
            // change() compares whole numbers: tenths of a second and tenths of a percent keep the ratio.
            $extra = [
                'duration' => self::stat('duration', $seconds, sprintf('%d:%02d', intdiv((int) round($seconds), 60), (int) round($seconds) % 60), self::changeOf($seconds, $before['duration_seconds'] ?? null, 10)),
                'bounce_rate' => self::stat('bounce_rate', $rate, self::percent($rate), self::changeOf($rate, $before['bounce_rate'] ?? null, 1000)),
            ];
            // After page views, before the AI and bot counts.
            array_splice($stats, 3, 0, array_values($extra));
        }

        return $stats;
    }

    /** @return array{label: string, value: int|float, display: ?string, kind: string, percent: ?float} */
    private static function stat(string $label, int|float $value, ?string $display, ?float $percent): array
    {
        return [
            'label' => $label,
            'value' => $value,
            'display' => $display,
            'percent' => $percent,
            'kind' => $percent !== null ? 'percent' : ($value > 0 ? 'new' : 'none'),
        ];
    }

    private static function changeOf(float $now, ?float $before, int $scale): ?float
    {
        return $before === null ? null : AnalyticsReader::change((int) round($now * $scale), (int) round($before * $scale));
    }

    /** A rate 0..1 as "12.5%" (a whole number without the decimal). */
    private static function percent(float $rate): string
    {
        return rtrim(rtrim(sprintf('%.1f', $rate * 100), '0'), '.') . '%';
    }

    /**
     * The "Why suspected" rows: a group per row, only those with page views, with a meter width.
     * A reader of an older analytics package has no suspectedReasons(): null, and the template shows no panel.
     *
     * @return ?list<array{group: string, views: int, width: string}>
     */
    private function suspected(string $from, string $to): ?array
    {
        if (!method_exists($this->reader, 'suspectedReasons')) {
            return null;
        }
        $rows = [];
        foreach ($this->reader->suspectedReasons($from, $to) as $group => $views) {
            if ($views > 0) {
                $rows[] = ['group' => $group, 'views' => $views];
            }
        }

        return Panels::meter($rows, 'views');
    }

    /** @param array<string, mixed> $more what the reader answered, by name */
    private function view(string $state, ?Period $period = null, array $more = []): ScreenView
    {
        return new ScreenView('@analytics/dashboard.twig', [
            'state' => $state,
            'period' => $period,
            'presets' => Period::PRESETS,
            'metrics' => Period::METRICS,
            ...$more,
        ]);
    }

    /**
     * One table of the period as a CSV download, streamed from the reader as it is read. The
     * table is the one a panel's tab shows (the links say which); an unknown table is 404 and a
     * wrong period 422, both before anything is sent. With analytics off or not migrated there is
     * no table: 404.
     */
    #[Get('/export/{table}.csv')]
    public function export(ServerRequestInterface $request): ResponseInterface
    {
        $table = (string) $request->getAttribute('table', '');
        if (!$this->config->enabled || !$this->store->ready() || !isset(AnalyticsReader::EXPORT_COLUMNS[$table])) {
            throw new NotFoundHttpException(sprintf('There is no analytics table "%s" to export.', $table));
        }
        $query = $request->getQueryParams();
        try {
            [$from, $to] = $this->reader->range(is_string($query['from'] ?? null) ? $query['from'] : null, is_string($query['to'] ?? null) ? $query['to'] : null);
            $rows = $this->reader->export($table, $from, $to);
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }

        return new Response(200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="analytics-%s-%s-%s.csv"', $table, $from, $to),
            'Cache-Control' => 'private, no-store',
        ], new CsvStream(Csv::stream(AnalyticsReader::EXPORT_COLUMNS[$table], $rows)));
    }
}
