<?php

declare(strict_types=1);

namespace Preflow\Htmx\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Htmx\HtmxAssets;
use Preflow\View\AssetCollector;
use Preflow\View\NonceGenerator;

final class HtmxAssetsTest extends TestCase
{
    public function test_require_inlines_script_once_with_nonce(): void
    {
        $collector = new AssetCollector(new NonceGenerator());
        $nonce = $collector->getNonce();
        $assets = new HtmxAssets($collector, 'on-demand');

        $assets->require();
        $assets->require();
        $head = $collector->renderHead();

        $this->assertTrue($assets->isRequired());
        $this->assertSame(1, substr_count($head, '<script nonce="' . $nonce . '">'));
        // 'htmx-config' also occurs inside the htmx source, so count the meta tag itself.
        $this->assertSame(1, substr_count($head, '<meta name="htmx-config"'));
        $this->assertStringContainsString('"inlineScriptNonce":"' . $nonce . '"', $head);
        $this->assertStringContainsString('"inlineStyleNonce":"' . $nonce . '"', $head);
        $this->assertStringContainsString('htmx', $head);
        $this->assertStringNotContainsString('unpkg.com', $head);
    }

    public function test_busy_marker_is_added_beside_htmx_request_only_for_calls(): void
    {
        $collector = new AssetCollector(new NonceGenerator());
        $assets = new HtmxAssets($collector, 'on-demand');
        $assets->require();
        $plain = $collector->renderHead();
        $this->assertStringNotContainsString('preflow-busy', $plain, 'a page without a 0.86 call is as in 0.85');
        $this->assertMatchesRegularExpression('/<meta name="htmx-config" content=\'\{"inlineScriptNonce":"[^"]+","inlineStyleNonce":"[^"]+"\}\'>/', $plain, 'htmx keeps its own htmx-request');

        $collector = new AssetCollector(new NonceGenerator());
        $assets = new HtmxAssets($collector, 'on-demand');
        $assets->requireBusyMarker();
        $assets->requireBusyMarker();
        $head = $collector->renderHead();
        $this->assertTrue($assets->isRequired(), 'the marker needs htmx');
        $this->assertStringNotContainsString('preflowBusyMarker', $head, 'not in the head');
        $body = $collector->renderJsBody();
        $this->assertSame(1, substr_count($body, "preflowBusyMarker('" . \Preflow\Core\Http\Hypermedia\DrivesComponentActions::BUSY_CLASS . "')"));
        $this->assertStringContainsString('htmx:beforeSend', $body);
        $this->assertStringContainsString('htmx:afterRequest', $body);
        $this->assertStringContainsString('e.detail.elt', $body);
        $this->assertStringContainsString('window.preflowBusyMarkerOn', $body, 'set up once per page, also when an answer brings it again');
        $this->assertMatchesRegularExpression('/<meta name="htmx-config" content=\'\{"inlineScriptNonce":"[^"]+","inlineStyleNonce":"[^"]+"\}\'>/', $head);
        $this->assertStringContainsString('function preflowBusyMarker(', $body, 'a named function, not an IIFE (inline scripts are joined)');

        $never = new AssetCollector(new NonceGenerator());
        (new HtmxAssets($never, 'never'))->requireBusyMarker();
        $this->assertStringNotContainsString('preflowBusyMarker', $never->renderHead() . $never->renderJsBody());
    }

