<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

use DeviceDetector\Cache\CacheInterface;
use DeviceDetector\DeviceDetector;

/**
 * Classes a request by its user agent, two of its headers and its network. The first class that
 * matches wins:
 *
 * 1. ai: the user agent holds a token of AiAgents (signal ai:<token>), or DeviceDetector puts it
 *    in one of its AI categories (family "Other AI", kind crawler; signal dd:<name>);
 * 2. bot: DeviceDetector names a bot (dd:<name>), a bot rule of UserAgentRules matches (a client
 *    that names itself as a bot or tool, ua:<rule>), or the user agent is empty (ua:empty);
 * 3. suspected: a suspected rule of UserAgentRules matches (an outdated or forged browser,
 *    ua:<rule>), the network is a datacenter (net:dc:<name>), Accept-Language is missing
 *    (hdr:no-lang), Accept is missing (hdr:no-accept), or the user agent is implausible: shorter
 *    than 20 characters, or an HTTP library such as curl that DeviceDetector did not name as a
 *    bot (ua:lib);
 * 4. visitor: everything else.
 *
 * Every signal found is kept, also those of the classes after the winner, so a re-score can
 * class the stored row again: it passes the headers back as the hdr:* signals say (a header
 * without its signal as any non-empty value), since only whether a header is there counts.
 *
 * One classifier reuses one DeviceDetector; keep it for many requests (a re-score of a day).
 * DeviceDetector parses its YAML rules on first use (about 0.3 s of CPU); give it a FileCache so
 * the next process reads them parsed (the provider does, in storage/analytics/cache).
 *
 * @since 0.98.0
 */
final class Classifier
{
    /** User agents of HTTP libraries, matched without case. */
    private const string LIBRARIES = '#(?:curl/|python-requests|python-urllib|Go-http-client|Java/|okhttp|libwww-perl|Wget/|axios/|node-fetch|aiohttp|httpx)#i';

    private readonly DeviceDetector $detector;

    /** @param CacheInterface|null $cache where DeviceDetector keeps its parsed rules (FileCache); null: this process only */
    public function __construct(
        private readonly AiAgents $agents = new AiAgents(),
        private readonly UserAgentRules $rules = new UserAgentRules(),
        ?CacheInterface $cache = null,
    ) {
        $this->detector = new DeviceDetector();
        if ($cache !== null) {
            $this->detector->setCache($cache);
        }
    }

    /**
     * @param array<string, string|list<string>> $headers lowercase names: accept, accept-language
     * @param array{name: string, asn: ?int, datacenter: bool}|null $network AnalyticsStore::network()
     */
    public function classify(string $userAgent, array $headers, ?array $network): Classification
    {
        $userAgent = trim($userAgent);
        $this->detector->setUserAgent($userAgent);
        $this->detector->parse();
        $bot = $this->detector->isBot() ? $this->detector->getBot() : null;
        $botName = is_array($bot) && is_string($bot['name'] ?? null) && $bot['name'] !== '' ? $bot['name'] : null;
        $client = $this->detector->getClient();
        $clientType = is_array($client) && is_string($client['type'] ?? null) ? $client['type'] : null;
        $clientName = is_array($client) ? ($client['name'] ?? null) : null;

        $signals = [];
        $class = null;
        $family = $agentKind = $name = null;

        // 1. ai
        $agent = $this->agents->match($userAgent);
        if ($agent !== null) {
            $signals[] = 'ai:' . $agent['token'];
            [$class, $family, $agentKind, $name] = ['ai', $agent['family'], $agent['kind'], $agent['token']];
        }
        if ($bot !== null) {
            $signals[] = 'dd:' . ($botName ?? 'unknown');
            if ($class === null && is_string($bot['category'] ?? null) && str_starts_with($bot['category'], 'AI ')) {
                [$class, $family, $agentKind, $name] = ['ai', 'Other AI', 'crawler', $botName];
            }
        }

        // 2. bot
        $rule = $this->rules->match($userAgent, $clientType === 'mobile app');
        if ($rule !== null) {
            $signals[] = 'ua:' . $rule['rule'];
        }
        if ($userAgent === '') {
            $signals[] = 'ua:empty';
        }
        $botRule = $rule !== null && $rule['class'] === 'bot';
        if ($class === null && ($bot !== null || $botRule || $userAgent === '')) {
            $class = 'bot';
            $name = $botName ?? ($botRule ? $rule['name'] : null);
        }

        // 3. suspected
        $suspected = $rule !== null && $rule['class'] === 'suspected';
        if ($network !== null && $network['datacenter']) {
            $signals[] = 'net:dc:' . $network['name'];
            $suspected = true;
        }
        foreach (['accept-language' => 'hdr:no-lang', 'accept' => 'hdr:no-accept'] as $header => $signal) {
            if (!self::present($headers[$header] ?? null)) {
                $signals[] = $signal;
                $suspected = true;
            }
        }
        if ($userAgent !== '' && $bot === null
            && (strlen($userAgent) < 20 || $clientType === 'library' || preg_match(self::LIBRARIES, $userAgent) === 1)) {
            $signals[] = 'ua:lib';
            $suspected = true;
        }
        if ($class === null) {
            $class = $suspected ? 'suspected' : 'visitor';
        }

        return new Classification(
            class: $class,
            family: $family,
            agentKind: $agentKind,
            botName: $name,
            signals: $signals,
            browser: $bot === null ? self::known($clientName) : null,
            os: $bot === null ? self::known($this->detector->getOs('name')) : null,
            device: $bot === null ? self::known($this->detector->getDeviceName()) : null,
        );
    }

    private static function present(mixed $value): bool
    {
        if (is_array($value)) {
            $value = implode(',', array_filter($value, 'is_string'));
        }

        return is_string($value) && trim($value) !== '';
    }

    /** DeviceDetector's value, or null for its "unknown" (UNK) and for nothing. */
    private static function known(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && $value !== DeviceDetector::UNKNOWN ? $value : null;
    }
}
