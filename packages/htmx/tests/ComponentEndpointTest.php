<?php

declare(strict_types=1);

namespace Preflow\Htmx\Tests;

use Preflow\Core\Http\Hypermedia\ActionCall;
use PHPUnit\Framework\TestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface;
use Preflow\Components\Component;
use Preflow\Components\ComponentRenderer;
use Preflow\Components\ErrorBoundary;
use Preflow\Core\DebugLevel;
use Preflow\Core\Exceptions\ForbiddenHttpException;
use Preflow\Core\Exceptions\SecurityException;
use Preflow\Htmx\ComponentEndpoint;
use Preflow\Htmx\ComponentToken;
use Preflow\Htmx\Guarded;
use Preflow\Htmx\HtmxAssets;
use Preflow\Htmx\HtmxDriver;
use Preflow\Htmx\ResponseHeaders;
use Preflow\View\AssetCollector;
use Preflow\View\JsPosition;
use Preflow\View\NonceGenerator;
use Preflow\View\TemplateEngineInterface;

class EndpointTestComponent extends Component
{
    public string $title = 'Test';

    public function resolveState(): void
    {
        $this->title = $this->props['title'] ?? 'Default';
    }

    public function actions(): array
    {
        return ['refresh'];
    }

    public function actionRefresh(array $params = []): void
    {
        $this->title = 'Refreshed';
    }
}

class GuardedComponent extends Component implements Guarded
{
    public function actions(): array
    {
        return ['admin'];
    }

    public function actionAdmin(array $params = []): void {}

    public function authorize(string $action, ServerRequestInterface $request): void
    {
        if (!$request->hasHeader('X-Admin')) {
            throw new ForbiddenHttpException('Admin required');
        }
    }
}

class ThrowingActionComponent extends Component
{
    public function actions(): array
    {
        return ['explode', 'forbid', 'save'];
    }

    public function actionExplode(array $params = []): void
    {
        throw new \RuntimeException('boom');
    }

    public function actionForbid(array $params = []): void
    {
        throw new ForbiddenHttpException('nope');
    }

    /** A save, as a form action makes it: asks the write policy first. */
    public function actionSave(array $params = []): void
    {
        \Preflow\Core\Context\Writes::allowed('default', 'items', '1', 'save');
    }

    public function fallback(\Throwable $e): ?string
    {
        return '<div class="fallback">Something went wrong</div>';
    }
}

class MissingRecordComponent extends Component
{
    public function resolveState(): void
    {
        throw new \Preflow\Core\Exceptions\NotFoundHttpException('No such record');
    }

    public function fallback(\Throwable $e): ?string
    {
        return '<div class="fallback">Something went wrong</div>';
    }
}

/** Keeps the params its action was given. */
class ParamsEndpointComponent extends Component
{
    /** @var array<array-key, mixed>|null */
    public static ?array $params = null;

    public function actions(): array
    {
        return ['keep'];
    }

    /** @param array<array-key, mixed> $params */
    public function actionKeep(array $params = []): void
    {
        self::$params = $params;
    }
}

class EndpointFakeEngine implements TemplateEngineInterface
{
    public function render(string $template, array $context = []): string
    {
        return '<p>' . ($context['title'] ?? 'no title') . '</p>';
    }

    public function exists(string $template): bool
    {
        return true;
    }

    public function addFunction(\Preflow\View\TemplateFunctionDefinition $function): void {}

    public function addGlobal(string $name, mixed $value): void {}

    public function getTemplateExtension(): string
    {
        return 'twig';
    }

    public function addNamespace(string $namespace, string $path): void {}
}

class EndpointFakeEngineWithPageAssets implements TemplateEngineInterface
{
    public function __construct(private readonly AssetCollector $assetCollector) {}

    public function render(string $template, array $context = []): string
    {
        $this->assetCollector->addJs('console.log("morph extension");', JsPosition::Body, 'preflow-htmx-morph');
        $this->assetCollector->addJs('console.log("site own");', JsPosition::Body, 'site-own');
        $this->assetCollector->addJs('console.log("busy marker");', JsPosition::Body, 'preflow-htmx-busy');
        $this->assetCollector->addJs('console.log("component");', JsPosition::Body);
        return '<p>' . ($context['title'] ?? 'no title') . '</p>';
    }

    public function exists(string $template): bool
    {
        return true;
    }

