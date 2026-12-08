<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Testing\HtmlSnapshot;

final class HtmlSnapshotTest extends TestCase
{
    public function test_csrf_token_component_token_state_nonce_and_asset_hash_are_replaced(): void
    {
        $html = <<<'HTML'
            <meta name="csrf-token" content="csrf-meta-value">
            <form><input type="hidden" name="_csrf_token" value="csrf-input-value"></form>
            <div hx-vals='{"_component_token":"abc"}' hx-post="/--component/action?token=abc"></div>
            <div hx-vals="{&quot;_component_token&quot;:&quot;abc&quot;}"></div>
            <input type="hidden" name="_state[Tally-1a2b3c4d]" value="xyz">
            <script nonce="n0nce"></script>
            <link href="/assets/app.css?v=0123456789ab">
            HTML;

        $out = HtmlSnapshot::normalize($html);

        $this->assertStringContainsString('<meta name="csrf-token" content="{{csrf}}">', $out);
        $this->assertStringContainsString('name="_csrf_token" value="{{csrf}}"', $out);
        $this->assertStringContainsString('hx-vals=\'{"_component_token":"{{token}}"}\' hx-post="/--component/action?token={{token}}"', $out);
        $this->assertStringContainsString('hx-vals="{&quot;_component_token&quot;:&quot;{{token}}&quot;}"', $out);
        $this->assertStringContainsString('name="_state[Tally-1a2b3c4d]" value="{{state}}"', $out);
        $this->assertStringContainsString('nonce="{{nonce}}"', $out);
        $this->assertStringContainsString('/assets/app.css?v={{hash}}', $out);
        foreach (['csrf-meta-value', 'csrf-input-value', 'abc', 'xyz', 'n0nce', '0123456789ab'] as $value) {
            $this->assertStringNotContainsString($value, $out);
        }
    }

    public function test_the_nonce_in_the_htmx_config_json_is_replaced(): void
    {
        $out = HtmlSnapshot::normalize(<<<'HTML'
            <meta name="htmx-config" content='{"inlineScriptNonce":"Ab+c/d==","inlineStyleNonce":"Ab+c/d=="}'>
            <meta name="htmx-config" content="{&quot;inlineScriptNonce&quot;:&quot;Ab+c/d==&quot;}">
            HTML);

        $this->assertStringContainsString('{"inlineScriptNonce":"{{nonce}}","inlineStyleNonce":"{{nonce}}"}', $out);
        $this->assertStringContainsString('{&quot;inlineScriptNonce&quot;:&quot;{{nonce}}&quot;}', $out);
        $this->assertStringNotContainsString('Ab+c/d', $out);
    }

    public function test_site_replacements_apply_after_the_built_ins(): void
    {
        $out = HtmlSnapshot::normalize(
            '<p data-id="42" nonce="x">hi</p>',
            ['/data-id="\d+"/' => 'data-id="{{id}}"', '/\{\{nonce\}\}/' => '[N]'],
        );

        $this->assertSame("<p data-id=\"{{id}}\" nonce=\"[N]\">hi</p>\n", $out);
    }

    public function test_an_invalid_site_pattern_names_the_pattern(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('/unclosed(/');

        HtmlSnapshot::normalize('<p></p>', ['/unclosed(/' => 'x']);
    }

    public function test_a_pattern_that_hits_a_pcre_limit_says_so_and_suggests_a_smaller_part(): void
    {
        $backtrack = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '50');
        try {
            HtmlSnapshot::normalize(str_repeat('a', 200) . 'c', ['/(a+)+$/' => 'x']);
            $this->fail('expected a PCRE limit failure');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('/(a+)+$/', $e->getMessage());
            $this->assertStringContainsString('PCRE limit', $e->getMessage());
            $this->assertStringContainsString('smaller part of the page', $e->getMessage());
            $this->assertStringNotContainsString('not a valid regular expression', $e->getMessage());
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrack);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    /** The CSRF token a component call sends in hx-headers (0.104): `{{csrf}}`; other headers stay. */
    public function test_the_csrf_header_of_a_component_call_is_replaced(): void
    {
        $out = HtmlSnapshot::normalize('<button hx-post="/--component/action" hx-headers="{&quot;X-Tenant&quot;:&quot;acme&quot;,&quot;X-CSRF-Token&quot;:&quot;v1.20795.abc-_DEF&quot;}">+</button>'
            . "<div hx-headers='{\"X-CSRF-Token\":\"0123abcd\"}'></div>");

        $this->assertSame('<button hx-post="/--component/action" hx-headers="{&quot;X-Tenant&quot;:&quot;acme&quot;,&quot;X-CSRF-Token&quot;:&quot;{{csrf}}&quot;}">+</button>'
            . "<div hx-headers='{\"X-CSRF-Token\":\"{{csrf}}\"}'></div>\n", $out);
    }

