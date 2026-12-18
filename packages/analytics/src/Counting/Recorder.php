<?php

declare(strict_types=1);

namespace Preflow\Analytics\Counting;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Hit;
use Preflow\Analytics\Sources\SourceGroups;
use Preflow\Analytics\Sources\Sources;
use Preflow\Analytics\Store\AnalyticsStore;
use Preflow\Analytics\Store\Countries;
use Preflow\Analytics\Store\DayIsFinal;
use Preflow\Auth\Access\Access;
use Preflow\Auth\AuthManager;
use Preflow\Core\Http\ClientIp;

/**
 * Stores one counted request, after its response has gone out (AnalyticsObserver hands it over):
 *
 * 1. leaves out staff (LeftOut): someone signed in who holds analytics.view (in any guard they
 *    are signed in with), or anyone signed in when exclude_signed_in is on. Without preflow/auth
 *    nobody is signed in, so nobody is left out;
 * 2. works out the day (the date in the analytics timezone), the day's visitor hash
 *    (hash_hmac of the client's network and user agent, keyed with the day's salt and the site's
 *    origin, never the request's host), the network the address belongs to, its country (geo on and a country list imported), the class, and
 *    where it came from (Sources: utm_source, ref or the referrer's host, and the campaign);
 * 3. stores it (AnalyticsStore::record()). A request timed on a day that is already final is
 *    skipped quietly (DayIsFinal): final totals never change.
 *
 * The address is used here and dropped: only the hash, the network's name and ASN and the country's two letters are stored.
 * Nothing it does can reach the response: when the store has no tables yet it skips, warning
 * once; any other failure is logged as one warning that names the exception's class only, since
 * a driver's message may quote the address it was given.
 *
 * @since 0.98.0
 */
final class Recorder
{
    private bool $warnedNotReady = false;

    private readonly LeftOut $leftOut;

    private readonly Sources $sources;

    /** @param \Closure(string): void $warn logs a warning (the app's logger, or PHP's error log) */
    public function __construct(
        private readonly AnalyticsStore $store,
        private readonly Classifier $classifier,
        private readonly AnalyticsConfig $config,
        private readonly string $siteUrl,
        private readonly \DateTimeZone $timezone,
        private readonly \Closure $warn,
        ?AuthManager $auth = null,
        ?Access $access = null,
        ?Sources $sources = null,
    ) {
        $this->leftOut = new LeftOut($config, $auth, $access);
        $this->sources = $sources ?? new Sources(new SourceGroups($config->sourceGroups));
    }

    /**
     * $fields as AnalyticsObserver copies them. id, sameSite and script (since 0.106.0) may be
     * missing: no id lets the store make one, no sameSite stores it as not known (null).
     *
     * @param array{ip: ?string, userAgent: string, accept: string, acceptLanguage: string, host: string, path: string, query: string, referrer: ?string, kind: string, at: int, sameSite?: bool, id?: ?string, script?: bool} $fields
     */
    public function record(array $fields): void
    {
        try {
            if ($this->leftOut->current()) {
                return;
            }
            if (!$this->store->ready()) {
                if (!$this->warnedNotReady) {
                    $this->warnedNotReady = true;
                    ($this->warn)('Analytics is on, but its tables are missing: run `preflow migrate`. Requests are not counted until then.');
                }

                return;
            }
            $day = (new \DateTimeImmutable('@' . $fields['at']))->setTimezone($this->timezone)->format('Y-m-d');
            $ip = $fields['ip'] !== null && filter_var($fields['ip'], FILTER_VALIDATE_IP) !== false ? $fields['ip'] : null;
            $visitor = substr(hash_hmac(
                'sha256',
                ($ip === null ? '' : ClientIp::network($ip)) . "\n" . $fields['userAgent'],
                $this->store->salt($day) . "\n" . $this->siteUrl,
            ), 0, 32);
            $network = $ip === null ? null : $this->store->network(self::hex($ip));
            $country = $ip !== null && $this->config->geo && $this->store instanceof Countries ? $this->store->country(self::hex($ip)) : null;
            $class = $this->classifier->classify(
                $fields['userAgent'],
                ['accept' => $fields['accept'], 'accept-language' => $fields['acceptLanguage']],
                $network,
                $fields['referrer'],
            );
            $source = $this->sources->of($fields['query'], $fields['referrer'], $fields['sameSite'] ?? null);

            $this->store->record(new Hit(
                day: $day,
                at: $fields['at'],
                host: $fields['host'],
                path: $fields['path'],
                query: $fields['query'],
                kind: $fields['kind'],
                visitor: $visitor,
                class: $class->class,
                family: $class->family,
                agentKind: $class->agentKind,
                botName: $class->botName,
                signals: $class->signals,
                userAgent: $fields['userAgent'],
                referrer: $fields['referrer'],
                network: $network['name'] ?? null,
                asn: $network['asn'] ?? null,
                browser: $class->browser,
                os: $class->os,
                device: $class->device,
                id: $fields['id'] ?? null,
                sameSiteReferrer: $fields['sameSite'] ?? null,
                script: $fields['script'] ?? false,
                source: $source['source'],
                utmMedium: $source['utm_medium'],
                utmCampaign: $source['utm_campaign'],
                utmContent: $source['utm_content'],
                utmTerm: $source['utm_term'],
                country: $country,
            ));
        } catch (DayIsFinal) {
            // A request timed on a day already final (a slow request, a clock step back): its
            // totals never change again, so it is not counted. Not a failure, nothing to log.
        } catch (\Throwable $e) {
            ($this->warn)(sprintf('Analytics could not count a request (%s); the response was not affected.', $e::class));
        }
    }

    /** The 16-byte address as 32 hex characters, IPv4 as IPv4-mapped IPv6 (as the network ranges are stored). */
    private static function hex(string $ip): string
    {
        $packed = (string) inet_pton($ip);

        return bin2hex(strlen($packed) === 4 ? str_repeat("\0", 10) . "\xff\xff" . $packed : $packed);
    }
}
