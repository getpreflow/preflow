<?php

declare(strict_types=1);

namespace Preflow\Analytics\Console;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\DayTotals;
use Preflow\Analytics\Lists\DatacenterNames;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Core\Application;
use Preflow\DevTools\Command\CommandInterface;

/**
 * analytics:rescore <from> [<to>]: classes every raw row of the days from <from> to <to>
 * (Y-m-d, both included; <to> defaults to <from>) again with the current lists and rules
 * (the site's ai_agents and datacenter_names, the shipped agents, rules and names), then rebuilds
 * the days' totals. A final day stays final. It prints, per day, the visitors and page views by
 * class before and after.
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
    private const string USAGE = 'Usage: preflow analytics:rescore <from> [<to>] (days as YYYY-MM-DD)';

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
        return 'Class the raw rows of past days again with the current lists and rules and rebuild their totals (analytics:rescore <from> [<to>]; networks as stored with each row)';
    }

    public function execute(array $args): int
    {
        if (in_array('--help', $args, true)) {
            echo self::USAGE . "\n\n" . self::help() . "\n";

            return 0;
        }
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
            $classifier = $container->get(Classifier::class);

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

            $datacenters = new DatacenterNames($config->datacenterNames);
            $reclassify = static fn (array $row): array => $classifier->classify(
                (string) $row['userAgent'],
                self::headers($row['signals']),
                self::network($row, $datacenters),
            )->toArray();
            foreach ($rescore as $day) {
                $store->rebuild($day, $reclassify);
                $after = $store->days($day, $day)[0] ?? null;
                self::report($day, $before[$day] ?? null, $after);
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
        return "Classes every raw row of the days again with the current lists and rules, then rebuilds the\n"
            . "days' totals; a final day stays final. Raw rows are kept retention_days: a day without them is\n"
            . "refused. The address of a request is never stored, so its network is the one stored with the\n"
            . "row: a datacenter when it was one then, or when its name matches a datacenter name now. Cloud\n"
            . "ranges imported since reach past days only through those stored names.";
    }

    /**
     * The headers a row is classed with, as its signals say (only whether they were there counts).
     *
     * @param mixed $signals
     * @return array<string, string>
     */
    private static function headers(mixed $signals): array
    {
        $signals = is_array($signals) ? $signals : [];
        $headers = [];
        if (!in_array('hdr:no-lang', $signals, true)) {
            $headers['accept-language'] = '*';
        }
        if (!in_array('hdr:no-accept', $signals, true)) {
            $headers['accept'] = '*/*';
        }

        return $headers;
    }

    /**
     * The row's network as stored: its name and ASN, a datacenter when the row had a net:dc:
     * signal or its name matches a datacenter name now.
     *
     * @param array<string, mixed> $row
     * @return array{name: string, asn: ?int, datacenter: bool}|null
     */
    private static function network(array $row, DatacenterNames $datacenters): ?array
    {
        $name = $row['network'] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }
        $datacenter = $datacenters->matches($name);
        foreach (is_array($row['signals'] ?? null) ? $row['signals'] : [] as $signal) {
            if (is_string($signal) && str_starts_with($signal, 'net:dc:')) {
                $datacenter = true;
            }
        }

        return ['name' => $name, 'asn' => is_int($row['asn'] ?? null) ? $row['asn'] : null, 'datacenter' => $datacenter];
    }

    private static function report(string $day, ?DayTotals $before, ?DayTotals $after): void
    {
        echo $day . ($after?->final === true ? ' (final)' : ' (open)') . "\n";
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
