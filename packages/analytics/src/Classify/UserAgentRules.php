<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

/**
 * User agents that are bots although DeviceDetector does not name them: automated browsers,
 * monitoring services, malformed or made-up user agents, and browsers and systems so old that
 * the requests that still carry them are scripts. Each rule has a short name, stored as the
 * signal ua:<name>.
 *
 * Only the user agent is read, so a re-score of the stored rows gives the same answer.
 *
 * @since 0.98.0
 */
final readonly class UserAgentRules
{
    /** Monitoring and uptime services, matched without case. */
    public const array MONITORS = [
        'UptimeRobot', 'Pingdom', 'StatusCake', 'Site24x7', 'Datadog', 'NewRelicPinger', 'GTmetrix',
        'NodePing', 'Better Uptime', 'Freshping', 'Checkly', 'Oh Dear',
    ];

    /**
     * The first rule the user agent matches, as the rule's name and the bot's name (the monitor's
     * own name for a monitor, else the rule's); null when none does.
     *
     * @param bool $mobileApp DeviceDetector read the user agent as a mobile app (an in-app
     *                        browser sends KHTML without Safari)
     * @return array{rule: string, name: string}|null
     */
    public function match(string $userAgent, bool $mobileApp = false): ?array
    {
        foreach (self::MONITORS as $monitor) {
            if (stripos($userAgent, $monitor) !== false) {
                return ['rule' => 'monitor', 'name' => $monitor];
            }
        }
        $rule = $this->rule($userAgent, $mobileApp);

        return $rule === null ? null : ['rule' => $rule, 'name' => $rule];
    }

    private function rule(string $ua, bool $mobileApp): ?string
    {
        return match (true) {
            // Automated browsers.
            str_contains($ua, 'HeadlessChrome') => 'headless',
            str_contains($ua, 'PhantomJS') => 'phantomjs',
            // Client hints ("Brand";v="1") sent as the user agent: a misconfigured script.
            preg_match('/^"[^"]+";v="\d+"/', $ua) === 1 => 'client-hints-as-ua',
            // A contact address in the user agent: a self-made crawler.
            preg_match('/@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $ua) === 1 => 'email',
            // Chrome without the Safari/537.36 every Chrome sends.
            str_contains($ua, 'Chrome/') && !str_contains($ua, 'Safari/537.36') => 'chrome-no-safari',
            // A bare Chrome user agent with no system in it.
            str_starts_with($ua, 'Mozilla/5.0') && str_contains($ua, 'AppleWebKit') && !str_contains($ua, '(')
                && preg_match('/Chrome\/\d+\.\d+\.\d+\.\d+ Safari\/537\.36$/', $ua) === 1 => 'bare-chrome',
            str_contains($ua, 'CCleaner') => 'ccleaner',
            // A 2019 iOS version that bots kept long after every phone updated.
            str_contains($ua, 'iPhone OS 13_2_3') => 'ios-13-2-3',
            // Browsers and systems no one browses with any more.
            preg_match('/MSIE (?:[67]\.|8\.0|9\.0)/', $ua) === 1 => 'old-ie',
            str_contains($ua, 'Trident/7.0') => 'trident',
            str_contains($ua, 'Opera Mini') => 'opera-mini',
            preg_match('/Opera\/[89]\./', $ua) === 1 => 'old-opera',
            preg_match('/Windows NT (?:5\.\d|6\.0)\b/', $ua) === 1 => 'old-windows',
            preg_match('/Mac OS X 10[._](\d+)/', $ua, $m) === 1 && (int) $m[1] < 14 => 'old-macos',
            str_contains($ua, 'Konqueror') => 'konqueror',
            str_contains($ua, 'PaleMoon') => 'palemoon',
            // An app's own HTTP stack (CFNetwork) answering for Darwin: a script, not a browser.
            preg_match('/CFNetwork\/\d+ Darwin/', $ua) === 1 => 'cfnetwork',
            // KHTML without Chrome or Safari (Konqueror's kin), except an in-app browser on iOS.
            str_contains($ua, 'KHTML') && !str_contains($ua, 'Chrome') && !str_contains($ua, 'Safari')
                && !$mobileApp && !self::iosWebView($ua) => 'khtml',
            str_contains($ua, 'chatlyio') || str_contains($ua, 'Slackbot') => 'chat-preview',
            default => null,
        };
    }

    /** An in-app browser on iOS (WKWebView): no Safari token, but iPhone or iPad and Mobile/. */
    private static function iosWebView(string $ua): bool
    {
        return preg_match('/\((?:iPhone|iPad)[;)]/', $ua) === 1
            && str_contains($ua, 'AppleWebKit')
            && preg_match('/\bMobile\//', $ua) === 1;
    }
}