    public function test_the_csrf_meta_with_content_before_name_is_replaced(): void
    {
        $out = HtmlSnapshot::normalize('<meta content="secret" name="csrf-token">');

        $this->assertSame("<meta content=\"{{csrf}}\" name=\"csrf-token\">\n", $out);
    }

    public function test_a_token_after_an_escaped_ampersand_in_a_url_is_replaced(): void
    {
        $out = HtmlSnapshot::normalize('<a href="/--component/go?a=1&amp;token=abc123&amp;b=2">x</a>');

        $this->assertSame("<a href=\"/--component/go?a=1&amp;token={{token}}&amp;b=2\">x</a>\n", $out);
    }

    public function test_the_asset_hash_is_replaced_only_when_it_is_8_to_64_lowercase_hex_characters(): void
    {
        $long = str_repeat('a', 64);
        $out = HtmlSnapshot::normalize(implode("\n", [
            '/a.css?v=0123abcd',            // 8: replaced
            '/b.css?v=' . $long,            // 64: replaced
            '/c.css?v=0123abc',             // 7: kept
            '/d.css?v=' . $long . 'a',      // 65: kept
            '/e.css?v=0123ABCD',            // uppercase: kept
            '/f.css?v=0123abcdg',           // hex followed by a non-hex letter: kept
        ]));

        $this->assertSame(implode("\n", [
            '/a.css?v={{hash}}',
            '/b.css?v={{hash}}',
            '/c.css?v=0123abc',
            '/d.css?v=' . $long . 'a',
            '/e.css?v=0123ABCD',
            '/f.css?v=0123abcdg',
        ]) . "\n", $out);
    }

    public function test_a_site_replacement_can_target_a_placeholder(): void
    {
        $out = HtmlSnapshot::normalize(
            '<meta name="csrf-token" content="abc"><link href="/a.css?v=0123abcd">',
            ['/\{\{csrf\}\}/' => '[CSRF]', '/\{\{hash\}\}/' => '[HASH]'],
        );

        $this->assertSame("<meta name=\"csrf-token\" content=\"[CSRF]\"><link href=\"/a.css?v=[HASH]\">\n", $out);
    }

    public function test_single_quoted_attributes_are_replaced_too(): void
    {
        $out = HtmlSnapshot::normalize(<<<'HTML'
            <input type='hidden' name='_csrf_token' value='csrf-secret'>
            <meta name='csrf-token' content='meta-secret'>
            <input name='_component_token' value='tok-secret'>
            <input name='_state[Tally-1a2b]' value='state-secret'>
            <script nonce='n0nce'></script>
            <input name="_csrf_token" value="it's-secret">
            HTML);

        $this->assertStringContainsString("name='_csrf_token' value='{{csrf}}'", $out);
        $this->assertStringContainsString("<meta name='csrf-token' content='{{csrf}}'>", $out);
        $this->assertStringContainsString("name='_component_token' value='{{token}}'", $out);
        $this->assertStringContainsString("name='_state[Tally-1a2b]' value='{{state}}'", $out);
        $this->assertStringContainsString("nonce='{{nonce}}'", $out);
        $this->assertStringContainsString('name="_csrf_token" value="{{csrf}}"', $out);
        foreach (['csrf-secret', 'meta-secret', 'tok-secret', 'state-secret', 'n0nce', 's-secret'] as $value) {
            $this->assertStringNotContainsString($value, $out);
        }
    }

    public function test_line_endings_do_not_matter(): void
    {
        $this->assertSame(
            HtmlSnapshot::normalize("<p>\na\n</p>\n"),
            HtmlSnapshot::normalize("<p>\r\na\r</p>\r\n\r\n"),
        );
        $this->assertSame("<p>\na\n</p>\n", HtmlSnapshot::normalize("<p>\r\na\r\n</p>"));
    }
}
