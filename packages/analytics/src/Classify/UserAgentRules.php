<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

/**
 * User agents DeviceDetector does not name as bots, each rule with a short name (stored as the
 * signal ua:<name>) and a class:
 *
 * - bot: the client names itself as a bot or tool (an automated browser, a monitoring service,
 *   a chat link preview, a contact address in the user agent, or a "+http://" address or
 *   "compatible; Name/1.0; http..." comment that declares a crawler, rule "declared");
 * - suspected: an outdated or forged browser (old Internet Explorer, Windows, macOS or Opera,
 *   a Chrome user agent missing what every Chrome sends, client hints sent as the user agent, …):
 *   often a script, but it does not say so.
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
     * The first rule the user agent matches, bot rules before suspected ones: the rule's name,
     * the bot's name (the monitor's own name for a monitor, else the rule's; null for a
     * suspected rule) and the class; null when none does.
     *
     * @param bool $mobileApp DeviceDetector read the user agent as a mobile app (an in-app
     *                        browser sends KHTML without Safari)
     * @return array{rule: string, name: ?string, class: 'bot'|'suspected'}|null
     */
    public function match(string $userAgent, bool $mobileApp = false): ?array
    {
        foreach (self::MONITORS as $monitor) {
            if (stripos($userAgent, $monitor) !== false) {
                return ['rule' => 'monitor', 'name' => $monitor, 'class' => 'bot'];
            }
        }
        $bot = self::botRule($userAgent);
        if ($bot !== null) {
            return ['rule' => $bot, 'name' => $bot, 'class' => 'bot'];
        }
        $declared = self::declaredName($userAgent);
        if ($declared !== null) {
            return ['rule' => 'declared', 'name' => $declared, 'class' => 'bot'];
        }
        $suspected = self::suspectedRule($userAgent, $mobileApp);

        return $suspected === null ? null : ['rule' => $suspected, 'name' => null, 'class' => 'suspected'];
    }

    /** Clients that name themselves as bots or tools. */
    private static function botRule(string $ua): ?string
    {
        return match (true) {
            // Automated browsers.
            str_contains($ua, 'HeadlessChrome') => 'headless',
            str_contains($ua, 'PhantomJS') => 'phantomjs',
            // A contact address in the user agent: a self-made crawler.
            preg_match('/@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $ua) === 1 => 'email',
            // Chat apps fetching a link preview.
            str_contains($ua, 'chatlyio') || str_contains($ua, 'Slackbot') => 'chat-preview',
            default => null,
        };
    }

    /**
     * A crawler that declares itself: a "+http://" or "+https://" contact address, or an
     * "compatible; Name/1.0; ...http..." comment. Its name is the product token without the
     * version: the one after "compatible;", else the first Name/version of the user agent that is
     * not Mozilla. Null when the user agent declares nothing, or declares no name.
     */
    private static function declaredName(string $ua): ?string
    {
        $compatible = preg_match('/compatible;\s*([^\/;\s()]+)\/[^;)\s]*[^)]*http/i', $ua, $m) === 1;
        if (!$compatible && !str_contains($ua, '+http://') && !str_contains($ua, '+https://')) {
            return null;
        }
        if ($compatible) {
            return $m[1];
        }
        if (preg_match_all('/(?<![\w.-])([A-Za-z][\w.-]*)\/\d[\w.]*/', $ua, $tokens) > 0) {
            foreach ($tokens[1] as $token) {
                if (strcasecmp($token, 'Mozilla') !== 0) {
                    return $token;
                }
            }
        }

        return null;
    }

    /** Outdated or forged browsers. */
    private static function suspectedRule(string $ua, bool $mobileApp): ?string
    {
        return match (true) {
            // Client hints ("Brand";v="1") sent as the user agent: a misconfigured script.
            preg_match('/^"[^"]+";v="\d+"/', $ua) === 1 => 'client-hints-as-ua',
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
