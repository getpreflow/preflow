<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Classify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Classify\AiAgents;
use Preflow\Analytics\Classify\Classification;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Classify\ReferrerSpam;

final class ClassifierTest extends TestCase
{
    private const string CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const string IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    /** What a browser sends. */
    private const array BROWSER = ['accept' => 'text/html,application/xhtml+xml', 'accept-language' => 'de-CH,de;q=0.9'];

    private function classify(string $userAgent, array $headers = self::BROWSER, ?array $network = null, array $aiAgents = []): Classification
    {
        return (new Classifier(new AiAgents($aiAgents)))->classify($userAgent, $headers, $network);
    }

    /** @return iterable<string, array{string, string, string}> token => [token, family, kind] */
    public static function aiTokens(): iterable
    {
        $rows = [
            ['GPTBot', 'OpenAI', 'crawler'],
            ['OAI-SearchBot', 'OpenAI', 'crawler'],
            ['ChatGPT-User', 'OpenAI', 'user'],
            ['ClaudeBot', 'Anthropic', 'crawler'],
            ['Claude-User', 'Anthropic', 'user'],
            ['Claude-SearchBot', 'Anthropic', 'crawler'],
            ['PerplexityBot', 'Perplexity', 'crawler'],
            ['Perplexity-User', 'Perplexity', 'user'],
            ['Google-CloudVertexBot', 'Google', 'crawler'],
            ['GoogleOther', 'Google', 'crawler'],
            ['Gemini-Deep-Research', 'Google', 'user'],
            ['meta-externalagent', 'Meta', 'crawler'],
            ['meta-externalfetcher', 'Meta', 'user'],
            ['CCBot', 'Common Crawl', 'crawler'],
            ['Bytespider', 'ByteDance', 'crawler'],
            ['Amazonbot', 'Amazon', 'crawler'],
            ['Applebot', 'Apple', 'crawler'],
            ['MistralAI-User', 'Mistral', 'user'],
            ['DuckAssistBot', 'DuckDuckGo', 'crawler'],
        ];
        foreach ($rows as [$token, $family, $kind]) {
            yield $token => [$token, $family, $kind];
        }
    }

    #[DataProvider('aiTokens')]
    public function test_each_ai_token_has_its_family_and_kind(string $token, string $family, string $kind): void
    {
        // As the agents send it, and with no browser headers: still ai, never bot or suspected.
        $c = $this->classify('Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ' . $token . '/1.0; +https://example.test/bot)', []);

        $this->assertSame('ai', $c->class);
        $this->assertSame($family, $c->family);
        $this->assertSame($kind, $c->agentKind);
        $this->assertContains('ai:' . $token, $c->signals);
        $this->assertSame(AiAgents::LIST[$token], ['family' => $family, 'kind' => $kind]);
    }

    public function test_the_spec_list_is_complete(): void
    {
        $this->assertSame(array_keys(iterator_to_array(self::aiTokens())), array_keys(AiAgents::LIST));
    }

    public function test_device_detectors_ai_category_is_other_ai(): void
    {
        $c = $this->classify('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36; compatible; YouBot');

        $this->assertSame('ai', $c->class);
        $this->assertSame('Other AI', $c->family);
        $this->assertSame('crawler', $c->agentKind);
        $this->assertSame('YouBot', $c->botName);
        $this->assertContains('dd:YouBot', $c->signals);
    }

    public function test_googlebot_and_bingbot_are_bots(): void
    {
        $google = $this->classify('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
        $bing = $this->classify('Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)');

        $this->assertSame(['bot', 'Googlebot'], [$google->class, $google->botName]);
        $this->assertContains('dd:Googlebot', $google->signals);
        $this->assertSame(['bot', 'BingBot'], [$bing->class, $bing->botName]);
        $this->assertNull($google->family);
        $this->assertNull($google->agentKind);
    }

    public function test_empty_user_agent_is_a_bot(): void
    {
        $c = $this->classify('');

        $this->assertSame('bot', $c->class);
        $this->assertContains('ua:empty', $c->signals);
        $this->assertNull($c->botName, 'a bot without a name');
    }

    public function test_ported_bot_rules_are_bots(): void
    {
        // Clients that name themselves as bots or tools.
        $cases = [
            'headless' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36',
            'phantomjs' => 'Mozilla/5.0 (Unknown; Linux x86_64) AppleWebKit/538.1 (KHTML, like Gecko) PhantomJS/2.1.1 Safari/538.1',
            'email' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 contact@example.test',
            'chat-preview' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 chatlyio/1.0',
            'monitor' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Checkly/1.0',
        ];
        foreach ($cases as $rule => $ua) {
            $c = $this->classify($ua);
            $this->assertSame('bot', $c->class, $rule);
            $this->assertContains('ua:' . $rule, $c->signals, $rule);
        }
        $this->assertSame('Checkly', $this->classify($cases['monitor'])->botName);
    }

    public function test_outdated_or_forged_browsers_are_suspected(): void
    {
        $cases = [
            'old-ie' => 'Mozilla/4.0 (compatible; MSIE 7.0; Windows NT 6.1)',
            'old-windows' => 'Mozilla/5.0 (Windows NT 5.1; rv:52.0) Gecko/20100101 Firefox/52.0',
            'old-macos' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_11_6) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/11.1.2 Safari/605.1.15',
            'opera-mini' => 'Opera/9.80 (J2ME/MIDP; Opera Mini/9.80 (S60; SymbOS; Opera Mobi/23.348; U; en) Presto/2.5.25 Version/10.54',
            'ios-13-2-3' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 13_2_3 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.0.3 Mobile/15E148 Safari/604.1',
            'chrome-no-safari' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0',
            'client-hints-as-ua' => '"Chromium";v="131", "Not_A Brand";v="24"',
        ];
        foreach ($cases as $rule => $ua) {
            $c = $this->classify($ua);
            $this->assertSame('suspected', $c->class, $rule);
            $this->assertContains('ua:' . $rule, $c->signals, $rule);
            $this->assertNull($c->botName, $rule);
        }
        // A bot rule still wins over a browser rule, and DeviceDetector's bot over both.
        $this->assertSame('bot', $this->classify('Mozilla/4.0 (compatible; MSIE 7.0; Windows NT 6.1) HeadlessChrome/1.0')->class);
    }

