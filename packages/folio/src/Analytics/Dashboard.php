<?php

declare(strict_types=1);

namespace Preflow\Folio\Analytics;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\AnalyticsReader;
use Preflow\Analytics\Store\AnalyticsStore;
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
 * The view's data: state ('off', 'not_migrated' or 'ready'), period (Period), periods (the preset
 * and metric names the form offers) and, once ready, what the reader answered: chart (TimelineChart::build()), stats (the top row), per_day (whether the note on visitors counted per day applies), provisional (the period shown has a day that may still change), tabs, pages_tabs, devices_tabs, and the panels' rows with a meter width (pages, devices, agents, bots, not_found, show_host).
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
        $summary = $this->reader->summary($period->from, $period->to);
        $previous = $summary['previous'];
        $chart = TimelineChart::build(
            $this->reader->timeline($period->from, $period->to),
            $this->reader->timeline($previous['from'], $previous['to']),
            $period->metric,
        );

        $query = $request->getQueryParams();
        $tabs = [
            'pages' => Panels::tab($query['pages'] ?? null, Panels::PAGES),
            'devices' => Panels::tab($query['devices'] ?? null, Panels::DEVICES),
        ];
        [$from, $to, $limit] = [$period->from, $period->to, Panels::ROWS];
        $pages = match ($tabs['pages']) {
            'entry' => $this->reader->entryPages($from, $to, $limit),
            'exit' => $this->reader->exitPages($from, $to, $limit),
            default => $this->reader->topPages($from, $to, 'visitor', null, $limit),
        };
        $notFound = $this->reader->notFound($from, $to, $limit);
        $devices = $this->reader->devices($from, $to, $tabs['devices'], $limit);

        return $this->view('ready', $period, [
            'chart' => $chart,
            'stats' => $this->stats($summary),
            // The reader says whether its visitor note applies; Folio shows it in the admin's language.
            'per_day' => $summary['visitors_counted_per_day'],
            // provisional_days covers the previous period too; the line is about the period shown.
            'provisional' => array_filter($summary['provisional_days'], static fn (string $day): bool => $day >= $period->from && $day <= $period->to) !== [],
            'tabs' => $tabs,
            'pages_tabs' => Panels::links($query, $tabs, 'pages', Panels::PAGES),
            'devices_tabs' => Panels::links($query, $tabs, 'devices', Panels::DEVICES),
            'pages' => Panels::meter($pages, $tabs['pages'] === 'top' ? 'views' : 'visits'),
            'devices' => Panels::meter($devices, 'visitors'),
            'agents' => Panels::meter($this->reader->aiAgents($from, $to), 'requests'),
            'bots' => Panels::meter($this->reader->bots($from, $to, $limit), 'requests'),
            'not_found' => Panels::meter($notFound, 'views'),
            'show_host' => Panels::severalHosts($pages, $notFound),
        ]);
    }

    /**
     * The top row: label key, value, and the change against the previous period ("kind": percent
     * from the reader's change(), "new" when there was nothing before, "none" when both are 0).
     *
     * @param array<string, mixed> $summary AnalyticsReader::summary()
     * @return list<array{label: string, value: int, kind: string, percent: ?float}>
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
            $percent = AnalyticsReader::change($value, $previous);
            $stats[] = [
                'label' => $label,
                'value' => $value,
                'percent' => $percent,
                'kind' => $percent !== null ? 'percent' : ($value > 0 ? 'new' : 'none'),
            ];
        }

        return $stats;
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
}