    public function addFunction(\Preflow\View\TemplateFunctionDefinition $function): void {}

    public function addGlobal(string $name, mixed $value): void {}

    public function getTemplateExtension(): string
    {
        return 'twig';
    }

    public function addNamespace(string $namespace, string $path): void {}
}

class EndpointFakeEngineWithAssets implements TemplateEngineInterface
{
    public function __construct(private readonly AssetCollector $assetCollector) {}

    public function render(string $template, array $context = []): string
    {
        $this->assetCollector->addCss('.component { color: red; }');
        $this->assetCollector->addJs('console.log("component");', JsPosition::Body);
        $this->assetCollector->addJs('console.log("inline");', JsPosition::Inline);
        return '<p>' . ($context['title'] ?? 'no title') . '</p>';
    }

    public function exists(string $template): bool
    {
        return true;
    }

    public function addFunction(\Preflow\View\TemplateFunctionDefinition $function): void {}

    public function addGlobal(string $name, mixed $value): void {}

    public function getTemplateExtension(): string
    {
        return 'twig';
    }

    public function addNamespace(string $namespace, string $path): void {}
}

final class ComponentEndpointTest extends TestCase
{
    private ComponentToken $tokenService;
    private ComponentEndpoint $endpoint;
    private ResponseHeaders $responseHeaders;

    protected function setUp(): void
    {
        $this->tokenService = new ComponentToken('test-secret-key-32-chars-long!!');
        $this->responseHeaders = new ResponseHeaders();

        $engine = new EndpointFakeEngine();
        $renderer = new ComponentRenderer($engine, new ErrorBoundary(debug: DebugLevel::On));

        $this->endpoint = new ComponentEndpoint(
            token: $this->tokenService,
            renderer: $renderer,
            driver: new HtmxDriver($this->responseHeaders),
            componentFactory: fn (string $class, array $props) => $this->makeComponent($class, $props),
        );
    }

    private function makeComponent(string $class, array $props): Component
    {
        $component = new $class();
        $component->setProps($props);
        return $component;
    }

