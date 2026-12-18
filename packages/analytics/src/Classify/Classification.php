<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

/**
 * What a request was classed as (Classifier::classify()):
 *
 * - $class: visitor, ai, bot or suspected;
 * - $family and $agentKind (crawler or user) for an AI agent; $botName for a known bot, or the
 *   AI agent's name DeviceDetector gave;
 * - $signals: every signal found, also those of the classes after the one that won (ai:GPTBot,
 *   dd:Googlebot, ua:headless, ua:empty, net:dc:<name>, hdr:no-lang, hdr:no-accept, ua:declared, ua:lib for an HTTP library, ua:short for a very short
 *   user agent, ref:spam for a referrer on the spam list), so a
 *   re-score of the stored row knows what the request carried;
 * - $browser, $os and $device as DeviceDetector read them (null for a bot or when unknown).
 *
 * @since 0.98.0
 */
final readonly class Classification
{
    /** @param list<string> $signals */
    public function __construct(
        public string $class,
        public ?string $family,
        public ?string $agentKind,
        public ?string $botName,
        public array $signals,
        public ?string $browser = null,
        public ?string $os = null,
        public ?string $device = null,
    ) {
    }

    /**
     * The shape AnalyticsStore::rebuild()'s reclassify closure returns.
     *
     * @return array{class: string, family: ?string, agentKind: ?string, botName: ?string, signals: list<string>}
     */
    public function toArray(): array
    {
        return [
            'class' => $this->class,
            'family' => $this->family,
            'agentKind' => $this->agentKind,
            'botName' => $this->botName,
            'signals' => $this->signals,
        ];
    }
}
