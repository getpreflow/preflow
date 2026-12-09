<?php

declare(strict_types=1);

namespace Preflow\Htmx\Tests;

use PHPUnit\Framework\TestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestInterface;
use Preflow\Htmx\ComponentEndpoint;
use Preflow\Htmx\HtmxDriver;
use Preflow\Htmx\HtmlAttributes;
use Preflow\Htmx\ResponseHeaders;
use Preflow\Htmx\SwapStrategy;
use Preflow\Core\Http\Hypermedia\ActionCall;
use Preflow\Core\Http\Hypermedia\ActionOptions;

final class HtmxDriverTest extends TestCase
{
    private ResponseHeaders $headers;
    private HtmxDriver $driver;

    protected function setUp(): void
    {
        $this->headers = new ResponseHeaders();
        $this->driver = new HtmxDriver($this->headers);
    }

    private function createRequest(array $headers = []): ServerRequestInterface
    {
        $request = (new Psr17Factory())->createServerRequest('GET', '/');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $request;
    }

    public function test_action_attrs_generates_hx_post(): void
    {
        $attrs = $this->driver->actionAttrs('post', '/action', 'comp-123', SwapStrategy::OuterHTML);

        $result = (string) $attrs;
        $this->assertStringContainsString('hx-post="/action"', $result);
        $this->assertStringContainsString('hx-target="#comp-123"', $result);
        $this->assertStringContainsString('hx-swap="outerHTML"', $result);
    }

    public function test_action_attrs_generates_hx_get(): void
    {
        $attrs = $this->driver->actionAttrs('get', '/data', 'target-1', SwapStrategy::InnerHTML);

        $result = (string) $attrs;
        $this->assertStringContainsString('hx-get="/data"', $result);
        $this->assertStringContainsString('hx-swap="innerHTML"', $result);
    }

    public function test_action_attrs_with_extra(): void
    {
        $attrs = $this->driver->actionAttrs('post', '/act', 'c-1', SwapStrategy::OuterHTML, [
            'hx-confirm' => 'Are you sure?',
        ]);

        $result = (string) $attrs;
        $this->assertStringContainsString('hx-confirm="Are you sure?"', $result);
    }

    public function test_listen_attrs_generates_trigger(): void
    {
        $attrs = $this->driver->listenAttrs('cartUpdated', '/refresh', 'cart-1');

        $result = (string) $attrs;
        $this->assertStringContainsString('hx-trigger="cartUpdated from:body"', $result);
        $this->assertStringContainsString('hx-get="/refresh"', $result);
        $this->assertStringContainsString('hx-target="#cart-1"', $result);
    }

    public function test_trigger_event_sets_header(): void
    {
        $this->driver->triggerEvent('itemAdded');

        $this->assertSame('itemAdded', $this->headers->get('HX-Trigger'));
    }

    public function test_redirect_sets_header(): void
    {
        $this->driver->redirect('/dashboard');

        $this->assertSame('/dashboard', $this->headers->get('HX-Redirect'));
    }

    public function test_push_url_sets_header(): void
    {
        $this->driver->pushUrl('/new-page');

        $this->assertSame('/new-page', $this->headers->get('HX-Push-Url'));
    }

    public function test_is_fragment_request_true(): void
    {
        $request = $this->createRequest(['HX-Request' => 'true']);

        $this->assertTrue($this->driver->isFragmentRequest($request));
    }

    public function test_is_fragment_request_false(): void
    {
        $request = $this->createRequest();

        $this->assertFalse($this->driver->isFragmentRequest($request));
    }

    public function test_asset_tag_is_empty_because_htmx_is_self_hosted(): void
    {
        // htmx is inlined by HtmxAssets; the driver no longer emits an external <script src>.
        $this->assertSame('', $this->driver->assetTag());
    }

    public function test_fragment_target_is_hx_target(): void
    {
        $this->assertSame('cart', $this->driver->fragmentTarget($this->createRequest(['HX-Target' => 'cart'])));
        $this->assertNull($this->driver->fragmentTarget($this->createRequest(['HX-Request' => 'true'])));
    }

    public function test_apply_effects_sends_the_recorded_headers(): void
    {
        $this->driver->triggerEvent('saved');
        $this->driver->pushUrl('/items/2');

        $response = $this->driver->applyEffects(new \Nyholm\Psr7\Response(200));

        $this->assertSame('saved', $response->getHeaderLine('HX-Trigger'));
        $this->assertSame('/items/2', $response->getHeaderLine('HX-Push-Url'));
        $this->assertFalse($response->hasHeader('HX-Nonce'), 'no nonce without the htmx assets');
    }