    public function test_disabler_is_added_once_after_htmx(): void
    {
        $collector = new AssetCollector(new NonceGenerator());
        $assets = new HtmxAssets($collector, 'on-demand');
        $assets->requireDisabler();
        $assets->requireDisabler();
        $this->assertTrue($assets->isRequired(), 'the disabler needs htmx');
        $this->assertStringNotContainsString('preflowDisabler', $collector->renderHead(), 'not in the head');
        $body = $collector->renderJsBody();
        $this->assertSame(1, substr_count($body, "preflowDisabler('data-preflow-disable');"));
        $this->assertStringContainsString('function preflowDisabler(', $body, 'a named function, not an IIFE (inline scripts are joined)');
        $this->assertStringContainsString('window.preflowDisablerOn', $body, 'set up once per page');
        $this->assertMatchesRegularExpression('#<script nonce="[^"]+">(?:(?!</script>).)*preflowDisabler#s', $body, 'under the page nonce like the busy marker');

        // Submit controls: a button whose type is submit (none, empty, invalid or submit), input submit or image; a form's own list (form="…" too).
        $this->assertStringContainsString("(c.tagName === 'BUTTON' && c.type === 'submit') || (c.tagName === 'INPUT' && (c.type === 'submit' || c.type === 'image'))", $body);
        $this->assertStringContainsString("el.tagName === 'FORM' ? Array.prototype.slice.call(el.elements)", $body);
        $this->assertStringContainsString("document.querySelectorAll('input[type=image]')", $body, 'image buttons are not in form.elements');
        // A region's fields.
        $this->assertStringContainsString("how.indexOf('fields ') === 0", $body);
        $this->assertStringContainsString("region.querySelectorAll('input, select, textarea, button')", $body);
        // Disabled when triggered (htmx:confirm comes before the hx-sync queue), released when sent and done or never sent.
        foreach (['htmx:confirm', 'queueMicrotask', 'htmx:beforeSend', 'htmx:targetError', 'e.defaultPrevented', 'x.readyState >= 1 && x.readyState <= 3', 'el.isConnected !== false'] as $piece) {
            $this->assertStringContainsString($piece, $body);
        }
        $this->assertStringContainsString("xhr.addEventListener('readystatechange', function () { if (xhr.readyState === 4) { end(); } });", $body, 'released when the XHR is done: before htmx starts the next queued request, also when the answer replaced the element');
        $this->assertStringContainsString("xhr.addEventListener('loadend', end);", $body, 'a fallback, once only');
        $this->assertStringContainsString('c.preflowHolds', $body, 'holds counted per control');
        $this->assertStringNotContainsString('htmx:afterRequest', $body, "afterRequest doesn't reach a replaced element");
        $this->assertStringContainsString("var early = m.how === 'submits';", $body, "only submit controls are disabled while a request waits (a disabled field sends no value)");
        $this->assertStringContainsString('if (c.disabled) { return; }', $body, 'a control disabled already is not taken over');

        $never = new AssetCollector(new NonceGenerator());
        (new HtmxAssets($never, 'never'))->requireDisabler();
        $this->assertStringNotContainsString('preflowDisabler', $never->renderHead() . $never->renderJsBody());
    }

    public function test_body_token_scope_is_added_once_after_htmx(): void
    {
        $collector = new AssetCollector(new NonceGenerator());
        $assets = new HtmxAssets($collector, 'on-demand');
        $assets->requireBodyTokenScope();
        $assets->requireBodyTokenScope();
        $this->assertTrue($assets->isRequired(), 'it needs htmx');
        $this->assertStringNotContainsString('preflowBodyToken', $collector->renderHead(), 'not in the head');
        $body = $collector->renderJsBody();
        $this->assertSame(1, substr_count($body, "preflowBodyToken('" . \Preflow\Core\Http\Hypermedia\ActionCall::TOKEN_FIELD . "');"));
        $this->assertStringContainsString('function preflowBodyToken(', $body, 'a named function, not an IIFE (inline scripts are joined)');
        $this->assertStringContainsString('window.preflowBodyTokenOn', $body, 'set up once per page');
        $this->assertMatchesRegularExpression('#<script nonce="[^"]+">(?:(?!</script>).)*preflowBodyToken#s', $body, 'under the page nonce like the busy marker');
        // htmx 2's htmx:configRequest: detail.elt sent the request, detail.parameters (a proxy over the
        // FormData htmx sends; delete removes a field) is read again after the event.
        $this->assertStringContainsString("document.addEventListener('htmx:configRequest'", $body);
        $this->assertStringContainsString('d.parameters[field] === undefined', $body, 'nothing to do without the field');
        $this->assertStringContainsString("el.getAttribute('hx-vals') || el.getAttribute('data-hx-vals')", $body, 'hx-vals as htmx reads it, data- second');
        $this->assertStringContainsString('Object.prototype.hasOwnProperty.call(vals, field)', $body);
        $this->assertStringContainsString('if (holds(el)) { return; }', $body, "the element's own token stays");
        $this->assertStringContainsString('for (var p = el && el.parentElement; p; p = p.parentElement)', $body, 'the nearest ancestor holding the field: the value htmx merged');
        $this->assertStringContainsString('if (String(d.parameters[field]) === String(from[field])) { delete d.parameters[field]; }', $body, "only the inherited value is dropped");

        $never = new AssetCollector(new NonceGenerator());
        (new HtmxAssets($never, 'never'))->requireBodyTokenScope();
        $this->assertStringNotContainsString('preflowBodyToken', $never->renderHead() . $never->renderJsBody());
    }

