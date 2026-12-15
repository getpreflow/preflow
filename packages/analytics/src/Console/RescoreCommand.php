<?php

declare(strict_types=1);

namespace Preflow\Analytics\Console;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Behaviour\DayScore;
use Preflow\Analytics\Behaviour\DayScoring;
use Preflow\Analytics\Classify\StoredRowClassifier;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\RawRows;
use Preflow\Core\Application;
use Preflow\DevTools\Command\CommandInterface;

/**
 * analytics:rescore <from> [<to>] [--dry-run]: classes every raw row of the days from <from> to
 * <to> (Y-m-d, both included; <to> defaults to <from>) again with the current lists and rules
 * (the site's ai_agents and datacenter_names, the shipped agents, rules and names), scores the
 * days with the current behaviour checks (DayScoring, as finalisation does), then rebuilds the
 * days' totals. A final day stays final. It prints, per day, what scoring moves (to suspected,
 * per check, back to visitor, and "classed again" per stored class → new class for the rows the
 * current rules class differently, in visitor-days and page views), then the visitors and page
 * views by class before and after.
 *
 * --dry-run prints what scoring would move and changes nothing, so a new threshold can be tried
 * on past days first. Scoring starts each row again from what its request earned, so a check
 * turned off or a threshold raised moves rows back to visitor on the next re-score.
 *
 * A store that cannot give raw rows one by one (no RawRows) is classed again as before, but not
 * scored; the command says so.
 *
 * Raw rows are kept retention_days: a day in the range that has totals but no raw rows left is
 * refused, named, and then nothing is re-scored (narrow the range).
 *
 * What a row is classed from: its user agent; its headers as its stored signals say (hdr:no-lang
 * means Accept-Language was missing, hdr:no-accept means Accept was; only whether a header was
 * there counts); and its network as stored with the row, since the address is never stored and
 * cannot be looked up again: the network's name and ASN from the request, a datacenter when the
 * row had a net:dc: signal or its name matches a datacenter name now. So imported cloud ranges
 * that changed since reach past days only through the network names stored with their rows.
 *
 * @since 0.98.0
 */
final class RescoreCommand implements CommandInterface
{
    private const string USAGE = 'Usage: preflow analytics:rescore <from> [<to>] [--dry-run] (days as YYYY-MM-DD)';

    /** @param (\Closure(): Application)|null $appFactory returns a booted application (tests) */
    public function __construct(
        private readonly ?\Closure $appFactory = null,
    ) {
    }

    public function getName(): string
    {
        return 'analytics:rescore';
    }

    public function getDescription(): string
    {
        return 'Class and score the raw rows of past days again with the current lists, rules and behaviour checks and rebuild their totals (analytics:rescore <from> [<to>] [--dry-run]; networks as stored with each row)';
    }

    public function execute(array $args): int
    {
        if (in_array('--help', $args, true)) {
            echo self::USAGE . "\n\n" . self::help() . "\n";

            return 0;
        }
        $dryRun = in_array('--dry-run', $args, true);
        $args = array_values(array_filter($args, static fn (string $arg): bool => $arg !== '--dry-run'));
        $from = $args[0] ?? '';
        $to = $args[1] ?? $from;
        if (count($args) > 2 || !self::isDay($from) || !self::isDay($to) || $from > $to) {
            echo self::USAGE . "\n";

            return 1;
        }

        try {
            $container = $this->app()->container();
            $config = $container->get(AnalyticsConfig::class);
            if (!$config->enabled) {
                echo "Analytics is off (config/analytics.php enabled): nothing to re-score.\n";

                return 1;
            }
            $store = $container->get(AnalyticsStore::class);

            $before = [];
            foreach ($store->days($from, $to) as $totals) {
                $before[$totals->day] = $totals;
            }
            $rescore = [];
            $pruned = [];
            for ($day = $from; $day <= $to; $day = self::next($day)) {
                if ($store->hasRawRows($day)) {
                    $rescore[] = $day;
                } elseif (isset($before[$day])) {
                    $pruned[] = $day;
                }
            }
            if ($pruned !== []) {
                echo sprintf(
                    "Refused: %s %s no raw rows left (raw rows are kept %d days); %s stay as they are. Nothing was re-scored.\n",
                    implode(', ', $pruned),
                    count($pruned) === 1 ? 'has' : 'have',
                    $config->retentionDays,
                    count($pruned) === 1 ? 'its totals' : 'their totals',
                );

                return 1;
            }
            if ($rescore === []) {
                echo "Nothing counted from {$from} to {$to}.\n";

                return 0;
            }

            $scoring = $container->get(DayScoring::class);
            $classifier = $container->get(StoredRowClassifier::class);
            foreach ($rescore as $day) {
                if ($dryRun) {
                    echo $day . " (dry run)\n";
                    $score = $store instanceof RawRows ? $scoring->plan($day) : null;
                    self::moves($score);
                    self::visitorViews($score, $before[$day] ?? null);
                    continue;
                }
                if ($store instanceof RawRows) {
                    $score = $scoring->plan($day);
                    $scoring->apply($day, $score);
                } else {
                    // Classed again row by row inside rebuild(), without a whole day to look at: not scored.
                    $score = null;
                    $store->rebuild($day, static fn (array $row): array => $classifier->classify($row)->toArray());
                }
                $after = $store->days($day, $day)[0] ?? null;
                echo $day . ($after?->final === true ? ' (final)' : ' (open)') . "\n";
                self::moves($score);
                self::visitorViews($score, $before[$day] ?? null);
                self::report($before[$day] ?? null, $after);
            }
            if ($dryRun) {
                echo "Dry run: nothing was changed.\n";
            }
        } catch (\Throwable $e) {
            echo 'analytics:rescore failed: ' . $e->getMessage() . "\n";

            return 1;
        }

        return 0;
    }