    public function test_disable_requires_the_disabler(): void
    {
        $collector = new \Preflow\View\AssetCollector(new \Preflow\View\NonceGenerator());
        $this->driver->useAssets(new \Preflow\Htmx\HtmxAssets($collector, 'on-demand'));
        $this->call([]);
        $this->assertStringNotContainsString('preflowDisabler', $collector->renderJsBody(), 'only for calls with disable');

        foreach (['self', 'results'] as $disable) {
            $collector = new \Preflow\View\AssetCollector(new \Preflow\View\NonceGenerator());
            $this->driver->useAssets(new \Preflow\Htmx\HtmxAssets($collector, 'on-demand'));
            $this->call(['disable' => $disable]);
            $this->assertStringContainsString("preflowDisabler('data-preflow-disable');", $collector->renderJsBody(), "disable: {$disable}");
        }
    }

    public function test_apply_effects_announces_the_page_nonce(): void
    {
        $collector = new \Preflow\View\AssetCollector(new \Preflow\View\NonceGenerator());
        $this->driver->useAssets(new \Preflow\Htmx\HtmxAssets($collector, 'never'));

        $response = $this->driver->applyEffects(new \Nyholm\Psr7\Response(200));

        $this->assertSame($collector->getNonce(), $response->getHeaderLine('HX-Nonce'));
    }

    /** A preview token handed on in the page: hx-headers on <body>, every htmx request from the page sends it. */
    public function test_carry_headers_puts_hx_headers_on_the_body(): void
    {
        $driver = new HtmxDriver(new ResponseHeaders());
        $headers = ['X-Preflow-Preview' => 'v1.a"b\'c<d>&e'];
        $decode = static fn (string $html): array => preg_match('#<body[^>]* hx-headers="([^"]*)"#', $html, $m) === 1 ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : [];

        $plain = $driver->carryHeaders('<html><body class="page"><p>x</p></body></html>', $headers);
        $this->assertSame($headers, $decode($plain), 'escaped for the attribute, read back exactly');
        $this->assertStringContainsString('<body class="page" hx-headers="', $plain);
        $this->assertStringEndsWith('><p>x</p></body></html>', $plain, 'nothing else changes');

        $own = $driver->carryHeaders("<body hx-headers='{\"X-Own\":\"1\"}'>", $headers);
        $this->assertSame($headers + ['X-Own' => '1'], $decode($own), 'the page\'s own headers stay');

        $this->assertSame('<p>fragment</p>', $driver->carryHeaders('<p>fragment</p>', $headers), 'no body, no change');
        $this->assertSame('<body hx-headers="js:x()" hx-history="false">', $driver->carryHeaders('<body hx-headers="js:x()">', $headers), 'a script value is left alone (out of history still)');
        $this->assertSame('<body hx-headers={} hx-history="false">', $driver->carryHeaders('<body hx-headers={}>', $headers), 'an unquoted one too: never a second hx-headers');

        // The real <body>: not one in a comment or a script string; a quoted ">" in its attributes is fine.
        $page = '<head><!-- <body class="old"> --><script>var t = "<body>";</script></head><body data-x="a>b"><p>x</p></body>';
        $carried = $driver->carryHeaders($page, $headers);
        $this->assertStringContainsString('<!-- <body class="old"> --><script>var t = "<body>";</script></head><body data-x="a>b" hx-headers="', $carried);
        $this->assertSame(1, preg_match('# hx-headers="([^"]*)"#', $carried, $m));
        $this->assertSame($headers, json_decode(html_entity_decode($m[1], ENT_QUOTES), true));
    }

    /** Task 22 I1: a page that carries the token is kept out of htmx's history cache; the page's own hx-history is replaced. */
    public function test_carry_headers_keeps_the_page_out_of_history(): void
    {
        $driver = new HtmxDriver(new ResponseHeaders());

        $carried = $driver->carryHeaders('<body hx-history="true" class="p"><p>x</p></body>', ['X-Preflow-Preview' => 't']);

        $this->assertStringContainsString(' hx-history="false"', $carried);
        $this->assertStringNotContainsString('hx-history="true"', $carried);
        $this->assertSame(1, substr_count($carried, 'hx-history'));
        $this->assertStringContainsString('class="p"', $carried);
    }

