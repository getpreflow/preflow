<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Http\Scopes;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Http\Scopes\ScopePattern;

final class ScopePatternTest extends TestCase
{
    public function test_a_placeholder_matches_one_segment_and_the_prefix_is_what_matched(): void
    {
        $pattern = ScopePattern::parse('/t/{tenant}');

        foreach (['/t/acme', '/t/acme/', '/t/acme/board', '/t/acme/--component/action'] as $path) {
            $match = $pattern->match($path);
            $this->assertNotNull($match, $path);
            $this->assertSame('/t/acme', $match->prefix, $path);
            $this->assertSame(['tenant' => 'acme'], $match->parameters, $path);
            $this->assertSame([], $match->middleware, 'the pattern alone carries no middleware');
        }
    }

    public function test_paths_outside_the_pattern_do_not_match(): void
    {
        $pattern = ScopePattern::parse('/t/{tenant}');

        foreach (['/', '', '/t', '/t/', '/tenants', '/tenants/acme', '/x/t/acme', '/T/acme'] as $path) {
            $this->assertNull($pattern->match($path), $path);
        }
    }

    public function test_literal_segments_match_whole_segments(): void
    {
        $pattern = ScopePattern::parse('/w/{a}/p/{b}');

        $match = $pattern->match('/w/one/p/two/board');
        $this->assertNotNull($match);
        $this->assertSame('/w/one/p/two', $match->prefix);
        $this->assertSame(['a' => 'one', 'b' => 'two'], $match->parameters);

        $this->assertNull($pattern->match('/w/one/px/two'));
        $this->assertNull($pattern->match('/w/one/p'));
        $this->assertSame('/admin', ScopePattern::parse('/admin')->match('/admin/x')?->prefix);
        $this->assertNull(ScopePattern::parse('/admin')->match('/administration'));
    }

    public function test_a_placeholder_never_takes_the_component_segment(): void
    {
        // Else '/{workspace}' would swallow every plain component call ('/--component/action').
        $this->assertNull(ScopePattern::parse('/{workspace}')->match('/--component/action'));
        $this->assertSame(['workspace' => 'acme'], ScopePattern::parse('/{workspace}')->match('/acme/--component/action')?->parameters);
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'no leading slash' => ['t/{tenant}'];
        yield 'empty' => [''];
        yield 'root only' => ['/'];
        yield 'trailing slash' => ['/t/{tenant}/'];
        yield 'empty segment' => ['/t//{tenant}'];
        yield 'placeholder inside a segment' => ['/t-{tenant}'];
        yield 'placeholder with suffix' => ['/t/{tenant}x'];
        yield 'unclosed placeholder' => ['/t/{tenant'];
        yield 'stray brace' => ['/t/tenant}'];
        yield 'duplicate placeholder' => ['/t/{id}/p/{id}'];
        yield 'uppercase name' => ['/t/{Tenant}'];
        yield 'name starting with a digit' => ['/t/{1tenant}'];
        yield 'name with a dash' => ['/t/{the-tenant}'];
        yield 'empty name' => ['/t/{}'];
        yield 'the reserved component segment' => ['/t/--component'];
    }

    #[DataProvider('invalid')]
    public function test_an_invalid_pattern_is_refused_naming_it(string $pattern): void
    {
        try {
            ScopePattern::parse($pattern);
            $this->fail("'{$pattern}' was accepted");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("'{$pattern}'", $e->getMessage());
        }
    }
}
