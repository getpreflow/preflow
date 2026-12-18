<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Sources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Sources\SourceGroups;
use Preflow\Analytics\Sources\Sources;

final class SourcesTest extends TestCase
{
    public function test_utm_source_wins_over_ref_and_referrer(): void
    {
        $this->assertSame('Newsletter', (new Sources())->of('ref=news&utm_source=Newsletter', 'www.google.ch/', false)['source']);
    }

    public function test_ref_wins_over_referrer(): void
    {
        $this->assertSame('hn', (new Sources())->of('ref=hn', 'news.ycombinator.com/item', false)['source']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function hosts(): iterable
    {
        yield 'google ch' => ['www.google.ch/', 'Google'];
        yield 'google co.uk' => ['google.co.uk/search', 'Google'];
        yield 't.co' => ['t.co/abc', 'X'];
        yield 'facebook link host' => ['l.facebook.com/', 'Facebook'];
        yield 'own host' => ['mastodon.social/@x', 'mastodon.social'];
        yield 'lowercased, no www' => ['www.Example.org/post', 'example.org'];
    }

    #[DataProvider('hosts')]
    public function test_referrer_host_is_grouped(string $referrer, string $expected): void
    {
        $this->assertSame($expected, (new Sources())->of('', $referrer, false)['source']);
    }

    public function test_no_referrer_or_same_site_is_direct(): void
    {
        $this->assertSame('(direct)', (new Sources())->of('', null, null)['source']);
        $this->assertSame('(direct)', (new Sources())->of('', 'www.google.ch/', true)['source']);
    }

    public function test_utm_values_are_parsed_trimmed_and_cut(): void
    {
        $got = (new Sources())->of('utm_campaign=%20winter%20&utm_medium=email&utm_term=', null, null);
        $this->assertSame('winter', $got['utm_campaign']);
        $this->assertSame('email', $got['utm_medium']);
        $this->assertNull($got['utm_term']);
        $this->assertNull($got['utm_content']);
        $this->assertSame('(direct)', $got['source']);

        $long = (new Sources())->of('utm_campaign=' . str_repeat('a', 300), null, null);
        $this->assertSame(128, strlen((string) $long['utm_campaign']));
    }

    public function test_empty_utm_source_falls_through_and_arrays_are_ignored(): void
    {
        $this->assertSame('hn', (new Sources())->of('utm_source=%20&ref=hn', null, null)['source']);
        $this->assertSame('(direct)', (new Sources())->of('utm_source[]=x', null, null)['source']);
    }

    public function test_site_groups_are_merged_over_defaults(): void
    {
        $sources = new Sources(new SourceGroups(['news.example' => 'Example News', 'www.bing.com' => 'MS Search']));
        $this->assertSame('Example News', $sources->of('', 'news.example/a', false)['source']);
        $this->assertSame('MS Search', $sources->of('', 'bing.com/', false)['source']);
        $this->assertSame('Google', $sources->of('', 'google.de/', false)['source']);
    }
}