    /**
     * The morph script (0.105): idiomorph's htmx extension, vendored unchanged, inside a named
     * function that sets it up once per page, under the page nonce, after htmx. Only on pages
     * (and answers) with a morph call.
     */
    public function test_morph_script_only_on_pages_that_morph(): void
    {
        $plain = new AssetCollector(new NonceGenerator());
        $driver = new \Preflow\Htmx\HtmxDriver(new \Preflow\Htmx\ResponseHeaders());
        $driver->useAssets(new HtmxAssets($plain, 'on-demand'));
        $call = static fn (array $options): array => $driver->callAttributes(new \Preflow\Core\Http\Hypermedia\ActionCall('post', '/a?token=t', 'Box-1', 'Box-1', \Preflow\Core\Http\Hypermedia\ActionOptions::from($options, true)));
        $call([]);
        $call(['target' => 'rows', 'swap' => 'inner']);
        $this->assertStringNotContainsString('Idiomorph', $plain->renderHead() . $plain->renderJsBody(), 'no morph call, no morph script');

        $collector = new AssetCollector(new NonceGenerator());
        $assets = new HtmxAssets($collector, 'on-demand');
        $assets->requireMorph();
        $assets->requireMorph();
        $this->assertTrue($assets->isRequired(), 'it needs htmx');
        $head = $collector->renderHead();
        $this->assertStringNotContainsString('Idiomorph', $head, 'not in the head: an answer carries it too');
        $body = $collector->renderJsBody();
        $vendored = (string) file_get_contents(__DIR__ . '/../assets/idiomorph-ext.min.js');
        $this->assertSame(1, substr_count($body, str_replace('</', '<\\/', $vendored)), "the vendored extension once, unchanged but for '</' written '<\\/'");
        $this->assertSame(1, substr_count($body, "\npreflowMorph('" . \Preflow\Htmx\ComponentEndpoint::PAGE_ASSETS_HEADER . "', '" . HtmxAssets::MORPH_KEY . "', '" . \Preflow\Core\Http\ComponentPath::SEGMENT . "');"), 'called once, on its own line, with the header that tells component calls the page has it');
        $this->assertStringContainsString('function preflowMorph(header, key, segment) {', $body, 'a named function, not an IIFE (inline scripts are joined)');
        $this->assertStringContainsString('window.preflowMorphOn', $body, 'set up once per page: an answer with it again defines nothing twice');
        $this->assertMatchesRegularExpression('#<script nonce="' . preg_quote($collector->getNonce(), '#') . '">(?:(?!</script>).)*htmx\.defineExtension\("morph"#s', $body, 'under the page nonce');
        $this->assertStringNotContainsString('</script', $vendored, 'nothing in it ends the inline script');

        // No closing-tag text inside the script: an answer has no </body> of its own, and whatever
        // inserts before the last </body> (the debug toolbar, AssetCollector::injectInto()) would
        // otherwise write into the extension's "</template></body>" string and break the script.
        $script = (string) preg_replace('#^<script[^>]*>|</script>\s*$#', '', $body);
        $this->assertStringNotContainsString('</', $script);
        $this->assertStringContainsString('</body>', $vendored, 'the vendored file has one (in a string literal)');

        $never = new AssetCollector(new NonceGenerator());
        (new HtmxAssets($never, 'never'))->requireMorph();
        $this->assertStringNotContainsString('Idiomorph', $never->renderHead() . $never->renderJsBody());
    }