    /**
     * Task 22 re-check: the page stays out of htmx's history also where the headers can't be added:
     * a body whose own hx-headers is a js: value or unquoted (no token there), and a whole document
     * without a <body> tag (one is added, with the headers). A fragment is left alone.
     */
    public function test_carry_headers_keeps_history_off_where_it_cannot_carry_the_headers(): void
    {
        $driver = new HtmxDriver(new ResponseHeaders());
        $headers = ['X-Preflow-Preview' => 'the-token'];

        foreach (['<body hx-headers="js:{a: 1}" hx-history="true">', '<body hx-headers={a}>'] as $body) {
            $carried = $driver->carryHeaders($body . '<p>x</p></body>', $headers);
            $this->assertStringContainsString(' hx-history="false">', $carried, $body);
            $this->assertStringNotContainsString('the-token', $carried, 'the token is left out: ' . $body);
            $this->assertSame(1, substr_count($carried, 'hx-history'));
        }

        $document = $driver->carryHeaders('<!DOCTYPE html><html><head><title>T</title></head><p>x</p></html>', $headers);
        $this->assertStringContainsString('</head><body hx-headers="', $document);
        $this->assertStringContainsString(' hx-history="false"><p>x</p>', $document);
        $this->assertStringContainsString('the-token', $document);
        $this->assertSame('<p>fragment</p>', $driver->carryHeaders('<p>fragment</p>', $headers));
    }

    /** @param array<string, mixed> $options */
    private function call(array $options, array $values = [], string $targetId = 'Box-1', ?HtmxDriver $driver = null, string $componentId = 'Box-1'): array
    {
        return ($driver ?? $this->driver)->callAttributes(new ActionCall('post', '/--component/action?token=t', $componentId, $targetId, ActionOptions::from($options, true), $values));
    }

    public function test_a_call_names_the_state_carrier_only_when_the_component_carries_state(): void
    {
        $stateless = static fn (array $options): array => (new HtmxDriver(new ResponseHeaders()))->callAttributes(
            new ActionCall('post', '/--component/action?token=t', 'Box-1', 'Box-1', ActionOptions::from($options, true), carriesState: false),
        );
        $this->assertSame('unset', $stateless([])['hx-include'], 'no carrier on the page: nothing to include, and no ancestor\'s hx-include either');
        $this->assertStringContainsString('hx-include', $stateless([])['hx-disinherit']);
        $this->assertSame('#Box-1-filters, #Box-1 [name="filters"]', $stateless(['include' => 'filters'])['hx-include'], 'the regions and fields named still go');
        $this->assertSame('#preflow-state--Box-1', $this->call([])['hx-include'], 'with state (the default): the carrier first');

        $listen = (new HtmxDriver(new ResponseHeaders()))->listenAttributes(
            new ActionCall('post', '/--component/render?token=t', 'Box-1', 'Box-1', ActionOptions::from([], true), carriesState: false),
            'saved',
        );
        $this->assertSame('unset', $listen['hx-include']);
    }

    public function test_neutral_options_translate_to_htmx(): void
    {
        $default = $this->call([]);
        $this->assertSame([
            'hx-post' => '/--component/action?token=t',
            'hx-target' => '#Box-1',
            'hx-swap' => 'outerHTML',
            'hx-include' => '#preflow-state--Box-1',
            'hx-sync' => '#Box-1:queue all',
            'hx-vals' => '{"_values":"{}","_region":""}',
            'hx-disinherit' => 'hx-target hx-swap hx-include hx-sync',
        ], $default, 'one request per component at a time: queued; values and region always explicit');

        foreach (['outer' => 'outerHTML', 'delete' => 'delete', 'none' => 'none'] as $neutral => $htmx) {
            $this->assertSame($htmx, $this->call(['swap' => $neutral])['hx-swap']);
        }
        foreach (['inner' => 'innerHTML', 'prepend' => 'afterbegin', 'append' => 'beforeend', 'none' => 'none'] as $neutral => $htmx) {
            $this->assertSame($htmx, $this->call(['target' => 'results', 'swap' => $neutral], targetId: 'Box-1-results')['hx-swap']);
        }

        $region = $this->call(['target' => 'results'], targetId: 'Box-1-results');
        $this->assertSame('#Box-1-results', $region['hx-target']);
        $this->assertSame('innerHTML', $region['hx-swap']);
        $this->assertSame(['_values' => '{}', '_region' => 'results'], json_decode($region['hx-vals'], true));

        $this->assertSame('click, change', $this->call(['on' => ['click', 'change']])['hx-trigger']);
        $this->assertSame('revealed', $this->call(['on' => 'visible'])['hx-trigger']);
        $this->assertSame('blur', $this->call(['on' => 'blur'])['hx-trigger']);
        $this->assertSame('load', $this->call(['on' => 'load'])['hx-trigger']);
        $this->assertSame('submit', $this->call(['on' => 'submit'])['hx-trigger']);
        $this->assertSame('input delay:300ms, change', $this->call(['on' => ['input', 'change'], 'debounce' => 300])['hx-trigger'], 'debounce delays typing only');

        $this->assertSame('#Box-1:replace', $this->call(['latest' => true])['hx-sync'], 'a newer request replaces whatever runs on the component');
        $this->assertSame('#preflow-state--Box-1, #Box-1-filters, #Box-1 [name="filters"], #Box-1-q, #Box-1 [name="q"]', $this->call(['include' => ['filters', 'q']])['hx-include']);
        $self = $this->call(['disable' => 'self']);
        $this->assertSame('this', $self['hx-disabled-elt'], 'htmx disables the element itself');
        $this->assertSame('submits', $self['data-preflow-disable'], "the submit controls inside it: preflow's script (htmx 2 can't select all of them)");
        $region = $this->call(['disable' => 'results']);
        $this->assertSame('#Box-1-results', $region['hx-disabled-elt']);
        $this->assertSame('fields #Box-1-results', $region['data-preflow-disable'], "the region's fields: preflow's script (disabled on a <div> does nothing)");
        $this->assertArrayNotHasKey('data-preflow-disable', $default);
        $this->assertSame('innerHTML show:#Box-1-results:top', $this->call(['target' => 'results', 'scroll' => 'top'], targetId: 'Box-1-results')['hx-swap']);
        $this->assertArrayNotHasKey('hx-trigger', $default, "no on: htmx's default event for the element");
    }