    public function test_declared_crawler_is_a_bot_named_by_its_product_token(): void
    {
        $c = $this->classify('Mozilla/5.0 (compatible; ibou-search/1.0; +https://ibou.example/bot)');
        $this->assertSame('bot', $c->class);
        $this->assertSame('ibou-search', $c->botName);
        $this->assertContains('ua:declared', $c->signals);
    }

    public function test_declared_crawler_without_compatible_comment(): void
    {
        $c = $this->classify('SiteCheck/2.3 (+http://check.example/about)');
        $this->assertSame('bot', $c->class);
        $this->assertSame('SiteCheck', $c->botName);
        $this->assertContains('ua:declared', $c->signals);
    }

    public function test_known_bot_keeps_its_name(): void
    {
        $c = $this->classify('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
        $this->assertSame('bot', $c->class);
        $this->assertSame('Googlebot', $c->botName, "DeviceDetector's name, not the token rule's");
    }

    public function test_ai_agent_wins_over_declared(): void
    {
        $c = $this->classify('Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)');
        $this->assertSame('ai', $c->class);
    }

    /** @return iterable<string, array{string, string}> */
    public static function libraries(): iterable
    {
        yield 'curl' => ['curl/8.4.0', 'curl'];
        yield 'python-requests' => ['python-requests/2.31.0', 'python-requests'];
        yield 'go' => ['Go-http-client/1.1', 'go-http-client'];
        yield 'okhttp' => ['okhttp/4.12.0', 'okhttp'];
    }

    /** An HTTP library says what it is: a script, so a bot (it used to be only suspected). */
    #[DataProvider('libraries')]
    public function test_libraries_are_bots_named_after_the_library(string $ua, string $name): void
    {
        $c = $this->classify($ua);
        $this->assertSame('bot', $c->class, $ua);
        $this->assertSame($name, $c->botName, $ua);
        $this->assertContains('ua:lib', $c->signals, $ua);
    }

    /** A short user agent that names nothing is only a hint: suspected, signal ua:short (not ua:lib). */
    public function test_short_unknown_ua_stays_suspected_with_ua_short(): void
    {
        foreach (['Spiderworld-LAB', 'FetchThing/1', 'Mozilla/5.0 (X11)'] as $ua) {
            $c = $this->classify($ua);
            $this->assertSame('suspected', $c->class, $ua);
            $this->assertContains('ua:short', $c->signals, $ua);
            $this->assertNotContains('ua:lib', $c->signals, $ua);
        }
    }

    /** 21 characters is not short: with browser headers it carries no ua:* signal and stays a visitor. */
    public function test_ua_of_twenty_one_characters_is_not_short(): void
    {
        $c = $this->classify('SiteLinkDiscovery/0.1');
        $this->assertSame('visitor', $c->class);
        $this->assertSame([], $c->signals);
    }

    public function test_real_browser_is_unchanged(): void
    {
        $c = $this->classify(self::CHROME);
        $this->assertSame('visitor', $c->class);
        $this->assertSame([], array_values(array_filter($c->signals, static fn (string $s): bool => str_starts_with($s, 'ua:'))));
    }

    public function test_datacenter_network_is_suspected_unless_declared(): void
    {
        $dc = ['name' => 'Example Cloud', 'asn' => 64500, 'datacenter' => true];

        $browser = $this->classify(self::CHROME, self::BROWSER, $dc);
        $this->assertSame('suspected', $browser->class);
        $this->assertSame(['net:dc:Example Cloud'], $browser->signals);

        $agent = $this->classify('Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', self::BROWSER, $dc);
        $this->assertSame('ai', $agent->class, 'a declared AI agent stays one');
        $this->assertContains('net:dc:Example Cloud', $agent->signals, 'signals are kept for a re-score');

        $bot = $this->classify('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', self::BROWSER, $dc);
        $this->assertSame('bot', $bot->class, 'a declared bot stays one');

        $home = $this->classify(self::CHROME, self::BROWSER, ['name' => 'Example Telecom', 'asn' => 64501, 'datacenter' => false]);
        $this->assertSame('visitor', $home->class);
    }

    public function test_missing_accept_language_is_suspected(): void
    {
        $noLang = $this->classify(self::CHROME, ['accept' => 'text/html']);
        $this->assertSame('suspected', $noLang->class);
        $this->assertSame(['hdr:no-lang'], $noLang->signals);

        $noAccept = $this->classify(self::CHROME, ['accept-language' => 'en']);
        $this->assertSame('suspected', $noAccept->class);
        $this->assertSame(['hdr:no-accept'], $noAccept->signals);

        $empty = $this->classify(self::CHROME, ['accept' => 'text/html', 'accept-language' => '']);
        $this->assertSame(['hdr:no-lang'], $empty->signals, 'an empty header counts as missing');

        // A re-score passes a placeholder for a header that was there: only presence counts.
        $placeholder = $this->classify(self::CHROME, ['accept' => '*', 'accept-language' => '*']);
        $this->assertSame('visitor', $placeholder->class);
    }

    public function test_a_normal_browser_is_a_visitor_with_browser_os_device(): void
    {
        $mac = $this->classify(self::CHROME);
        $this->assertSame('visitor', $mac->class);
        $this->assertSame([], $mac->signals);
        $this->assertSame(['Chrome', 'Mac', 'desktop'], [$mac->browser, $mac->os, $mac->device]);
        $this->assertNull($mac->family);
        $this->assertNull($mac->botName);

        $phone = $this->classify(self::IPHONE);
        $this->assertSame('visitor', $phone->class);
        $this->assertSame(['Mobile Safari', 'iOS', 'smartphone'], [$phone->browser, $phone->os, $phone->device]);

        // The classifier is reused: the earlier result does not leak into the next.
        $this->assertSame('bot', $this->classify('')->class);
        $again = (new Classifier(new AiAgents([])));
        $again->classify('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', self::BROWSER, null);
        $this->assertSame('visitor', $again->classify(self::CHROME, self::BROWSER, null)->class);
        $this->assertSame('Chrome', $again->classify(self::CHROME, self::BROWSER, null)->browser);
    }

    public function test_site_ai_agents_extend_the_list(): void
    {
        $site = ['ExampleAgent' => ['family' => 'Example', 'kind' => 'user'], 'GPTBot' => ['family' => 'Renamed', 'kind' => 'crawler']];

        $c = $this->classify('Mozilla/5.0 (compatible; ExampleAgent/2.0)', self::BROWSER, null, $site);
        $this->assertSame(['ai', 'Example', 'user'], [$c->class, $c->family, $c->agentKind]);
        $this->assertContains('ai:ExampleAgent', $c->signals);

        $overridden = $this->classify('Mozilla/5.0 (compatible; GPTBot/1.1)', self::BROWSER, null, $site);
        $this->assertSame('Renamed', $overridden->family, 'a site entry replaces the shipped one');

        $this->assertNotSame('ai', $this->classify('Mozilla/5.0 (compatible; ExampleAgent/2.0)')->class, 'without the entry it is not an agent');
    }

    public function test_classification_is_an_array_for_a_rescore(): void
    {
        $c = $this->classify(self::CHROME, ['accept' => 'text/html']);

        $this->assertSame(
            ['class' => 'suspected', 'family' => null, 'agentKind' => null, 'botName' => null, 'signals' => ['hdr:no-lang']],
            $c->toArray(),
        );
    }

    private function spam(): ReferrerSpam
    {
        $file = tempnam(sys_get_temp_dir(), 'spam');
        file_put_contents($file, "# a comment\nspam.example\n\n");
        $list = ReferrerSpam::fromFile($file);
        unlink($file);

        return $list;
    }

    public function test_referrer_spam_is_a_bot(): void
    {
        $class = (new Classifier(spam: $this->spam()))->classify(self::CHROME, self::BROWSER, null, 'sub.spam.example/x');
        $this->assertSame('bot', $class->class);
        $this->assertSame('referrer spam', $class->botName);
        $this->assertContains('ref:spam', $class->signals);
    }

    public function test_ai_agent_wins_over_referrer_spam(): void
    {
        $class = (new Classifier(spam: $this->spam()))->classify('Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', self::BROWSER, null, 'spam.example/');
        $this->assertSame('ai', $class->class);
        $this->assertContains('ref:spam', $class->signals);
    }

    public function test_no_spam_list_matches_nothing(): void
    {
        foreach ([new Classifier(), new Classifier(spam: ReferrerSpam::fromFile('/nonexistent/referrer-spam.txt')), new Classifier(spam: ReferrerSpam::fromFile(null))] as $classifier) {
            $class = $classifier->classify(self::CHROME, self::BROWSER, null, 'spam.example/');
            $this->assertSame('visitor', $class->class);
            $this->assertNotContains('ref:spam', $class->signals);
        }
        $this->assertFalse($this->spam()->matches('notspam.example/'));
        $this->assertFalse($this->spam()->matches(null));
    }
}