    /** The vendored file is the one the VERSION file names, with its licence and source. */
    public function test_the_vendored_morph_extension_is_recorded(): void
    {
        $version = (string) file_get_contents(__DIR__ . '/../assets/VERSION');
        $this->assertStringContainsString('idiomorph 0.8.0 (dist/idiomorph-ext.min.js from the npm package, 0BSD)', $version);
        $this->assertFileExists(__DIR__ . '/../assets/idiomorph-ext.min.js');
        $this->assertStringContainsString('htmx.defineExtension("morph"', (string) file_get_contents(__DIR__ . '/../assets/idiomorph-ext.min.js'));
    }

    /** $render in a render frame of its own, as every page render runs (0.81). */
    private static function frame(\Closure $render): mixed
    {
        $site = new \Preflow\Core\Context\Site('https://example.com', ['en'], 'en');

        return \Preflow\Core\Context\Contexts::run(\Preflow\Core\Context\RenderContext::internal(\Preflow\Core\Context\Purpose::Rebuild, $site, new \Preflow\Core\Context\SystemClock(), '/'), $render);
    }

    public function test_each_render_from_the_registered_assets_gets_htmx_again(): void
    {
        // Pages rendered one after another in one process (verify's second render, rebuilds)
        // each have a frame of their own, starting from what boot registered.
        $collector = new AssetCollector(new NonceGenerator());
        $assets = new HtmxAssets($collector, 'on-demand');

        foreach ([1, 2] as $render) {
            $head = self::frame(function () use ($assets, $collector): string {
                $assets->require();
                $assets->require();

                return $collector->renderHead();
            });
            $this->assertSame(1, substr_count($head, '<meta name="htmx-config"'), "render {$render}");
            $this->assertStringContainsString('var htmx=', $head, "render {$render}");
        }
    }

    public function test_the_script_is_read_once_per_process(): void
    {
        $script = sys_get_temp_dir() . '/htmx_once_' . bin2hex(random_bytes(4)) . '.js';
        file_put_contents($script, 'var htmx="first read";');
        try {
            $collector = new AssetCollector(new NonceGenerator());
            $assets = new HtmxAssets($collector, 'on-demand', $script);
            self::frame(fn () => $assets->require());
            file_put_contents($script, 'var htmx="read again";');

            $head = self::frame(function () use ($collector, $script): string {
                (new HtmxAssets($collector, 'on-demand', $script))->require();

                return $collector->renderHead();
            });
            $this->assertStringContainsString('first read', $head, 'added to every render, read once');
        } finally {
            @unlink($script);
        }
    }

    public function test_swapped_scripts_are_only_trusted_with_the_fragment_nonce(): void
    {
        $collector = new AssetCollector(new NonceGenerator());
        (new HtmxAssets($collector, 'always'))->require();
        $head = $collector->renderHead();

        // Guard registered before htmx re-stamps swapped <script>/<style> with the page nonce.
        $this->assertStringContainsString('htmx:beforeSwap', $head);
        $this->assertStringContainsString('HX-Nonce', $head);
    }

    public function test_surviving_swapped_styles_get_the_page_nonce(): void
    {
        $collector = new AssetCollector(new NonceGenerator());
        (new HtmxAssets($collector, 'always'))->require();
        $head = $collector->renderHead();

        // htmx re-stamps swapped scripts itself, but not styles: the guard does it for
        // the tags that carried the response's nonce.
        $this->assertStringContainsString('htmx.config.inlineStyleNonce', $head);
    }

    public function test_never_mode_adds_nothing(): void
    {
        $collector = new AssetCollector(new NonceGenerator());
        $assets = new HtmxAssets($collector, 'never');

        $assets->require();

        $this->assertFalse($assets->isRequired());
        $this->assertSame('', $collector->renderHead());
    }

    public function test_invalid_mode_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('config/htmx.php');
        new HtmxAssets(new AssetCollector(new NonceGenerator()), 'sometimes');
    }
}