    /** `swap: 'morph'` on self (0.105): idiomorph's htmx extension morphs the component into its answer. */
    public function test_morph_on_self_is_morph_outer_html_with_the_extension(): void
    {
        $morph = $this->call(['swap' => 'morph']);
        $this->assertSame('morph:outerHTML', $morph['hx-swap']);
        $this->assertSame('morph', $morph['hx-ext'], 'the extension runs the swap of this element');
        $this->assertSame('#Box-1:queue all', $morph['hx-sync'], 'actions of the component still wait their turn');
        $this->assertSame('morph:outerHTML show:#Box-1:top', $this->call(['swap' => 'morph', 'scroll' => 'top'])['hx-swap']);
        $this->assertArrayNotHasKey('hx-ext', $this->call([]), 'only a morph call names the extension');
        $this->assertStringNotContainsString('hx-ext', $morph['hx-disinherit'], "htmx's extension lookup ignores hx-disinherit: not listed as if it did");
    }

    /** `swap: 'morph'` on a region (0.105): the region's contents are morphed, the region stays. */
    public function test_morph_on_a_region_is_morph_inner_html(): void
    {
        $morph = $this->call(['target' => 'rows', 'swap' => 'morph'], targetId: 'Box-1-rows');
        $this->assertSame('morph:innerHTML', $morph['hx-swap']);
        $this->assertSame('morph', $morph['hx-ext']);
        $this->assertSame('#Box-1-rows', $morph['hx-target']);
        $this->assertSame(['_values' => '{}', '_region' => 'rows'], json_decode($morph['hx-vals'], true));
        $this->assertArrayNotHasKey('hx-ext', $this->call(['target' => 'rows'], targetId: 'Box-1-rows'));
    }

    /**
     * The focused field keeps its value, caret and selection: idiomorph's ignoreActiveValue, set as
     * the default of preflow's idiomorph (the morph script), because the extension reads a config
     * object in hx-swap only through Function(), which a CSP without 'unsafe-eval' (preflow's
     * default) refuses. So the swap names only the morph style.
     */
    public function test_morph_keeps_the_focused_value(): void
    {
        $collector = new \Preflow\View\AssetCollector(new \Preflow\View\NonceGenerator());
        $this->driver->useAssets(new \Preflow\Htmx\HtmxAssets($collector, 'on-demand'));

        foreach ([$this->call(['swap' => 'morph']), $this->call(['target' => 'rows', 'swap' => 'morph'], targetId: 'Box-1-rows')] as $morph) {
            $this->assertMatchesRegularExpression('/^morph:(outer|inner)HTML$/', $morph['hx-swap'], 'no config object: the extension would need eval to read it');
        }
        $body = $collector->renderJsBody();
        $this->assertStringContainsString('defaults.ignoreActiveValue = true;', $body);
        $this->assertStringContainsString('preflowMorphDefaults(Idiomorph.defaults, document);', $body);
    }

    /** An hx-ext given under the htmx key keeps the morph extension beside it. */
    public function test_morph_joins_an_hx_ext_given_under_the_htmx_key(): void
    {
        $this->assertSame('morph, json-enc', $this->call(['swap' => 'morph', 'htmx' => ['hx-ext' => 'json-enc']])['hx-ext']);
        $this->assertSame('json-enc, morph', $this->call(['swap' => 'morph', 'htmx' => ['hx-ext' => 'json-enc, morph']])['hx-ext'], 'named once');
        $this->assertSame('json-enc', $this->call(['htmx' => ['hx-ext' => 'json-enc']])['hx-ext'], 'other swaps: as given');
    }

