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
 * and metric names the form offers) and, once ready, what the reader answered: chart (TimelineChart::build()).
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
        $previous = $this->reader->summary($period->from, $period->to)['previous'];
        $chart = TimelineChart::build(
            $this->reader->timeline($period->from, $period->to),
            $this->reader->timeline($previous['from'], $previous['to']),
            $period->metric,
        );

        return $this->view('ready', $period, ['chart' => $chart]);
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