    private function createRequest(
        string $method,
        string $uri,
        array $query = [],
        array $body = [],
        array $headers = [],
    ): ServerRequestInterface {
        $factory = new Psr17Factory();
        $uriObj = $factory->createUri($uri);
        if ($query) {
            $uriObj = $uriObj->withQuery(http_build_query($query));
        }
        $request = $factory->createServerRequest($method, $uriObj);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body) {
            $request = $request->withParsedBody($body);
        }
        return $request;
    }

    public function test_render_action_returns_html(): void
    {
        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);

        $request = $this->createRequest('GET', '/--component/render', ['token' => $token]);
        $response = $this->endpoint->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Hello', $body);
    }

    public function test_action_dispatch_and_rerender(): void
    {
        $token = $this->tokenService->encode(
            EndpointTestComponent::class,
            ['title' => 'Before'],
            'refresh',
        );

        $request = $this->createRequest('POST', '/--component/action', ['token' => $token]);
        $response = $this->endpoint->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Refreshed', $body);
    }

    public function test_invalid_token_returns_403(): void
    {
        $request = $this->createRequest('POST', '/--component/action', ['token' => 'tampered-garbage']);

        $this->expectException(SecurityException::class);
        $this->endpoint->handle($request);
    }

    public function test_non_component_class_throws(): void
    {
        $token = $this->tokenService->encode(\stdClass::class);

        $request = $this->createRequest('GET', '/--component/render', ['token' => $token]);

        $this->expectException(SecurityException::class);
        $this->expectExceptionMessage('Invalid component class');
        $this->endpoint->handle($request);
    }

    public function test_unlisted_action_throws(): void
    {
        $token = $this->tokenService->encode(EndpointTestComponent::class, [], 'delete');

        $request = $this->createRequest('POST', '/--component/action', ['token' => $token]);

        $this->expectException(SecurityException::class);
        $this->expectExceptionMessage('not allowed');
        $this->endpoint->handle($request);
    }

    public function test_guarded_component_authorized(): void
    {
        $token = $this->tokenService->encode(GuardedComponent::class, [], 'admin');

        $request = $this->createRequest('POST', '/--component/action', ['token' => $token], headers: [
            'X-Admin' => 'true',
        ]);

        $response = $this->endpoint->handle($request);
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_guarded_component_unauthorized(): void
    {
        $token = $this->tokenService->encode(GuardedComponent::class, [], 'admin');

        $request = $this->createRequest('POST', '/--component/action', ['token' => $token]);

        $this->expectException(ForbiddenHttpException::class);
        $this->endpoint->handle($request);
    }

    public function test_guarded_component_render_is_authorized(): void
    {
        $token = $this->tokenService->encode(GuardedComponent::class, [], 'render');

        $request = $this->createRequest('GET', '/--component/render', ['token' => $token]);

        $this->expectException(ForbiddenHttpException::class);
        $this->endpoint->handle($request);
    }

    public function test_guarded_component_render_passes_its_guard(): void
    {
        $token = $this->tokenService->encode(GuardedComponent::class, [], 'render');

        $request = $this->createRequest('GET', '/--component/render', ['token' => $token], headers: [
            'X-Admin' => 'true',
        ]);

        $this->assertSame(200, $this->endpoint->handle($request)->getStatusCode());
    }

    public function test_response_includes_driver_headers(): void
    {
        $token = $this->tokenService->encode(EndpointTestComponent::class, [], 'refresh');

        $request = $this->createRequest('POST', '/--component/action', ['token' => $token]);
        $response = $this->endpoint->handle($request);

        // Response headers from the driver should be in the response
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_htmx_response_includes_collected_css(): void
    {
        $assetCollector = new AssetCollector(new NonceGenerator());
        $engine = new EndpointFakeEngineWithAssets($assetCollector);
        $renderer = new ComponentRenderer($engine, new ErrorBoundary(debug: DebugLevel::On));
        $endpoint = new ComponentEndpoint(
            token: $this->tokenService,
            renderer: $renderer,
            driver: new HtmxDriver(new ResponseHeaders()),
            componentFactory: fn (string $class, array $props) => $this->makeComponent($class, $props),
            assetCollector: $assetCollector,
        );

        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);
        $request = $this->createRequest('GET', '/--component/render', ['token' => $token]);
        $response = $endpoint->handle($request);

        $body = (string) $response->getBody();
        $this->assertStringContainsString('<style', $body);
        $this->assertStringContainsString('.component { color: red; }', $body);
    }

    public function test_fragment_response_announces_its_nonce(): void
    {
        // The page only trusts scripts carrying this nonce when htmx re-stamps them;
        // the htmx driver announces it with the effects.
        $assetCollector = new AssetCollector(new NonceGenerator());
        $engine = new EndpointFakeEngineWithAssets($assetCollector);
        $renderer = new ComponentRenderer($engine, new ErrorBoundary(debug: DebugLevel::On));
        $driver = new HtmxDriver(new ResponseHeaders());
        $driver->useAssets(new HtmxAssets($assetCollector, 'never'));
        $endpoint = new ComponentEndpoint(
            token: $this->tokenService,
            renderer: $renderer,
            driver: $driver,
            componentFactory: fn (string $class, array $props) => $this->makeComponent($class, $props),
            assetCollector: $assetCollector,
        );

        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);
        $response = $endpoint->handle($this->createRequest('GET', '/--component/render', ['token' => $token]));

        $this->assertSame($assetCollector->getNonce(), $response->getHeaderLine('HX-Nonce'));
    }

    public function test_htmx_response_includes_collected_js(): void
    {
        $assetCollector = new AssetCollector(new NonceGenerator());
        $engine = new EndpointFakeEngineWithAssets($assetCollector);
        $renderer = new ComponentRenderer($engine, new ErrorBoundary(debug: DebugLevel::On));
        $endpoint = new ComponentEndpoint(
            token: $this->tokenService,
            renderer: $renderer,
            driver: new HtmxDriver(new ResponseHeaders()),
            componentFactory: fn (string $class, array $props) => $this->makeComponent($class, $props),
            assetCollector: $assetCollector,
        );

        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);
        $request = $this->createRequest('GET', '/--component/render', ['token' => $token]);
        $response = $endpoint->handle($request);

        $body = (string) $response->getBody();
        $this->assertStringContainsString('<script', $body);
        $this->assertStringContainsString('console.log("component")', $body);
        $this->assertStringContainsString('console.log("inline")', $body);
    }

    /**
     * An answer leaves out the scripts the page says it has set up already (PAGE_ASSETS_HEADER,
     * 0.105): only the scripts a page sets up once (the morph script), so a page that has the morph extension doesn't get it again
     * with every answer.
     */
    public function test_an_answer_leaves_out_the_scripts_the_page_has(): void
    {
        $answer = function (array $headers): string {
            $assetCollector = new AssetCollector(new NonceGenerator());
            $endpoint = new ComponentEndpoint(
                token: $this->tokenService,
                renderer: new ComponentRenderer(new EndpointFakeEngineWithPageAssets($assetCollector), new ErrorBoundary(debug: DebugLevel::On)),
                driver: new HtmxDriver(new ResponseHeaders()),
                componentFactory: fn (string $class, array $props) => $this->makeComponent($class, $props),
                assetCollector: $assetCollector,
            );
            $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);

            return (string) $endpoint->handle($this->createRequest('GET', '/--component/render', ['token' => $token], headers: $headers))->getBody();
        };

        $first = $answer([]);
        $this->assertStringContainsString('morph extension', $first, 'a page without it gets it with the answer');
        $this->assertStringContainsString('console.log("component")', $first);

        $again = $answer([ComponentEndpoint::PAGE_ASSETS_HEADER => 'preflow-htmx-morph']);
        $this->assertStringNotContainsString('morph extension', $again, 'the page has it: not sent again');
        $this->assertStringContainsString('console.log("component")', $again);
        $this->assertStringContainsString('site own', $again);

        $other = $answer([ComponentEndpoint::PAGE_ASSETS_HEADER => 'site-own, preflow-htmx-busy, preflow-htmx-morph']);
        $this->assertStringContainsString('site own', $other, 'only the scripts a page sets up once can be left out');
        $this->assertStringContainsString('busy marker', $other, "preflow's other scripts come with every answer");
        $this->assertStringNotContainsString('morph extension', $other);
    }

    public function test_hx_target_other_element_returns_fragment_on_render(): void
    {
        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);

        $request = $this->createRequest(
            'GET',
            '/--component/render',
            ['token' => $token],
            headers: ['HX-Target' => 'some-other-id'],
        );
        $response = $this->endpoint->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Hello', $body);
        // Fragment response must not include the component wrapper div
        $this->assertStringNotContainsString('id="EndpointTestComponent-', $body);
    }

    public function test_hx_target_other_element_returns_fragment_on_action(): void
    {
        $token = $this->tokenService->encode(
            EndpointTestComponent::class,
            ['title' => 'Before'],
            'refresh',
        );

        $request = $this->createRequest(
            'POST',
            '/--component/action',
            ['token' => $token],
            headers: ['HX-Target' => 'step-content'],
        );
        $response = $this->endpoint->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Refreshed', $body);
        // Fragment response must not include the component wrapper div
        $this->assertStringNotContainsString('id="EndpointTestComponent-', $body);
    }

    public function test_hx_target_matching_component_id_returns_full_component(): void
    {
        $component = $this->makeComponent(EndpointTestComponent::class, ['title' => 'Hello']);
        $componentId = $component->getComponentId();
        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);

        $request = $this->createRequest(
            'GET',
            '/--component/render',
            ['token' => $token],
            headers: ['HX-Target' => $componentId],
        );
        $response = $this->endpoint->handle($request);

        $body = (string) $response->getBody();
        // When HX-Target matches the component's own ID, the full wrapper is returned
        $this->assertStringContainsString('id="EndpointTestComponent-', $body);
    }

    public function test_action_exception_renders_the_fallback(): void
    {
        $token = $this->tokenService->encode(ThrowingActionComponent::class, [], 'explode');
        $response = $this->endpoint->handle($this->createRequest('POST', '/--component/action', ['token' => $token]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Something went wrong', (string) $response->getBody());
    }

    public function test_forbidden_from_an_action_stays_an_http_error(): void
    {
        $token = $this->tokenService->encode(ThrowingActionComponent::class, [], 'forbid');

        $this->expectException(ForbiddenHttpException::class);
        $this->endpoint->handle($this->createRequest('POST', '/--component/action', ['token' => $token]));
    }

    public function test_a_refused_write_in_an_action_is_answered_403_not_the_fallback(): void
    {
        $token = $this->tokenService->encode(ThrowingActionComponent::class, [], 'save');
        $request = $this->createRequest('POST', '/--component/action', ['token' => $token]);

        \Preflow\Core\Context\Contexts::reset();
        try {
            \Preflow\Core\Context\Contexts::run(
                \Preflow\Testing\ContextFactory::forTest()->refusingWrites(),
                fn () => $this->endpoint->handle($request),
            );
            $this->fail('the refusal reaches the edge');
        } catch (\Preflow\Core\Context\WritesRefused $e) {
            $response = (new \Preflow\Core\Error\ErrorHandler(new \Preflow\Core\Error\ProdErrorRenderer()))->handleException($e, $request);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString('This preview does not change data.', (string) $response->getBody());
        } finally {
            \Preflow\Core\Context\Contexts::reset();
        }
    }

    public function test_forbidden_from_authorize_stays_403(): void
    {
        $token = $this->tokenService->encode(GuardedComponent::class, [], 'admin');

        $this->expectException(ForbiddenHttpException::class);
        $this->endpoint->handle($this->createRequest('POST', '/--component/action', ['token' => $token]));
    }

    public function test_an_http_exception_from_a_plain_render_stays_an_http_error(): void
    {
        $token = $this->tokenService->encode(MissingRecordComponent::class, [], 'render');

        $this->expectException(\Preflow\Core\Exceptions\NotFoundHttpException::class);
        $this->endpoint->handle($this->createRequest('GET', '/--component/render', ['token' => $token]));
    }

    public function test_another_driver_decides_the_target_and_applies_the_effects(): void
    {
        $driver = new EndpointOtherDriver();
        $endpoint = new ComponentEndpoint(
            token: $this->tokenService,
            renderer: new ComponentRenderer(new EndpointFakeEngine(), new ErrorBoundary(debug: DebugLevel::On)),
            driver: $driver,
            componentFactory: fn (string $class, array $props) => $this->makeComponent($class, $props),
        );
        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Hello']);

        $fragment = $endpoint->handle($this->createRequest('GET', '/--component/render', ['token' => $token], headers: ['Other-Target' => 'elsewhere']));
        $this->assertStringNotContainsString('id="EndpointTestComponent-', (string) $fragment->getBody());
        $this->assertSame('applied', $fragment->getHeaderLine('Other-Effects'));

        // HX-Target means nothing to this driver: the whole component, wrapper included
        $whole = $endpoint->handle($this->createRequest('GET', '/--component/render', ['token' => $token], headers: ['HX-Target' => 'elsewhere']));
        $this->assertStringContainsString('id="EndpointTestComponent-', (string) $whole->getBody());
        $this->assertSame('', $whole->getHeaderLine('HX-Nonce'));
    }

    public function test_a_missing_token_says_where_it_is_expected(): void
    {
        try {
            $this->endpoint->handle($this->createRequest('POST', '/--component/action', body: ['_values' => '{}']));
            $this->fail('a request without a token is refused');
        } catch (SecurityException $e) {
            $this->assertStringContainsString('Missing component token', $e->getMessage());
            $this->assertStringContainsString("'token' in the URL", $e->getMessage());
            $this->assertStringContainsString("'_component_token' in the body", $e->getMessage());
            $this->assertStringContainsString('hx-params', $e->getMessage(), 'what may have removed it');
        }
    }

    public function test_the_token_may_come_in_the_body_as_token_field(): void
    {
        $token = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Before'], 'refresh');

        foreach (['_component_token (0.88)' => ActionCall::TOKEN_FIELD, 'token (before 0.88)' => 'token'] as $what => $field) {
            $response = $this->endpoint->handle($this->createRequest('POST', '/--component/action', body: [$field => $token]));
            $this->assertSame(200, $response->getStatusCode(), $what);
            $this->assertStringContainsString('Refreshed', (string) $response->getBody(), $what);
        }
    }

    /**
     * htmx passes a call element's hx-vals (with its _component_token) to every element inside it, and
     * appends them to a get request's query: the URL's own token is the one that counts.
     */
    public function test_the_urls_token_wins_over_an_inherited_body_token(): void
    {
        $own = $this->tokenService->encode(EndpointTestComponent::class, ['title' => 'Own'], 'render');
        $outer = $this->tokenService->encode(GuardedComponent::class, [], 'admin');

        $get = $this->endpoint->handle($this->createRequest('GET', '/--component/render', ['token' => $own, ActionCall::TOKEN_FIELD => $outer]));
        $this->assertSame(200, $get->getStatusCode());
        $this->assertStringContainsString('Own', (string) $get->getBody(), 'a get inside a post call element');

        $post = $this->endpoint->handle($this->createRequest('POST', '/--component/render', ['token' => $own], [ActionCall::TOKEN_FIELD => $outer]));
        $this->assertStringContainsString('Own', (string) $post->getBody(), 'an old-form post inside a post call element');
    }

    public function test_the_body_token_is_no_action_param(): void
    {
        // An old-style token (all props): the body as in 0.85, without the fields a call around the element gave it.
        $old = $this->tokenService->encode(ParamsEndpointComponent::class, [], 'keep');
        ParamsEndpointComponent::$params = null;
        $this->endpoint->handle($this->createRequest('POST', '/--component/action', ['token' => $old], ['name' => 'Ada', ActionCall::TOKEN_FIELD => 'from-an-outer-call', '_values' => '{}', '_region' => '']));
        $this->assertSame(['name' => 'Ada'], ParamsEndpointComponent::$params);

        // A 0.86 token (encodeFor()), its token in the body.
        $component = $this->makeComponent(ParamsEndpointComponent::class, []);
        $neutral = $this->tokenService->encodeFor($component, 'keep');
        ParamsEndpointComponent::$params = null;
        $response = $this->endpoint->handle($this->createRequest('POST', '/--component/action', body: [ActionCall::TOKEN_FIELD => $neutral, '_values' => '{"page":2}', '_region' => '', 'name' => 'Bo']));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['page' => 2, 'name' => 'Bo'], ParamsEndpointComponent::$params);

        // A site's own form token named `_token` is a param like any form field.
        ParamsEndpointComponent::$params = null;
        $this->endpoint->handle($this->createRequest('POST', '/--component/action', body: [ActionCall::TOKEN_FIELD => $neutral, '_values' => '{}', '_region' => '', '_token' => 'site-form-token']));
        $this->assertSame(['_token' => 'site-form-token'], ParamsEndpointComponent::$params);
        ParamsEndpointComponent::$params = null;
        $this->endpoint->handle($this->createRequest('POST', '/--component/action', ['token' => $old], ['_token' => 'site-form-token']));
        $this->assertSame(['_token' => 'site-form-token'], ParamsEndpointComponent::$params, 'old-style too');
    }
}