    public function test_values_travel_as_one_json_object(): void
    {
        $attributes = $this->call([], ['page' => 2, 'q' => 'a"b', 'rows' => [['name' => 'x']], 'all' => true, 'none' => null]);

        $values = json_decode($attributes['hx-vals'], true)['_values'];
        $this->assertIsString($values, 'one field: an ancestor\'s values never mix in');
        $this->assertSame(['page' => 2, 'q' => 'a"b', 'rows' => [['name' => 'x']], 'all' => '1', 'none' => ''], json_decode($values, true));

        $this->expectException(\InvalidArgumentException::class);
        $this->call([], ['when' => new \DateTimeImmutable()]);
    }

    public function test_a_call_inside_another_calls_element_sends_only_its_own_values_and_region(): void
    {
        // A form that searches into the results region, and a button inside it that saves the component.
        $form = $this->call(['target' => 'results', 'disable' => 'self'], ['q' => 'bern'], targetId: 'Box-1-results');
        $button = $this->call([], ['page' => 2]);

        $this->assertSame('hx-target hx-swap hx-include hx-sync hx-disabled-elt', $form['hx-disinherit'], 'what the form call set never reaches the button; everything else inherits');
        $withHatch = $this->call(['htmx' => ['hx-confirm' => 'Sure?', 'data-hx-indicator' => '#spin']]);
        $this->assertSame('hx-target hx-swap hx-include hx-sync hx-confirm hx-indicator', $withHatch['hx-disinherit'], "the escape hatch's names too");
        // htmx merges the hx-vals of every ancestor, the element's own keys first: the button defines both keys.
        $merged = json_decode($button['hx-vals'], true) + json_decode($form['hx-vals'], true);
        $this->assertSame('', $merged['_region'], 'the whole component, not the form\'s region');
        $this->assertSame(['page' => 2], json_decode($merged['_values'], true), 'only its own values');
        $this->assertSame(['_values', '_region'], array_keys($merged));
    }

    public function test_escape_hatch_passes_htmx_attributes_through(): void
    {
        $attributes = $this->call(['htmx' => ['hx-confirm' => 'Sure?', 'hx-swap' => 'morph', 'hx-push-url' => true]]);

        $this->assertSame('Sure?', $attributes['hx-confirm']);
        $this->assertSame('morph', $attributes['hx-swap'], 'the escape hatch wins over the neutral translation');
        $this->assertSame('true', $attributes['hx-push-url']);
    }

