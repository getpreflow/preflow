<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

/**
 * The AI agents analytics knows by a token in their user agent, each with its family (who runs
 * it) and its kind: crawler (fetches on its own, to train or to index) or user (fetches a page
 * because a person asked an assistant for it). LIST is the shipped list; a site adds tokens, or
 * changes a shipped one, with config/analytics.php ai_agents.
 *
 * Google-Extended and Applebot-Extended are robots.txt tokens only and never appear in a request.
 * DeviceDetector's AI categories cover the rest (as the family "Other AI", see Classifier).
 *
 * @since 0.98.0
 */
final readonly class AiAgents
{
    /** @var array<string, array{family: string, kind: 'crawler'|'user'}> token => family and kind */
    public const array LIST = [
        'GPTBot' => ['family' => 'OpenAI', 'kind' => 'crawler'],
        'OAI-SearchBot' => ['family' => 'OpenAI', 'kind' => 'crawler'],
        'ChatGPT-User' => ['family' => 'OpenAI', 'kind' => 'user'],
        'ClaudeBot' => ['family' => 'Anthropic', 'kind' => 'crawler'],
        'Claude-User' => ['family' => 'Anthropic', 'kind' => 'user'],
        'Claude-SearchBot' => ['family' => 'Anthropic', 'kind' => 'crawler'],
        'PerplexityBot' => ['family' => 'Perplexity', 'kind' => 'crawler'],
        'Perplexity-User' => ['family' => 'Perplexity', 'kind' => 'user'],
        'Google-CloudVertexBot' => ['family' => 'Google', 'kind' => 'crawler'],
        'GoogleOther' => ['family' => 'Google', 'kind' => 'crawler'],
        'Gemini-Deep-Research' => ['family' => 'Google', 'kind' => 'user'],
        'meta-externalagent' => ['family' => 'Meta', 'kind' => 'crawler'],
        'meta-externalfetcher' => ['family' => 'Meta', 'kind' => 'user'],
        'CCBot' => ['family' => 'Common Crawl', 'kind' => 'crawler'],
        'Bytespider' => ['family' => 'ByteDance', 'kind' => 'crawler'],
        'Amazonbot' => ['family' => 'Amazon', 'kind' => 'crawler'],
        'Applebot' => ['family' => 'Apple', 'kind' => 'crawler'],
        'MistralAI-User' => ['family' => 'Mistral', 'kind' => 'user'],
        'DuckAssistBot' => ['family' => 'DuckDuckGo', 'kind' => 'crawler'],
    ];

    /** @var array<string, array{family: string, kind: string}> the tokens, longest first */
    private array $agents;

    /** @param array<string, array{family: string, kind: string}> $site config/analytics.php ai_agents: added to LIST, a token of LIST replaced */
    public function __construct(array $site = [])
    {
        $agents = $site + self::LIST;
        // The longest token first, so a token that contains another is found as itself.
        uksort($agents, static fn (string $a, string $b): int => [strlen($b), $a] <=> [strlen($a), $b]);
        $this->agents = $agents;
    }

    /**
     * The agent whose token the user agent holds (case does not matter), or null.
     *
     * @return array{token: string, family: string, kind: string}|null
     */
    public function match(string $userAgent): ?array
    {
        foreach ($this->agents as $token => $agent) {
            if ($token !== '' && stripos($userAgent, $token) !== false) {
                return ['token' => $token, 'family' => $agent['family'], 'kind' => $agent['kind']];
            }
        }

        return null;
    }
}
