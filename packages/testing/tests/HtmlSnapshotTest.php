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

    public function test_line_endings_do_not_matter(): void
    {
        $this->assertSame(
            HtmlSnapshot::normalize("<p>\na\n</p>\n"),
            HtmlSnapshot::normalize("<p>\r\na\r</p>\r\n\r\n"),
        );
        $this->assertSame("<p>\na\n</p>\n", HtmlSnapshot::normalize("<p>\r\na\r\n</p>"));
    }
}