    public function test_escape_hatch_cannot_replace_what_the_call_needs(): void
    {
        $lines = [];
        $log = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        foreach (['hx-include', 'hx-vals', 'hx-sync', 'hx-target', 'data-hx-vals'] as $name) {
            try {
                $this->call(['htmx' => [$name => 'x']], driver: new HtmxDriver(new ResponseHeaders(), true, $log));
                $this->fail("{$name} passed in debug");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }

        $production = $this->call(['htmx' => ['hx-vals' => '{"x":1}', 'hx-confirm' => 'Sure?']], driver: new HtmxDriver(new ResponseHeaders(), false, $log));
        $this->assertSame('{"_values":"{}","_region":""}', $production['hx-vals'], 'left out in production');
        $this->assertSame('Sure?', $production['hx-confirm']);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('hx-vals', $lines[0]);
    }

    public function test_another_drivers_key_is_ignored_with_one_warning_in_debug(): void
    {
        $lines = [];
        $debug = new HtmxDriver(new ResponseHeaders(), true, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $attributes = $this->call(['datastar' => ['data-x' => '1']], driver: $debug);
        $this->call(['datastar' => ['data-x' => '2']], driver: $debug);
        \Preflow\Core\Context\Contexts::run(\Preflow\Testing\ContextFactory::forTest(), fn () => $this->call(['datastar' => ['data-x' => '3']], driver: $debug));

        $this->assertArrayNotHasKey('data-x', $attributes);
        $this->assertCount(2, $lines, 'once per key and request (each render frame its own)');
        $this->assertStringContainsString('datastar', $lines[0]);

        $quiet = [];
        $this->call(['datastar' => ['data-x' => '1']], driver: new HtmxDriver(new ResponseHeaders(), false, static function (string $line) use (&$quiet): void {
            $quiet[] = $line;
        }));
        $this->assertSame([], $quiet, 'no warning outside debug');
    }

    public function test_component_ids_are_escaped_in_selectors(): void
    {
        $attributes = $this->call(['include' => 'q', 'scroll' => 'top'], targetId: 'Box-1-a.b:c', componentId: 'Box-1-a.b:c');

        $this->assertSame('#Box-1-a\\00002eb\\00003ac', $attributes['hx-target']);
        $this->assertSame('#Box-1-a\\00002eb\\00003ac:queue all', $attributes['hx-sync'], 'no colon or space in the selector htmx splits');
        $this->assertSame('#preflow-state--Box-1-a\\00002eb\\00003ac, #Box-1-a\\00002eb\\00003ac-q, #Box-1-a\\00002eb\\00003ac [name="q"]', $attributes['hx-include']);
        $this->assertSame('outerHTML show:#Box-1-a\\00002eb\\00003ac:top', $attributes['hx-swap']);
    }

    public function test_state_carrier_is_outside_every_form_and_the_update_swaps_it_out_of_band(): void
    {
        $carrier = $this->driver->stateCarrier('Box-1', 'a"b<c');
        $this->assertSame('<input type="hidden" id="preflow-state--Box-1" name="_state[Box-1]" form="preflow-no-form" value="a&quot;b&lt;c">', $carrier);
        $this->assertSame('<input type="hidden" id="preflow-state--Box-1" name="_state[Box-1]" form="preflow-no-form" value="a&quot;b&lt;c" hx-swap-oob="true">', $this->driver->stateUpdate('Box-1', 'a"b<c'));
    }

    /** A short call with its token apart (ActionCall::$token, 0.88). */
    private static function tokenCall(string $method, string $token, string $endpointUrl = '/--component/action'): ActionCall
    {
        return new ActionCall(
            $method,
            $endpointUrl . (str_contains($endpointUrl, '?') ? '&' : '?') . 'token=' . urlencode($token),
            'Box-1',
            'Box-1',
            ActionOptions::from([], true),
            token: $token,
            endpointUrl: $endpointUrl,
        );
    }

    public function test_a_post_call_sends_its_token_in_the_body(): void
    {
        $token = str_repeat('a', 6000) . '.sig';
        $attributes = $this->driver->callAttributes(self::tokenCall('post', $token, '/de/--component/action?_preview=v1.p.x.y'));

        $this->assertSame('/de/--component/action?_preview=v1.p.x.y', $attributes['hx-post'], 'the endpoint URL without the token, a preview\'s parameter kept');
        $this->assertStringNotContainsString('token=', $attributes['hx-post']);
        $this->assertSame(['_values' => '{}', '_region' => '', ActionCall::TOKEN_FIELD => $token], json_decode($attributes['hx-vals'], true));
        $this->assertSame('_component_token', ActionCall::TOKEN_FIELD);
        $this->assertStringNotContainsString('hx-vals', $attributes['hx-disinherit'], 'hx-vals is no attribute hx-disinherit stops');

        $listen = $this->driver->listenAttributes(self::tokenCall('post', $token, '/--component/render'), 'saved');
        $this->assertSame('/--component/render', $listen['hx-post']);
        $this->assertSame($token, json_decode($listen['hx-vals'], true)[ActionCall::TOKEN_FIELD], 'a refresh is a POST too');
    }

    public function test_a_call_inside_a_post_calls_element_keeps_its_own_token(): void
    {
        // htmx merges the hx-vals of every ancestor, the element's own keys first.
        $outer = json_decode($this->driver->callAttributes(self::tokenCall('post', 'outer.sig'))['hx-vals'], true);
        $inner = $this->driver->callAttributes(self::tokenCall('post', 'inner.sig'));
        $this->assertSame('inner.sig', (json_decode($inner['hx-vals'], true) + $outer)[ActionCall::TOKEN_FIELD]);

        // A get call keeps its token in the URL as `token` (which the endpoint reads first) and writes
        // no _component_token: the outer call's _component_token, which htmx would pass down, is dropped by the page's
        // body-token script (HtmxAssets::requireBodyTokenScope()), so the URL stays short.
        $get = $this->driver->callAttributes(self::tokenCall('get', 'inner.sig'));
        $this->assertSame('/--component/action?token=inner.sig', $get['hx-get']);
        $this->assertArrayNotHasKey(ActionCall::TOKEN_FIELD, json_decode($get['hx-vals'], true), 'a get has no body: its token stays in the URL');
    }

    public function test_a_call_without_its_token_apart_is_unchanged(): void
    {
        $this->assertSame('/--component/action?token=t', $this->call([])['hx-post']);
        $this->assertSame(['_values' => '{}', '_region' => ''], json_decode($this->call([])['hx-vals'], true), 'a call built before 0.88: no body token');
    }

    public function test_a_get_token_over_the_limit_fails_in_debug(): void
    {
        $limit = HtmxDriver::GET_TOKEN_LIMIT;
        $this->assertSame(2048, $limit);
        $debug = new HtmxDriver(new ResponseHeaders(), true);
        $this->assertStringContainsString('token=', $debug->callAttributes(self::tokenCall('get', str_repeat('a', $limit)))['hx-get'], 'at the limit: fine');

        try {
            $debug->callAttributes(self::tokenCall('get', str_repeat('a', $limit + 1)));
            $this->fail('a get token over the limit is refused in debug');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('#[State]', $e->getMessage());
            $this->assertStringContainsString('2049', $e->getMessage());
            $this->assertStringContainsString('2048', $e->getMessage());
            $this->assertStringContainsString('post', $e->getMessage());
        }
    }

    public function test_a_get_token_over_the_limit_is_logged_once_outside_debug(): void
    {
        $lines = [];
        $driver = new HtmxDriver(new ResponseHeaders(), false, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $token = str_repeat('a', HtmxDriver::GET_TOKEN_LIMIT + 1);
        $first = $driver->callAttributes(self::tokenCall('get', $token));
        $driver->callAttributes(self::tokenCall('get', $token . 'b'));

        $this->assertSame('/--component/action?token=' . $token, $first['hx-get'], 'still written: the call works where the URL fits');
        $this->assertCount(1, $lines, 'one line per component and request');
        $this->assertStringContainsString('#[State]', $lines[0]);
    }

    public function test_a_body_token_requires_the_scope_script(): void
    {
        $collector = new \Preflow\View\AssetCollector(new \Preflow\View\NonceGenerator());
        $this->driver->useAssets(new \Preflow\Htmx\HtmxAssets($collector, 'on-demand'));
        $this->call([]);
        $this->driver->callAttributes(self::tokenCall('get', 'g.sig'));
        $this->assertStringNotContainsString('preflowBodyToken', $collector->renderJsBody(), 'only when a call puts its token in the body');

        $this->driver->callAttributes(self::tokenCall('post', 'p.sig'));
        $this->assertStringContainsString("preflowBodyToken('_component_token');", $collector->renderJsBody());
    }

    /** A post call with its token in the body keeps it through hx-params given under the htmx key. */
    public function test_hx_params_keep_the_body_token(): void
    {
        $params = function (string $value, string $name = 'hx-params', ?HtmxDriver $driver = null): array {
            $call = new ActionCall('post', '/a?token=p.sig', 'Box-1', 'Box-1', ActionOptions::from(['htmx' => [$name => $value]], true), token: 'p.sig', endpointUrl: '/a');

            return ($driver ?? $this->driver)->callAttributes($call);
        };
        $this->assertSame('q, page,_component_token', $params('q, page')['hx-params'], 'a list: the token joins it');
        $this->assertSame('q,_component_token', $params('q,_component_token')['hx-params'], 'listed already: as given');
        $this->assertSame('not q', $params('not q, _component_token')['hx-params'], "a 'not' list never drops it");
        $this->assertSame('*', $params('not _component_token')['hx-params'], 'nothing else to leave out: everything');
        $this->assertSame('*', $params('*')['hx-params']);
        $this->assertSame('unset', $params('unset')['hx-params'], 'unset: no filter, as given (a list would send only the token)');
        $this->assertSame('', $params('')['hx-params'], 'empty: no filter, as given');
        $this->assertSame('q,_component_token', $params('q', 'data-hx-params')['data-hx-params']);
        $this->assertSame('/a', $params('q')['hx-post']);

        // A get keeps its token in the URL: its hx-params are as given.
        $get = $this->driver->callAttributes(new ActionCall('get', '/a?token=g.sig', 'Box-1', 'Box-1', ActionOptions::from(['htmx' => ['hx-params' => 'q']], true), token: 'g.sig', endpointUrl: '/a'));
        $this->assertSame('q', $get['hx-params']);
        // A call without its token apart: as given.
        $this->assertSame('q', $this->call(['htmx' => ['hx-params' => 'q']])['hx-params']);
    }

    public function test_hx_params_none_is_refused_in_debug_and_sends_the_token_in_the_url_otherwise(): void
    {
        $call = static fn (): ActionCall => new ActionCall('post', '/a?token=p.sig', 'Box-1', 'Box-1', ActionOptions::from(['htmx' => ['hx-params' => 'none']], true), token: 'p.sig', endpointUrl: '/a');
        try {
            (new HtmxDriver(new ResponseHeaders(), true))->callAttributes($call());
            $this->fail("hx-params 'none' is refused in debug");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("hx-params 'none'", $e->getMessage());
            $this->assertStringContainsString('_component_token', $e->getMessage(), 'the cause: it drops the body token');
            $this->assertStringContainsString("'not ", $e->getMessage(), 'the fix');
        }

        $lines = [];
        $quiet = new HtmxDriver(new ResponseHeaders(), false, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $attributes = $quiet->callAttributes($call());
        $this->assertSame('/a?token=p.sig', $attributes['hx-post'], 'the token goes in the URL instead');
        $this->assertArrayNotHasKey(ActionCall::TOKEN_FIELD, json_decode($attributes['hx-vals'], true));
        $this->assertSame('none', $attributes['hx-params'], 'as given: the URL keeps the token');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('in the URL instead', $lines[0]);
    }

    public function test_the_get_limit_names_each_component_once(): void
    {
        $lines = [];
        $driver = new HtmxDriver(new ResponseHeaders(), false, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $long = str_repeat('a', HtmxDriver::GET_TOKEN_LIMIT + 1);
        foreach (['Box-1', 'Box-1', 'Box-2'] as $id) {
            $driver->callAttributes(new ActionCall('get', '/a?token=' . $long, $id, $id, ActionOptions::from([], true), token: $long, endpointUrl: '/a'));
        }
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('Box-1', $lines[0]);
        $this->assertStringContainsString('Box-2', $lines[1]);
    }

    /** A call sends the request's CSRF token as X-CSRF-Token (hx-headers), since 0.104. */
    public function test_a_call_sends_the_csrf_token_in_its_headers(): void
    {
        $token = 'v1.123.' . str_repeat('a', 43);
        foreach (['post', 'get'] as $method) {
            $attributes = $this->driver->callAttributes(new ActionCall($method, '/--component/action?token=t', 'Box-1', 'Box-1', ActionOptions::from([], true), csrfToken: $token));
            $this->assertSame([ActionCall::CSRF_HEADER => $token], json_decode($attributes['hx-headers'], true), $method);
            // htmx merges hx-headers of every ancestor (the element's own keys first) and never
            // disinherits them: an app's own headers on <body> still go with the call.
            $this->assertStringNotContainsString('hx-headers', $attributes['hx-disinherit'], $method);
        }
        $listen = $this->driver->listenAttributes(new ActionCall('post', '/--component/render?token=t', 'Box-1', 'Box-1', ActionOptions::from([], true), csrfToken: $token), 'saved');
        $this->assertSame([ActionCall::CSRF_HEADER => $token], json_decode($listen['hx-headers'], true), 'a refresh too');

        $this->assertArrayNotHasKey('hx-headers', $this->call([]), 'no token, no header');
    }

    public function test_the_csrf_header_joins_the_calls_own_hx_headers(): void
    {
        $token = 'v1.123.' . str_repeat('b', 43);
        $call = static fn (mixed $headers, ?string $csrf = null): ActionCall => new ActionCall('post', '/a?token=t', 'Box-1', 'Box-1', ActionOptions::from(['htmx' => ['hx-headers' => $headers]], true), csrfToken: $csrf ?? $token);

        $this->assertSame(['X-Tenant' => 'acme', ActionCall::CSRF_HEADER => $token], json_decode($this->driver->callAttributes($call(['X-Tenant' => 'acme']))['hx-headers'], true), 'a map');
        $this->assertSame(['X-Tenant' => 'acme', ActionCall::CSRF_HEADER => $token], json_decode($this->driver->callAttributes($call('{"X-Tenant":"acme"}'))['hx-headers'], true), 'JSON text');
        $this->assertSame([ActionCall::CSRF_HEADER => $token], json_decode($this->driver->callAttributes($call([ActionCall::CSRF_HEADER => 'stale-token-0123']))['hx-headers'], true), "the request's token wins");

        // A value that is no JSON object (js:) can't take the token: refused in debug, kept and logged otherwise.
        try {
            (new HtmxDriver(new ResponseHeaders(), true))->callAttributes($call('js:{a: 1}'));
            $this->fail('an hx-headers that cannot take the token passed in debug');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('hx-headers', $e->getMessage());
            $this->assertStringContainsString(ActionCall::CSRF_HEADER, $e->getMessage());
        }
        $lines = [];
        $quiet = new HtmxDriver(new ResponseHeaders(), false, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->assertSame('js:{a: 1}', $quiet->callAttributes($call('js:{a: 1}'))['hx-headers']);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString(ActionCall::CSRF_HEADER, $lines[0]);

        // Without a token the escape hatch's value goes through as given.
        $none = new ActionCall('post', '/a?token=t', 'Box-1', 'Box-1', ActionOptions::from(['htmx' => ['hx-headers' => 'js:{a: 1}']], true));
        $this->assertSame('js:{a: 1}', $this->driver->callAttributes($none)['hx-headers']);
    }
}