/** A driver that is not htmx: its own target header and effects header. */
final class EndpointOtherDriver implements \Preflow\Htmx\HypermediaDriver
{
    public function actionAttrs(string $method, string $url, string $targetId, \Preflow\Htmx\SwapStrategy $swap, array $extra = []): \Preflow\Htmx\HtmlAttributes
    {
        return new \Preflow\Htmx\HtmlAttributes(['data-' . $method => $url]);
    }

    public function listenAttrs(string $event, string $url, string $targetId): \Preflow\Htmx\HtmlAttributes
    {
        return new \Preflow\Htmx\HtmlAttributes(['data-on-' . $event => $url]);
    }

    public function triggerEvent(string $event): void {}

    public function redirect(string $url): void {}

    public function pushUrl(string $url): void {}

    public function isFragmentRequest(ServerRequestInterface $request): bool
    {
        return $request->hasHeader('Other-Request');
    }

    public function fragmentTarget(ServerRequestInterface $request): ?string
    {
        return $request->getHeaderLine('Other-Target') ?: null;
    }

    public function applyEffects(\Psr\Http\Message\ResponseInterface $response): \Psr\Http\Message\ResponseInterface
    {
        return $response->withHeader('Other-Effects', 'applied');
    }

    public function assetTag(): string
    {
        return '';
    }

    public function isHistoryRestore(ServerRequestInterface $request): bool
    {
        return false;
    }

    public function varyHeaders(): array
    {
        return ['Other-Request', 'Other-Target'];
    }

    public function navigate(\Psr\Http\Message\ResponseInterface $response, ?string $url): \Psr\Http\Message\ResponseInterface
    {
        return $response->withHeader('Other-Location', $url ?? 'reload');
    }

    public function announceNonce(\Psr\Http\Message\ResponseInterface $response, string $nonce): \Psr\Http\Message\ResponseInterface
    {
        return $response;
    }

    public function nonceHeaders(): array
    {
        return [];
    }

    public function pageNonce(ServerRequestInterface $request): ?string
    {
        return $request->getHeaderLine('Other-Nonce') ?: null;
    }
}