    /** The command's longer help (--help). */
    private static function help(): string
    {
        return "Classes every raw row of the days again with the current lists and rules, scores the days with\n"
            . "the current behaviour checks, then rebuilds the days' totals; a final day stays final. It prints\n"
            . "what scoring moves: to suspected per check and back to visitor, in visitor-days and page views.\n"
            . "--dry-run prints only that and changes nothing. Raw rows are kept retention_days: a day without them is\n"
            . "refused. The address of a request is never stored, so its network is the one stored with the\n"
            . "row: a datacenter when it was one then, or when its name matches a datacenter name now. Cloud\n"
            . "ranges imported since reach past days only through those stored names.";
    }

    /**
     * What scoring moves on a day: to suspected per check, back to visitor, and the rows the
     * current rules class differently (null: not scored).
     */
    private static function moves(?DayScore $score): void
    {
        if ($score === null) {
            echo "  not scored: this store cannot give a day's raw rows one by one\n";

            return;
        }
        foreach ($score->toSuspected as $check => $moved) {
            printf("  to suspected: %s %d visitor-days, %d page views\n", $check, $moved['visitor_days'], $moved['page_views']);
        }
        printf("  back to visitor: %d visitor-days, %d page views\n", $score->toVisitor['visitor_days'], $score->toVisitor['page_views']);
        foreach ($score->reclassed as $from => $to) {
            foreach ($to as $class => $moved) {
                printf("  classed again: %s → %s  %d visitor-days, %d page views\n", $from, $class, $moved['visitor_days'], $moved['page_views']);
            }
        }
    }

    /**
     * The visitor page views stored now and what they will be after the re-score, worked out from
     * the score alone so a dry run and a real run print the same line. Rows leave visitor through
     * a check (toSuspected) or because the rules class them differently now (reclassed from
     * visitor); they come back through toVisitor or reclassed to visitor. A row both reclassed to
     * visitor and moved by a check is counted once in and once out, so it nets to nothing.
     * Not printed without a score (a store without raw rows).
     */
    private static function visitorViews(?DayScore $score, ?DayTotals $before): void
    {
        if ($score === null) {
            return;
        }
        $now = $before?->pageViews['visitor'] ?? 0;
        $after = $now + $score->toVisitor['page_views'];
        foreach ($score->toSuspected as $moved) {
            $after -= $moved['page_views'];
        }
        foreach ($score->reclassed as $from => $to) {
            foreach ($to as $class => $moved) {
                if ($class === 'visitor' && $from !== 'visitor') {
                    $after += $moved['page_views'];
                } elseif ($from === 'visitor' && $class !== 'visitor') {
                    $after -= $moved['page_views'];
                }
            }
        }
        printf("  visitor page views: %d → %d\n", $now, $after);
    }

    /** The visitors and page views by class, before and after. */
    private static function report(?DayTotals $before, ?DayTotals $after): void
    {
        foreach (['visitors' => 'visitors', 'page views' => 'pageViews'] as $label => $property) {
            $parts = [];
            foreach (AnalyticsStore::CLASSES as $class) {
                $parts[] = sprintf('%s %d → %d', $class, $before?->{$property}[$class] ?? 0, $after?->{$property}[$class] ?? 0);
            }
            printf("  %-11s %s\n", $label, implode(', ', $parts));
        }
    }

    private static function isDay(string $day): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $date !== false && $date->format('Y-m-d') === $day;
    }

    private static function next(string $day): string
    {
        return (new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
    }

    private function app(): Application
    {
        if ($this->appFactory !== null) {
            return ($this->appFactory)();
        }
        $app = Application::create(getcwd() ?: '.');
        $app->boot();

        return $app;
    }
}
