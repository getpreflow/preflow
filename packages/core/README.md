# Preflow Core

Foundation package for the Preflow framework. Provides the DI container, config, middleware pipeline, error handling, kernel, and application bootstrap.

## Installation

```bash
composer require preflow/core
```

Requires PHP 8.4+.

## What's included

| Component | Description |
|---|---|
| `Container` | PSR-11 container with autowiring and attribute injection |
| `Config` | Dot-notation PHP array config |
| `MiddlewarePipeline` | PSR-15 middleware stack |
| `ErrorHandler` | Dev (rich HTML) / prod (the app's `app/pages/_errors/`, else minimal) error pages |
| `Kernel` | Dual-mode (Component/Action) request dispatcher |
| `Application` | Bootstrap entry point |
| `CsrfMiddleware` | CSRF check on every unsafe request (origin, session or stateless token), `#[CsrfExempt]`, expired-session handling |
| HTTP exceptions | `NotFoundHttpException`, `ForbiddenHttpException`, `UnauthorizedHttpException` |
| `NonPublicPaths` | Path prefixes that are not public pages (admin, member area, private files), for features that treat unknown addresses as pages |
| `SafeReturnPath` | Whether a "next" / "return to" value is a safe path on this site under allowed prefixes |
| `Http\ContentSecurityPolicy` (0.82) | Reads a policy someone else made: `parse(...$values)` (comma-separated lists, first directive of a name wins), `ofResponse($response)` (enforced, else Report-Only, else null), `policies()`, `nonceFor('script'\|'style')` (`-src-elem`, then `-src`, then `default-src`; the nonce every restricting policy allows, else null). It does not build one: `SecurityHeadersMiddleware` does |
| `Version` (0.75) | Installed package versions from Composer: `Version::installed('preflow/folio')` ("0.75.0", no "v"; null when not installed), `Version::label()` ("0.75.0"; "dev · 01c613d" for a VCS branch or a package the root replaces; plain "dev" for a path repository, whose reference is no commit) |
| Route contracts | `Route`, `RouteMode`, `RouterInterface`, `ConfiguredMiddleware` (route middleware with arguments) |

## API

### Container

```php
// Bind an interface to a concrete class (transient)
$container->bind(CacheInterface::class, RedisCache::class);

// Bind as singleton (binding it again later replaces an instance already resolved)
$container->singleton(LoggerInterface::class, FileLogger::class);

// Or mark a class: shared from its first autowired get(), whoever asks first
#[\Preflow\Core\Container\Attributes\Singleton]
final class Registry {}

// Register a pre-built instance
$container->instance(Config::class, $config);

// Resolve (autowires constructor dependencies)
$service = $container->get(MyService::class);

// Instantiate with parameter overrides
$obj = $container->make(MyService::class, ['timeout' => 30]);
```

`make()` builds a new object of a class (an instance registered for it is not reused): the given
parameters, by name, win over autowiring, `#[Config]` and `#[Env]`; the rest is resolved as `get()`
would. An id bound to a class (`bind(Contract::class, Impl::class)`) passes them on to that class;
a factory closure gets them as its second argument, and one that takes no second parameter
throws a `ContainerException` rather than drop them (as does an instance registered under a
name that is no class).
A constructor parameter with a default value takes that default when the container cannot build its type (an unbound interface, an abstract class, `\Closure`); a bound type or a buildable class is still injected.
Route middleware with arguments (`MiddlewareWith`, see `preflow/routing`) is built this way.

### Attribute injection

```php
use Preflow\Core\Container\Attributes\Config;
use Preflow\Core\Container\Attributes\Env;

final class Mailer
{
    public function __construct(
        #[Config('mail.from')]
        private string $fromAddress,

        #[Config('mail.driver', default: 'smtp')]
        private string $driver,

        #[Env('MAIL_HOST')]
        private string $host,

        #[Env('MAIL_PORT', default: '587')]
        private string $port,
    ) {}
}
```

`#[Config('key')]` reads from the registered `Config` instance using dot notation. `#[Env('NAME')]` reads from `getenv()`. Both support a `default`.

### Config

```php
$config = new Config([
    'app' => ['name' => 'MyApp', 'debug' => false],
    'db'  => ['host' => 'localhost'],
]);

$config->get('app.name');          // 'MyApp'
$config->get('missing', 'fallback'); // 'fallback'
$config->has('db.host');           // true
$config->set('app.debug', true);
$config->all();                    // full array
```

### Your own config files

`Config` holds the keys of `config/app.php` as `app.*`, plus `image` and `view` when those files exist. Every other `config/<name>.php` belongs to the package that reads it. Your own file is read with `Application::configFile('<name>')`: it returns the file's array, or `null` when there is no such file. The file is loaded once per application, and with a [boot manifest](#boot-manifest-preflow-optimize) it comes from the manifest.

To use it as `#[Config('<name>.key')]` or `Config::get()`, put it into `Config` in a provider's `register()`:

```php
use Preflow\Core\Application;
use Preflow\Core\Config\Config;
use Preflow\Core\Container\Container;

public function register(Container $container): void
{
    $app = $container->get(Application::class);
    $container->get(Config::class)->set('alerts', $app->configFile('alerts') ?? []);
}
```

After that `#[Config('alerts.from')]` resolves, with or without a boot manifest.

### ServiceProvider

```php
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;

final class CacheServiceProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(CacheInterface::class, RedisCache::class);
    }

    public function boot(Container $container): void
    {
        // Runs after all providers are registered
        $container->get(CacheInterface::class)->connect();
    }
}

$app->registerProvider(new CacheServiceProvider());
```

### Middleware

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AuthMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        if (!$request->hasHeader('Authorization')) {
            return new Response(401);
        }

        return $handler->handle($request);
    }
}

$app->addMiddleware(new AuthMiddleware());
```

A render the app makes of itself (the SEO audit, GEO's Markdown views and `llms-full.txt`, page-cache
rebuilds and verify renders, previews) is an internal render: since 0.81 it runs through
`Application::render()` in a render frame and a context of its own (see "Render context" below).
It renders as an anonymous visitor (nobody signed in, no session, no visitor cookies or
superglobals, the site's default locale, the public texts, published content), writes no data (each
write is skipped and listed), sends no mail (`sendLater()`, `send()` and `Mailer::send()` alike), and
cannot see or take what the request around it queued or collected. Middleware that has a side
effect outside the data layer (a call to another service, a file) asks
`Contexts::current()->purpose->leavesNoTrace()`; `InternalRender::is($request)` (since 0.54) gives the
same answer.

### Path scopes (`config/scopes.php`, 0.104)

Some apps put a whole part of the site under a prefix that says which tenant or workspace the
visitor is in: `/t/acme/board`, `/t/globex/board`. Every page, form and API route under it must
first work out that tenant (and refuse an unknown one). Without help you repeat that middleware on
every route, and the component calls the pages make (`hx-post` to `/--component/...`) do not know
the prefix at all: they would run without the tenant, or not at all.

A **path scope** names the prefix once, with the middleware that works out what it means:

```php
// config/scopes.php
return [
    '/t/{tenant}' => [App\Http\TenantMiddleware::class],
];
```

A request whose path starts with `/t/` followed by one segment is under the scope. The kernel then:

- puts the placeholder on the request as an attribute (`$request->getAttribute('tenant')`);
- records the prefix (`/t/acme`) on the render context (`Contexts::current()->request->scopePrefix`);
- runs the scope's middleware after the global pipeline (CSRF, session, locale) and before the
  route's own middleware.

The middleware is a list of class names, or `new MiddlewareWith(Class::class, label: 'x')` when it
takes arguments (the same as route middleware). Scopes are tried in file order and the first match wins, so list a longer pattern
(`/t/{tenant}/p/{project}`) before a shorter one (`/t/{tenant}`). A
pattern is literal segments and whole-segment `{name}` placeholders (`/w/{workspace}/p/{project}`),
without a trailing `/`; a bad file is refused at boot, naming `config/scopes.php`. No file changes
nothing.

Component calls follow the page. The component URLs a page writes carry the prefix after the
locale prefix (`/de/t/acme/--component/...`), the call goes through the scope's middleware, and the
endpoint itself sees its usual path (`/--component/...`). A component call under a prefix that no
scope matches is a 404 from the kernel.

Three things to know:

- **Placeholder names are request attributes**, so a placeholder can overwrite an attribute that
  middleware set earlier (`locale`, say). Pick names that do not clash.
- **A page served from the page cache skips the scope's middleware**, just as it skips route
  middleware: only public-default renders are stored, and a hit does not run the app. A scope
  that only works out a value (the tenant) is fine. A scope that refuses by IP or
  header is not: a visitor the middleware would refuse can still be handed a stored page. Do that
  check at the web server, or leave the page cache off for such a site (see "Page cache").
  A scope middleware that adds a facet which is not a public default (`isPublicDefault(): false`,
  like the `TenantFacet` above) keeps every page under the scope out of the page cache, so those
  pages are never served without the middleware.
- A `Kernel` built with scopes needs a render frame (it narrows the frame's context); the
  application's own boot always has one.

### Values a middleware works out (0.104)

A scope's middleware (or any middleware) often learns something every component below it needs:
which tenant, which plan. Pass it down the render context, not through globals: add a facet with
`Contexts::narrow()`. A facet is a small value object of your own; the context carries it, and
cache keys follow `memoKey()`.

```php
final readonly class TenantFacet implements Facet
{
    public function __construct(public string $tenant) {}
    public function isPublicDefault(): bool { return false; }
    public function memoKey(): string { return 'tenant:' . $this->tenant; }
}

// in the scope's middleware
Contexts::narrow(static fn (RenderContext $ctx) => $ctx->with(new TenantFacet($tenant)));

// in a component, in mount() or in an action
$tenant = Contexts::current()->get(TenantFacet::class)?->tenant;
```

This reaches the components on the page and the component's action calls alike, because a call
under the scope runs through the same middleware. For an ordinary page you write none of this:
read `$request->getAttribute('tenant')` where you have the request, and use a facet when a
component, a data query or a cache key further down needs the value.

One sentence to remember: a path scope says what a prefix means once, and everything under it,
component calls included, gets that meaning.

### Application bootstrap

```php
$app = Application::create([
    'app' => [
        'name'  => 'MyApp',
        'debug' => (bool) getenv('APP_DEBUG'),
    ],
]);

$app->registerProvider(new CacheServiceProvider());
$app->addMiddleware(new AuthMiddleware());
$app->setRouter($router);
$app->setActionDispatcher($dispatcher);
$app->setComponentRenderer($renderer);

$app->boot();

$response = $app->handle($request);
```

`Application::create($basePath, ?bool $console = null)` decides whether the app answers requests
or runs commands from `runningInConsole()`, not from the PHP SAPI: with `$console` left out it is
`PHP_SAPI === 'cli'`; pass `false` to boot a web app from a script, and the failure guard that turns a crash while booting into a 500 error page is installed
then. Before 0.85 that decision followed the SAPI.

**A provider that does not exist.** A class in `config/providers.php` that cannot be found (a typo,
or a package that is not installed) used to be skipped without a word. Now, with `app.debug` on,
boot throws a `RuntimeException` that names the class and `config/providers.php`. In production the
site keeps running and logs one error line with the same text.

`boot()` selects the error renderer based on `app.debug`, boots all providers, and wires the kernel. `handle()` runs the middleware pipeline and dispatches to the matched route.

**Work that only some requests need.** A provider can leave setup out of boot and do it on the
first request that needs it:

```php
public function boot(Container $container): void
{
    $app = $container->get(Application::class);
    if ($app->runningInConsole()) {
        // Commands handle no request: set up once every provider booted.
        $app->onProvidersBooted(fn () => $this->setUpAdmin($container));
        return;
    }
    $app->onRequest(function (ServerRequestInterface $request) use ($container): void {
        if (str_starts_with($request->getUri()->getPath(), '/admin/')) {
            $this->setUpAdmin($container);  // make it idempotent: it runs on every such request
        }
    });
}
```

- `onRequest(\Closure $hook)` calls the hook with every request `handle()` receives, before any
  middleware and before routing, with the raw path (locale prefix still on). Hooks run in the
  order added. A hook that throws fails that request like a boot error (no error page), so a
  setup that can fail should only mark itself done once it has succeeded. Folio sets up its
  whole admin this way.
- `onProvidersBooted(\Closure $hook)` calls the hook once during `boot()`, after every
  provider's `boot()` and once the user providers of `config/auth.php` are built, so a setup may
  rely on what a provider listed after its own defines in `boot()` (rbac's `staff` type, which a
  record provider needs). Hooks run in the order added; one added later runs at once (since 0.69.1).
- `runningInConsole()` is true under the CLI and phpdbg (`PHP_SAPI`); `php -S` counts as web.
  Tests that stand in for web requests call `setRunningInConsole(false)` before `boot()`.
- `Container::resolved(string $id)` tells whether a shared instance exists already (set with
  `instance()`, or a singleton built by an earlier `get()`), without building it. Tests use it to
  check that a request left a lazy service alone.

Admin routes added later in this way go in front of a catch-all with
`RouteCollection::insertBefore($anchor, $entries)` (preflow/routing).

### Render context (0.81)

Every render runs under one immutable `Preflow\Core\Context\RenderContext`: who is looking, in
which language, what it may read, write and send, and what time it is. What a render collects
lives in a `RenderFrame` of its own, so nothing one render collects reaches another. An internal
render (the SEO audit, GEO's Markdown, a page-cache rebuild or verify, a preview, a mail, a PDF)
gets its own context and frame and cannot see the visitor who asked for it.

**The values** (each a public property; derive a changed copy with the methods):

| Value | What | Derive |
|---|---|---|
| `viewer` (`Viewer`) | who is looking: anonymous, signed-in identities per guard, or a role view | `asVisitor()`, `as(Viewer)`, `asRole(RoleView)` |
| `locale`, `surface` (`Surface`) | the content language; public texts or the admin's (its UI locale, overrides on or off) | `in('de')`, `public()`, `admin('de', overrides: true)` |
| `reads` (`ReadMode`) | published content or working copies | `published()`, `workingCopies()` |
| `purpose` (`Purpose`) | Visit, Fragment, Audit, Geo, Rebuild, Verify, Preview, Console, Job, Mail, Pdf, Test | `because(Purpose::Audit)` |
| `outbox` (`OutboxPolicy`) | mail and other queued effects: Deliver, Discard or Capture | `delivering()`, `discarding()`, `capturing()` |
| `writes` (`WritePolicy`) | data writes: Allow, Skip (skipped and reported) or Refuse (`WritesRefused`, answered 403) | `skippingWrites()`, `refusingWrites()` |
| `site` (`Site`), `clock` (PSR-20), `now` | the origin and locales; the clock and the time the context was made | `at($dateTime)` (frozen), `withClock($clock)` |
| `request` (`?RequestContext`) | the request part (path, method, the locale prefix its URL carried) | `for($request)`, `prefixed('/de')` |
| `extensions` (`Facet`s) | a package's own values (a preview grant, say), part of `memoKey()` | `with($facet)`, `without($class)`, `get($class)`; a preview's stand-ins: `standingIn($type, $id, $record)` (below) |

`memoKey()` is the context as a cache key (locale, read mode, viewer, surface and facets): key a
memo by it and two renders that would see different data never share an entry.

**Where a context starts.** `Application::handle()`/`run()` build one per request
(`RenderContext::fromRequest()`), the console one per command (`RenderContext::console()`),
`Application::render()` takes the one you give it, `RenderContext::internal(Purpose, $site, $clock,
$path)` builds a visitor's for an internal render, and tests use `ContextFactory::forTest()`
(preflow/testing).

**Reading it.** `Contexts::current()` is the context of the render that runs now; outside every
render it throws `NoRenderContext`. `Contexts::clock()` is its clock. `Contexts::peek()` returns
null outside a render, for the few services that have a documented answer there (a shutdown
function, a script without a frame). Read the context when you need it: a service never keeps one
in a property (the architecture guard enforces it), and superglobals are not part of the contract
(`Contexts::current()->request`). Logging a context: `json_encode()`, `serialize()` and
`var_dump()` give a form without secrets; `var_export()` and an `(array)` cast reach the request
(cookies included) and are not safe.

**Changing it:**

| Call | What |
|---|---|
| `Contexts::run($ctx, fn () => …)` | a new frame under `$ctx` (what the edges and `render()` use) |
| `Contexts::part($ctx, fn () => …)` | a new frame whose output is part of the caller's (a PDF shown in a page, an in-process sub-request). `RenderFrame::partOf()` names the caller's frame, so what belongs to the output as a whole (page-cache recording, the CSP nonce) joins it from a `Contexts::onEnter()` hook; a collector of your own registers its hook. Throws `NoRenderContext` outside a render |
| `Contexts::narrow(fn ($c) => $c->in('de'))` | the rest of the current frame (the locale middleware, sign-in) |
| `Contexts::within($ctx, fn () => …)` | the same frame under `$ctx` until `fn` returns, also when it throws |

A context whose viewer is a role view always keeps writes at Skip and mail at Capture: no later
derivation can loosen it, and `within()` cannot start one (render it with `render()` instead).
In a tight loop over languages, reuse one context per language
(`$byLocale[$l] ??= Contexts::current()->in($l)`): building a context costs about a microsecond.

**The frame.** Assets, SEO meta, GEO capture, page-cache tags, the CSP nonce, queued cookies and
mail, after-response work and response headers (`ResponseHeaderHints`, template function
`response_header()`) live in the current `RenderFrame`. A package keeps per-render state in a frame
slot: `Contexts::frame()->slot(MyState::class, fn () => new MyState())`, or
`Contexts::slot(MyState::class, fn () => new MyState()) ?? $this->own` for a service that keeps its
own state outside every render (`Contexts::slot()` is null there).
`Contexts::reset()` (tests only) closes every frame and forgets every hook packages registered at
boot, so a long-running worker that calls it boots the app again before the next render.

**Rendering for yourself: `Application::render($ctx, $request): RenderResult`.** Renders the request
through the whole app (middleware, routing, layout) under `$ctx`, in a frame of its own; the frame
around it is untouched. `RenderResult` has the `response`, what was `captured` instead of sent
(`wouldSend('notify')`), the `skippedWrites` (`wouldWrite()`) and the `failure` when the response is
the error page.

**Writes and the outbox.** Every `DataManager` write asks `Writes::allowed()` first. Under Skip the
write is recorded and the method returns as if it had written (`insert()` returns, `insertIgnoring()`
gives true, a transaction runs its closure), so the code around it takes the path a real visit takes.
Three are not "as if written": raw `execute()` returns 0, `incrementIn()` returns the stored, unincremented
value, and a delete returns nothing.
Under Refuse it throws `WritesRefused` (403 "This preview does not change data."); log-kind writes
(redirect hits) are skipped instead. Writes that account for real spending (AI usage and limits)
run under every policy. Code that writes elsewhere (files, another service) asks first:
`if (Writes::allowed('my-store', 'exports', $id, 'file')) { … }`, or reads `Writes::policy()` without
recording anything. Mail goes through notify, which follows the outbox policy: under Capture it is
listed in the result, under Discard dropped, and a visitor's request sends what it queued after the
response (also when it failed).

**View as a role.** `$ctx->asRole(new RoleView('member', ['gold']))` renders as someone with those
roles, without an account: nobody is signed in as a real user, writes are skipped and mail is
captured. Permission checks ask the resolver's optional `Preflow\Auth\Access\AllowsRoles` (rbac and
roles implement it); a resolver without it grants a role view nothing.

**Whole-page preview: `Application::preview($from, $path, $locale, ?RoleView $as = null,
?$staffRequest = null, array $requires = [])`.** A GET of `$path` through the whole app, as an
anonymous visitor (or `$as`) on the public surface in `$locale`, reading working copies, with writes
skipped and mail captured, purpose Preview (the page cache neither serves nor stores it). Answer
with the result's own response: its CSP holds the nonce of its inline scripts. With
`$staffRequest` (the signed-in staff member's request, with a session) and `$requires` (the
permissions you checked them for; with `$as`, `PreviewGate::VIEW_AS` = `site.view_as` among them),
the page's later requests get a preview token (below) and render as the preview too.

**Without Folio.** A site's own admin, or a script, renders a page as a role and previews working
copies with core calls only:

```php
use Nyholm\Psr7\ServerRequest;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\RoleView;
use Preflow\Core\Context\SystemClock;

// A script has no request: give it a frame. In a controller the request's frame is there already.
Contexts::run(RenderContext::console($app->site(), new SystemClock()), function () use ($app): void {
    // /pricing as a member with the role "gold" would see it, published content
    $request = new ServerRequest('GET', rtrim($app->site()->origin, '/') . '/pricing');
    $asGold = Contexts::current()
        ->asRole(new RoleView('member', ['gold']))
        ->public()->in('en')
        ->because(Purpose::Preview)
        ->for($request)->prefixed('');
    $result = $app->render($asGold, $request);
    echo $result->response->getStatusCode(), ' would write ', $result->wouldWrite(), "\n";

    // the same page with the working copies, as it will look once they are published
    $preview = $app->preview(Contexts::current(), '/pricing', 'en');
    echo $preview->wouldSend('notify'), " mails it would send\n";
});

// In your admin's controller (a staff member signed in, checked for page.edit and site.view_as):
$result = $app->preview(Contexts::current(), '/pricing', 'en', new RoleView('member', ['gold']),
    staffRequest: $request, requires: ['page.edit', 'site.view_as']);
return $result->response;
```

**Previewing a record that is not saved yet: stand-ins (0.103).** A form wants to show the page
with what the editor typed, before anything is saved. `standingIn($type, $id, $record)` gives a
preview context a stand-in: while that context runs, every read of `$type` `$id` by type and id
(`DataManager::findType()`, `LiveContent::find()`, so also Folio's singletons) returns
`$record` instead of the stored record. `$record` is a `DynamicRecord` of `$type`; anything else is
refused with a `LogicException` when it is read.

```php
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;

// $draft: a DynamicRecord of "site" built from the form's values (nothing saved)
$preview = Contexts::current()->asVisitor()->public()->in('en')->workingCopies()
    ->capturing()->skippingWrites()->because(Purpose::Preview)
    ->standingIn('site', 'site', $draft);

$html = Contexts::within($preview, fn (): string => $engine->render('home', []));
// here, and in every other render, "site" reads what is stored again
```

Three rules keep a stand-in from reaching anything but its preview:

- Only a preview carries one. `standingIn()` on a context whose purpose is not `Purpose::Preview`
  throws a `LogicException`, and so does `because()` with another purpose afterwards.
- It ends with its context. The stand-ins are a facet (`StandIns`): they give the context a memo
  key of its own (a memo filled by a normal render never answers the preview, and the other way
  round), they are never the public default (the page cache neither stores nor serves the
  render), and `serialize()` leaves them out, so no record reaches a log.
- It answers a find, nothing else. Lists and queries (`queryType()`, `LiveContent::query()`) read
  the stored rows, and so do `findIn()` (a definition built in code: the checks before a write,
  the publish state) and `LiveContent::findWorkingCopy()` (the record as it was written). Every
  storage driver gives the same answer: the stand-in is read before the driver is asked.

**Upgrading from 0.80**: the setters 0.81 deprecated (`Translator::setLocale()`, `AuthManager::setUser()`,
`LiveContent::showWorkingCopies()`, …) are removed in 0.83; use `narrow()` for "from here on" and
`within()` for set-and-restore. `Translator::setLocale('de')`
becomes `Contexts::narrow(fn ($c) => $c->in('de'))` on the public surface; on the admin surface
(`$c->surface->admin`) it sets the admin's texts, so it becomes
`Contexts::narrow(fn ($c) => $c->admin('de', $c->surface->overrides))`, the exact equivalent (plain
`admin('de')` turns the overrides on), not `in('de')`, which changes the content locale only. The ROADMAP lists every change.

### JsonBodyMiddleware

Automatically decodes `application/json` request bodies into `getParsedBody()`. No manual `json_decode` needed in controllers.

```php
use Preflow\Core\Http\Middleware\JsonBodyMiddleware;

$app->addMiddleware(new JsonBodyMiddleware());

// In a controller:
$data = $request->getParsedBody(); // already a decoded array
```

### Flash messages

`FlashType` enum covers the four standard severity levels. Helper functions write and read flash messages via the session.

```php
use Preflow\Core\Flash\FlashType;

flashSuccess('Post saved.');
flashError('Validation failed.');
flashInfo('Changes are pending review.');
flashWarning('Disk space is low.');

// In a controller or template resolver:
$flashes = getFlashes(); // ['success' => ['Post saved.'], ...]
```

Template helpers `flash('success')` and `flash('error')` read a single message for a given type.

`getFlash()` reads the previous request's message first: that is the one the page shows now. To know
whether code in *this* request already left a message (a save hook said "Invitation sent", so the
controller should not add "Saved."), ask the session's `currentFlash($key)`. It is the optional
interface `Http\Session\CurrentFlashes` (since 0.102), which the core's sessions implement:

```php
if ($session instanceof CurrentFlashes && $session->currentFlash('success') === null) {
    $session->flash('success', 'Saved.');
}
```

### Request context in page templates

Page templates rendered through the Component kernel receive a `request` variable with commonly needed values.

```twig
{{ request.path }}       {# /blog/hello-world #}
{{ request.method }}     {# GET #}
{{ request.isFragment }} {# a hypermedia client (the app's driver) asked for a fragment #}
{{ request.isHtmx }}     {# a client sent it at all, history restores too (older name, any driver) #}
{{ request.query.page }} {# query string parameter #}
```

### Hypermedia clients (`HypermediaProtocol`, 0.65)

Core never reads a client library's headers itself. `Preflow\Core\Http\Hypermedia\HypermediaProtocol`
says what core needs to know about a client (htmx, Datastar…), and `HypermediaProtocols` (bound in
the container, and the request attribute `HypermediaProtocols::class` on every request `handle()`
passes on) holds the app's: the app's hypermedia driver first (`config/app.php` `hypermedia`,
htmx by default; `Preflow\Htmx\HypermediaDriver` extends the interface), then those packages add
for their own screens (Folio's admin ships htmx). `for($request)` finds the client that sent a
request.

| Method | Used by |
|---|---|
| `isFragmentRequest($request)` | AuthMiddleware, the expired-session answer, the page cache, GEO, `request.isHtmx` |
| `isHistoryRestore($request)` | the page cache (a restore is served the full page, never stored), `request.isFragment` |
| `fragmentTarget($request)` | the component endpoint (a fragment without the wrapper) |
| `varyHeaders()` | the page cache key and the `Vary` names a stored response may use |
| `navigate($response, ?$url)` | AuthMiddleware (to the login), the expired-session answer (reload), `MembersView::navigate()` |
| `announceNonce($response, $nonce)`, `nonceHeaders()` | SecurityHeadersMiddleware (htmx: `HX-Nonce`); the page cache never stores those headers, a 304 drops them |
| `ownedHeaders()` (0.81, optional interface `OwnsResponseHeaders`) | `ResponseHeaderHints`: a page or component may not set the headers a client owns (htmx: `HX-*`; a trailing `*` is a prefix), nor its nonce headers. A client without the interface gets only its nonce headers reserved |
| `pageNonce($request)` | `handle()`: a client that sends its page's CSP nonce back is answered with it (`NonceGenerator::adoptInFrame()`, for that request's frame), so the scripts and styles the response puts into the page pass the page's policy |

Since 0.86 the same namespace holds the optional `Preflow\Core\Http\Hypermedia\DrivesComponentActions`
(with `ActionCall` and `ActionOptions`), next to `Preflow\Htmx\HypermediaDriver` (which is
unchanged): a client that writes the short action calls from neutral options and carries a
component's state with each action. What a driver implements, and the request fields every driver
shares (`_state[<componentId>]`, `_values`, `_region`, and since 0.88 `_component_token`,
`ActionCall::TOKEN_FIELD`), are in preflow/htmx's README.
Since 0.88 an `ActionCall` also has its token apart: `token` (the signed token its `url` carries)
and `endpointUrl` (the `url` without it, any other parameter kept), both set or both null. A driver
can send the token in the request body (as `_component_token`, `ActionCall::TOKEN_FIELD`, which the component endpoint reads after the URL's `token`) instead of the URL; `url` still has it, so a driver written
before 0.88 works unchanged.

Every HTML answer says `Vary` for the client's request headers (`varyHeaders()`; added by `SecurityHeadersMiddleware`). `Preflow\Core\Http\Vary::add($response, ...$names)` (0.84) is the one `Vary` merge: names already there stay, each is listed once (case-insensitive), several lines become one, and `Vary: *` is left alone. Use it when your own middleware varies a response.

The configured driver (`hypermedia` other than htmx) is built eagerly at the end of the boot, right
after the service providers (also on the CLI), so its constructor may only depend on services bound
by then; a driver that can't be built stops the boot.

With htmx (every built-in path) the behaviour is what it was: core adds the header-only htmx
client at the start of the boot whenever preflow/htmx is installed and `hypermedia` is htmx, so
an app without components or a template engine still treats htmx requests as such. An app on
another driver gets its driver's answers everywhere; a stray `HX-Request` header makes no
fragment for it (unless a package added htmx, as Folio does for its admin), though the default
`vary_headers` still keep such a request's cache key apart. An app without preflow/htmx has no
client: no request is a fragment for core (the default `vary_headers` keep the keys apart).

`pageNonce()` is untrusted client input: core takes it from a fragment request only (not a plain
request or a history restore), a base64 value of 22+ characters, for that request only (released
before after-response work), and the page cache never stores the response (`refused:page-nonce`).
A driver reads the page's nonce client-side (`script.nonce`) and never prints it into the page.

### config/middleware.php

Place a `config/middleware.php` file in your application root and return an array of middleware class names. The kernel loads it automatically — no manual `$app->addMiddleware()` calls needed for global middleware.

```php
// config/middleware.php
return [
    Preflow\Core\Http\Middleware\JsonBodyMiddleware::class,
    App\Http\Middleware\LocaleMiddleware::class,
];
```

### Locale URLs: `Http\LocaleUrls` (0.78)

`Preflow\Core\Http\LocaleUrls` is the one rule for locale prefixes in URLs. Core builds it at boot
from `config/i18n.php` (`available`, `default`, `url_strategy`, `prefix_default`, `redirect_bare`, `home_slash`;
a single `app.locale` without the file) and binds it for every site, with or without preflow/i18n,
before any provider registers. `prefix($locale)` gives `/de`, `''` for the default locale unless
`prefixDefault`, and `''` with `url_strategy` `none` or for an unknown locale; `path($locale,
$path)` gives the full path (`/en` for the default locale's home with `prefix_default`; `/en/` and `/de/` with `home_slash`,
since 0.78.2, which leaves the unprefixed default's `/` alone). `isHome($path)` says whether a path
is a locale root in that configured form. The locale
middleware (preflow/i18n), `locale_url()`, redirects, the SEO tags, sitemap and llms.txt URLs,
Folio's page addresses and members' links all ask it, so a site changes its URLs in one place.
The page cache keys a page by the URL as asked, so `/en/about` and a bare `/about` are kept
apart. A wrong value stops the boot. With `redirect_bare` the middleware asks whether a page
answers at a bare path through `Preflow\Core\Routing\PageExists` (`exists(locale, path)`), looked
up under the ids `Preflow\Core\Routing\PageLookups` lists (core's `PageExists` first, then what
packages `add()`, then a router that implements the contract); see preflow/i18n, "Language
redirect and the remembered choice".

### Throttle

`Preflow\Core\Throttle\Throttle` limits attempts (a login, a form, a code guess) in fixed
windows. It is bound when `config/data.php` exists, stores through the `DataManager` in the
table `preflow_throttle` (created by `preflow migrate`), and is keyed by `app.key`. It stores on
the `throttle` storage alias when `config/data.php` defines one, otherwise on the default
driver.
`client()` throws a `RuntimeException` while `app.key` is empty or the default key: a hash
salted with a public key could be brute-forced back to the IP.

```php
$throttle = $container->get(\Preflow\Core\Throttle\Throttle::class);
$client = $throttle->client($request);                    // salted hash, never the IP

if ($throttle->tooMany('login', $client, max: 5, windowSeconds: 600)) {
    // answer 429
}
$throttle->hit('login', $client, windowSeconds: 600);     // after a failed attempt
$throttle->clear('login', $client);                       // after a success
```

- **Atomic hits.** Concurrent requests never lose a hit. `hit()` counts through
  `DataManager::incrementIn()` with a `CounterReset` that restarts an expired window: on SQL one
  upsert, on the JSON driver the type's own lock (no lock directory since 0.78; the
  constructor's `$lockDir` is ignored). On a third-party storage without `AtomicCounters` it is
  a read and a write, under the type's lock when the storage has `ExclusiveWrites`.
  The limit itself is still a fixed window, so a burst at a window's edge can double.
- **Windows must be much shorter than a day.** The client hash rotates at 00:00 UTC, so a
  window spanning midnight starts over.
- **No raw IP is stored**, only an HMAC of `REMOTE_ADDR` (forwarded headers are ignored).
  IPv6 clients count by their /64 prefix, since one subscriber usually holds a whole /64.
  Without a `REMOTE_ADDR` (CLI, tests) all requests are one `unknown` client; it never throws.
- **Rows go when their window ends (0.78).** Each row stores when its window ends
  (`expires_at`, set by `hit()`), and `prune()` deletes the rows whose window has ended (rows
  from before 0.78, without `expires_at`, two days after their window started, as before). The
  first hit that starts a window runs it (once per request), and `tooMany()`/`retryAfter()` delete
  an ended row they find. A quiet site keeps a row until the next request that counts: when a
  page promises a retention ("kept for one hour"), run `php preflow throttle:prune` from cron
  as well. **The bound:** a row lives at most its window plus the prune interval. An expired row
  never counts (`hit()` restarts an ended window, `tooMany()` ignores it), so the bound is about
  privacy and size, not correctness. `hit()` already prunes, so calling `prune()` on every
  request is unneeded. For a bound under a minute use one cron line with `--every`
  (since 0.79.0): `* * * * * cd /path/to/site/current && php preflow throttle:prune --every=30`.
  `prune(olderThanSeconds: …)` deletes by window start instead, ended
  or not, and returns how many. `definition()` is the rows' type (for reading them in tests).

### Activity log (0.77)

`Preflow\Core\Activity\ActivityLog` is what happened to the site's content, newest first: who
saved, published, deleted or uploaded what, and when. Writers call `record()`, an admin reads
`recent()`:

```php
use Preflow\Core\Activity\{Activity, ActivityKind, ActivityLog};

$log = $container->get(ActivityLog::class);
$log->record(new Activity('page', $id, 'About us', ActivityKind::Saved, changed: ['title'], by: $userId));

$page = $log->recent(20, subjects: ['page', 'post']);    // ActivityPage: $items, $next
$more = $log->recent(20, ['page', 'post'], $page->next); // the next page; null on the last
$ada = $log->recent(20, null, null, by: $userId);        // what one person did
$people = $log->people(['page', 'post']);                // who did something, the latest first
```

- `Activity`: `subject` (a type key, `asset`, `redirect`), `id`, `title` (as it was at the time,
  so a deleted record still reads by name), `kind`, `changed` (field names), `by` (null: the
  system), `at` (DATE_ATOM; `''` lets the log set the time), `titleKey` (a translation key that
  names the subject instead: a reader shows it translated and falls back to `title`, e.g. a
  private file: title "Private file", key `media.activity.private_file`).
- `ActivityKind` (stored as lower-case strings): `Created`, `Saved`, `Published`, `Unpublished`,
  `Scheduled`, `Restored`, `Discarded`, `Deleted`, `Uploaded`, `Replaced`.
- `recent($limit, $subjects, $before)`: `$subjects` null is all, `[]` none; `$before` is the
  previous page's `next` cursor (opaque; an unreadable one reads from the start). Events recorded
  in between never make pages overlap or skip; a row that coalesces (a later save in the same
  editing session) moves to the top and so leaves the later pages.
  `$by` (0.77, with Folio's All activity) keeps one person's events, compared exactly.
- `people($subjects)`: each person who did something (`by`, the system's null left out), once,
  the one with the latest event first: a person filter's options.
- `prune(): int` applies the retention; it never runs while recording or reading. Run
  `php preflow activity:prune` nightly from cron (`members:prune` runs it too).
- `forget($subject, $id)` removes every event of a record (erasure for privacy) and clears the
  person (`by`) of every event where that id stands as the person. The members package calls it
  for a deleted account and everything deleted with it; publishing's `RecordDeleter` does the
  same for a type `PersonalTypes` names (Folio: the member type), so a staff delete of an
  account is erasure too.
- Core binds `NullActivityLog` (keeps nothing). With `config/data.php` the data layer binds its
  `StoredActivityLog` (see the data README). A provider may bind its own implementation.
- **A write never fails because of the log.** The framework's writers (publishing's
  `RecordWriter`, `RecordDeleter` and `Publisher`, media's `MediaLibrary`, Folio's redirects)
  catch what `record()` throws and log it as a warning (`Psr\Log\LoggerInterface`, when bound).
  Your own writers should do the same.
- `ActivityActors` (in the container) names the markers written as `by` where no person acted:
  `$actors->register('member-deletion', 'members.activity.account_deletion')` (a translation key
  or text) by the package that writes the marker; a reader asks `label($by)` before looking the
  value up as a user. members registers its account-deletion marker.
- `recent()` and `people()` check no permission: show a person only the subjects they may read.
- `Activity\LastChanges` (0.84, an optional capability of an `ActivityLog`, implemented by `StoredActivityLog`) answers when each of a type's records last changed. The change-date backfill reads it first.

### Sessions: the id comes from the request (0.105)

Until 0.105 the native session read the visitor's cookie from PHP's own `$_COOKIE` and sent its
cookie and its no-cache headers with PHP's `header()`. That works for one request in one process.
It goes wrong when one process serves many requests (a long-running server, a whole-request test
that runs several requests one after another): the second request is handed the first one's
session, because PHP keeps one session id for the whole process.

Now the session works with the request and the response it is given, the way the rest of core does:

| Question | Answer |
|---|---|
| Where does the session id come from? | The session cookie of the PSR-7 request (`getCookieParams()`), nowhere else. |
| Where does the session cookie go? | A `Set-Cookie` on the response, next to the cookies in the `CookieQueue`. |
| Where do the no-cache headers go? | `Http\ResponseHeaderDefaults`: the kernel adds them after the whole pipeline, and only the names the response doesn't have. A header the response sets itself wins. |
| What if a request has no cookie? | A new session. It never gets the session of the request before it. |

`SessionMiddleware` does the hand-off for a session that implements the optional interface
`Preflow\Core\Http\Session\RequestSession` (`NativeSession` does; `SessionInterface` is unchanged).
A session of your own that doesn't implement it is started with `start()` and sends its cookie its
own way, as before.

For a site you write none of this. The cookie has the same name, lifetime and attributes
(`path`, `domain`, `secure`, `HttpOnly`, `SameSite`) and the response has the same three no-cache
headers as before. Two things changed underneath: the session is no longer started at boot (a site
without `session.paths` starts it in the middleware, for each request), and PHP no longer rewrites
links with the session id (`use_trans_sid` is off).

A session store of your own (a database, Redis) only has to give `NativeSession` its handler as
usual; the cookie and the headers need nothing from it.

Remember: the request says who the visitor is, the response says what to remember. A request
without the cookie that starts a session never resumes the previous session's id or data. (In a
long-running process, a later request that starts no session can still see `$_SESSION` and
`isStarted()` of the one before: a known gap, tracked as a follow-up.)

### Cookie queue

`Preflow\Core\Http\CookieQueue` holds `Set-Cookie` values queued during a request, by the site
or by `preflow/auth` (remember-me cookies, whose tokens use the `auth` storage alias, else the
default: with a JSON default and the auth tables in SQLite, set `'auth' => 'sqlite'` in
`config/data.php`). Each render frame has its own queue. Since 0.81.1 every request's response
takes what its frame queued, with or without auth or a session: the Kernel applies the queue to
the route's response inside the pipeline, what middleware queued on the way out to the
pipeline's answer, and what is left to an error response, so a cookie is set once and never
lost. The page cache never stores a page whose render set a cookie or left one queued
(`pending()`, since 0.81.1: middleware inside the cache queued it after the route, verify's
second render, a rebuild): `X-Page-Cache-Skip: set-cookie`.

A render's response never sets its cookies (`Application::render()`: the response is the
caller's result), also when it fails. What a frame left queued when it closes is settled by its
outbox policy (since 0.82.0 for every frame; before, only for `render()`): a capturing frame
captures it (a preview: `RenderResult::wouldSend('cookies')`), a discarding one (an internal
render) drops it, and a delivering one hands it to the queue of the frame around it, whose
response sets it. A visit's error page still sets what the visit queued, such as a rotated
remember-me cookie, and since 0.82.0 also a cookie the route's response already carried when a
middleware further out threw. A request asked for in-process inside another one
(`Application::handle()` within a frame) sets its cookies on its own response, not on the outer
one, where its frame delivers; under a preview they are captured into the preview's result,
under an internal render dropped. `reachesResponse()` (since 0.82.0) is the rule: true for a
queue made with `new` (whoever holds it sets it) and outside every frame; inside a frame, when
it delivers and no render entry opened it. A `Kernel` given the frame-bound queue
(`CookieQueue::ofCurrentFrame()`) follows that rule by default, so another runtime only opens
its render frames with `Contexts::runRender()`; with a queue of its own and no
`setsQueuedCookies`, it sets the queue on the error response only, as before. `isFrameBound()`
(since 0.82.0) tells the two kinds apart. The settling at close is the frame slot's
`Preflow\Core\Context\SettlesOnClose` (since 0.82.0, optional): a slot of your own that holds
something a frame may leave behind implements it and hands what it settles to the parent frame. `isolated()` (since 0.75, deprecated
since 0.81) is removed in 0.83: a render in its own frame (`Application::render()`) starts with its
own cookies.

### Auth providers from config

Any class in `config/auth.php` `providers` (other than the two built-in ones) is built from
the container with its config entry as `config`. It is built lazily (`LazyUserProvider`) and
resolved at the end of `boot()`, after the service providers, so it may use services they
register (e.g. Folio's type catalog). A class that is not a `UserProviderInterface` throws at
boot.

### CSRF

`CsrfMiddleware` checks every `POST`, `PUT`, `PATCH` and `DELETE`, with or without a session.
`GET`, `HEAD` and `OPTIONS` are never checked. A form carries the token as the `_csrf_token`
field (`csrf_field()`), JavaScript as the `X-CSRF-Token` header (`csrf_token()`). Every request
that has a token (a session, or a real `app.key` for the stateless token) gets a
`Preflow\Core\Http\Csrf\CsrfToken` attribute, which packages that print `{{ csrf }}`
themselves (Folio, rbac, the form builder) read. Without a session and with an empty or the
built-in default `app.key` there is no attribute: code reading it must handle `null`. The
attribute is set once per request: after `SessionInterface::invalidate()` (a sign-in, a
sign-out) it still holds the removed token, so a page rendered in that same request takes
`CsrfToken::generate($session)` instead.

**Layer 1: the origin.** The first signal the browser sent decides:

1. `Sec-Fetch-Site`: `same-origin` passes; `same-site`, `cross-site` and `none` are refused
   (unless the `Origin` is one of `csrf.trusted_origins`).
2. else `Origin`: passes when it is the site's origin (`app.url`), the request's own scheme and
   host, or a trusted origin; `null` counts as no signal.
3. else `Referer`: the same comparison on its origin.
4. no signal at all: the token decides alone.

A refused origin is refused with any token. Behind a proxy that terminates TLS, set `app.url`
to the public address (`https://example.com`): the request itself then looks like
`http://…`, and only `app.url` tells the check which origin is the site's.

**Layer 2: the token.** Which one applies is decided by the request:

| The request | Check |
|---|---|
| no session; or a new session without its cookie, and no cookie at all or no session token (a public page; a browser that blocks cookies) | the origin passes (no token needed: such a request comes only from the site's own pages); or, when there is no origin signal, a valid stateless token and no cookie at all (with any cookie, such as a remember-me one, it is refused) |
| a live session | the origin does not refuse **and** the session's token matches; on a sign-in path a public page's valid stateless token with a passing origin also passes |
| a new session with its cookie (expired, or an old cookie) | a stateless token with a passing origin (a public page posting into a session path); a session token is the expired case below |
| a new session without its cookie, but other cookies and a session token | the expired case below (the browser dropped the session cookie and kept a remember-me cookie). A browser that keeps other cookies but never sends the session cookie (a `Secure` session cookie on a plain-http stage) gets this answer on every form but the sign-in ones |

A session that held a token is always checked on that token, also when the request came
without its cookie.

**Stateless token.** Pages without a session (sites with `auth.session.paths`) print a signed
token: HMAC-SHA256 with `app.key` over a 24-hour time slot, valid in the current and the
previous slot, so a page left open works for at least a day. It is not tied to the visitor (no
cookie, no address), so the page stays cacheable; it is only the fallback for browsers that
send no origin signal. With an empty `app.key` or the framework's built-in default key it is
never issued nor accepted (such requests are refused), and debug mode logs a warning: set
`app.key`.

**Not checked:**

- requests with an `Authorization` header and no cookie (API clients: nothing ambient to use);
- routes marked `#[CsrfExempt('why')]`, on a controller class (all its routes) or one route
  method. The reason is required:

```php
use Preflow\Core\Http\Csrf\CsrfExempt;
use Preflow\Routing\Attributes\Post;
use Preflow\Routing\Attributes\Route;

#[Route('/hooks')]
#[CsrfExempt('Stripe webhook, verified by its signature')]
final class StripeWebhookController
{
    #[Post('/stripe')]
    public function receive(ServerRequestInterface $request): ResponseInterface { /* … */ }
}
```

- path prefixes in `csrf.exempt`, only for routes that cannot carry the attribute (file
  routes in `app/pages`, paths outside the router).

To find the attribute the middleware matches the route of an unsafe request (once; the Kernel
dispatches that match instead of matching again). A middleware added later that rewrites the
URI of a POST therefore no longer changes which route runs: the Kernel dispatches the route
the CSRF check matched.

**Component calls (0.104).** A component action is a post like any other, so it is checked like
any other. Its signed token only says which action of which component runs; it is not tied to the
visitor, and the values a call sends are not signed. Before 0.104 `/--component/` was exempt, and
a forged post from another site was stopped only by the browser's SameSite cookies. Now the
hypermedia driver sends the CSRF token of the request that rendered the call, as the
`X-CSRF-Token` header (`ActionCall::CSRF_HEADER`), with every component call. htmx does it through
`hx-headers` on each call element, so the answer of an action carries the token for the next call
too, and a page from the page cache carries the token of each hit (the per-request value `csrf`).
Lazy parts and other `GET` calls are never checked.

**Upgrading to 0.104:** a hand-written post to `/--component/` must send `X-CSRF-Token` (or the site opts out below).

A hypermedia driver of your own must send `ActionCall::$csrfToken` as `X-CSRF-Token` with
every call it writes (see preflow/htmx, "A driver that runs component actions").

A site that cannot send the header yet (hand-written `hx-post` to a component URL, a client of its
own) can opt out for now. Listing the endpoint's prefix exempts every component call, also under a
locale or a scope prefix (`/de/--component/…`, `/t/acme/--component/…`):

```php
// config/csrf.php
return [
    'exempt' => ['/--component/'],
];
```

When a component post comes from a page whose session has expired, it gets the expired-session
answer below; htmx receives a `204` with `HX-Refresh: true` and reloads the page, which then shows
the "session had expired" warning.

**Config** (`config/csrf.php`, optional; a missing file means the defaults):

```php
return [
    'exempt' => [],          // path prefixes without a check; '/--component/' exempts every component call
    'trusted_origins' => [], // other origins allowed to post, e.g. 'https://stage.example.com'
    'sign_in_paths' => [],   // sign-in forms of the site; packages register their own
    'forget_input' => [],    // forms whose fields are never kept after an expired session (0.78)
    'forget_fields' => [],   // field names never kept, on any form (0.78)
];
```

Paths in `exempt`, `sign_in_paths` and `forget_input` are compared without the locale prefix
(`/de/login` is `/login`); sign-in paths match exactly (a trailing slash is ignored), exempt and
forget-input paths as prefixes of whole segments (`/hooks` covers `/hooks` and `/hooks/stripe`,
not `/hookshot`).

**Failures** are a 403, in one of two kinds:

- **`ForbiddenHttpException('CSRF check failed: …')`:** a refused origin, no token or a wrong
  one on a live session, or no origin signal and no valid stateless token (or cookies with it).
- **`Preflow\Core\Http\Csrf\CsrfSessionExpiredException`** (extends `ForbiddenHttpException`):
  the session expired and the request has no passing origin (see below).

#### Expired sessions

The session existed when the form was rendered, but not any more (it carries a session token
the new session cannot match). With a refused or missing origin it is the 403 above.
With a passing origin:

1. **Sign-in forms** pass, with the new session and its fresh token: the posted password is
   the proof, and login CSRF is stopped by the origin check. Folio registers
   `{folio path}/login`, members `{members path}/login` and `{members path}/register`; a site adds its own in
   `csrf.sign_in_paths`, a package in its provider:

   ```php
   $container->get(\Preflow\Core\Http\Csrf\CsrfSignInPaths::class)->add('/shop/login');
   ```

2. **Any other form:** the site's `ExpiredSessionHandler` answers first (below). Without one,
   or when it returns `null`, the framework's answer: the request is **not applied**. A form
   gets a 303 back to the page it came from (the `Referer` when its origin is `app.url` or the
   request's own, else `/`) with a `warning` flash ("Your session had expired. Please send the form again.",
   in en/de/fr/it, or the site's `csrf.session_expired` translation) and the posted fields kept
   as old input, so the form shows them again (`Preflow\Core\Http\OldInput`, read by
   validation's `old()`, the form builder and members; never kept: `_csrf_token`, fields whose
   name contains `password`, the fields `csrf.forget_fields` names, uploaded files, and nothing
   when the kept fields exceed 64 KB). A form that promises to store nothing (a contact form
   whose privacy note says so) lists its path in `csrf.forget_input`: it comes back with the
   warning and empty fields, so the visitor's text never sits in the session. htmx gets a 204 with `HX-Refresh: true`, a JSON
   client (`Accept: application/json`) a 409 `{"error":"session_expired"}`.

Nothing runs in the visitor's name: a remember-me cookie could sign them in again, so the data
waits for one more click from a page with a fresh token.

Site middleware runs inside the CSRF check, so it cannot catch these. To answer the expired
case your own way (keep a draft, send the visitor to the sign-in), bind a
`Preflow\Core\Http\Csrf\ExpiredSessionHandler` in a service provider. It gets the request
(with the new session as the `SessionInterface` attribute and its fresh `CsrfToken`) and
returns a response to send, or `null` for the framework's answer. It is called for the
expired case with a passing origin only, never for a sign-in path, a mismatch on a live
session, a missing token, safe methods or exempt routes.

```php
use Preflow\Core\Http\Csrf\ExpiredSessionHandler;
use Preflow\Core\Http\Session\SessionInterface;

final class KeepDraftOnExpiry implements ExpiredSessionHandler
{
    public function handle(ServerRequestInterface $request): ?ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (!preg_match('#^/account/posts/\d+/edit$#D', $path)) {
            return null; // the framework's answer
        }
        // Keep the values to PREFILL the form after sign-in; never save them from here.
        $request->getAttribute(SessionInterface::class)
            ->set('draft:' . $path, (array) $request->getParsedBody());

        return new Response(303, ['Location' => '/login?next=' . rawurlencode($path)]);
    }
}

// in a ServiceProvider::register()
$container->singleton(ExpiredSessionHandler::class, KeepDraftOnExpiry::class);
```

**Security rule:** the request is not verified as the visitor's. Never apply posted data from
an expired-session request (no save, no state change, no mail). At most keep it to prefill the
form after the visitor signs in again, and let them submit it once more with a valid token.
Drop `_csrf_token` and secrets before keeping anything.

#### Upgrading

Unsafe requests without a session were not checked before. A public POST endpoint called by a
server (a webhook, a payment provider, a cron job over HTTP) sends no origin signal and no
token, so it is now refused: mark its route `#[CsrfExempt('…')]`, or list a file route or a
path outside the router in `csrf.exempt`, before upgrading. Forms of the site keep working on
modern browsers (the origin passes); `csrf_field()` now prints a token on public pages too.
Set a real `app.key`, or browsers that send no origin headers cannot post public forms.

Browser POSTs that come from another site are refused now, also on public paths: the browser
sends `Sec-Fetch-Site: cross-site` (a payment provider's return URL that posts back, an OAuth or
SAML `form_post` callback). Mark such routes `#[CsrfExempt('…')]` too, or list their origin in
`csrf.trusted_origins` when it is a fixed one.

### Caches

The application keeps a `CacheRegistry` in the container. The framework registers its own
caches: `data.json` (the JSON driver's query cache, when the JSON driver is in use) and
`blade` (compiled Blade templates in `storage/cache/blade`, when the Blade engine is in use).
Register yours in a provider so tooling can list and clear them:

```php
use Preflow\Core\Application;
use Preflow\Core\Cache\CacheRegistry;
use Preflow\Core\Cache\DirectoryCache;
use Preflow\Core\Cache\FileCache;

final class SiteCacheProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        $app = $container->get(Application::class);
        $caches = $container->get(CacheRegistry::class);

        // A folder of cache files; the folder and dotfiles stay, symlinks inside it are never
        // followed. `pattern` is an fnmatch() pattern on file names; files matching `exclude` are
        // neither counted nor cleared.
        $caches->register(new DirectoryCache('site.thumbs', 'Thumbnails', $app->basePath('storage/cache/thumbs')));

        // A single file.
        $caches->register(new FileCache('site.sitemap', 'Sitemap', $app->basePath('storage/cache/sitemap.xml')));
    }
}
```

If you bind your own Twig engine or router with a cache path, register that same path like
this (`DirectoryCache('twig', …)` for compiled templates, `FileCache('routes', …)` for a route
table). Core's own Twig engine compiles into `storage/cache/twig/{key}`, where the key follows
composer's `installed.json`, so an install or update never serves templates compiled by the
previous packages; `cache:clear` empties every key. A `DirectoryCache` folder must be an absolute path other than `/`; anything else
throws an `InvalidArgumentException`. Subfolders that can't be read are skipped.

Keys must be unique; a duplicate throws a `LogicException`. Implement `CacheSource` for
anything else (`key()`, `label()`, `stats()`, `clear()`). `OpcacheStatus` reports and resets
PHP's OPcache for the current SAPI.

### Page cache (`config/page_cache.php`)

The page cache keeps finished pages for visitors who are not signed in, under
`storage/cache/pages/{release key}`, and is listed and cleared as the `pages` cache
(`preflow cache:clear pages`, Folio's Cache screen). It is off until a site switches it on:

```php
// config/page_cache.php: every key is optional, these are the defaults
return [
    'enabled' => false,
    'max_age' => 14400,              // seconds; older pages are rebuilt behind the next visitor; at most 72000 (20 h), 0 means that
    'rebuild_budget' => 2.0,         // seconds of rebuilding after a response
    'cache_query' => true,           // cache pages with a query string (search, filters)
    'ignore_query' => ['utm_*', 'fbclid', 'gclid', 'mc_cid', 'mc_eid'],
    'vary_headers' => ['HX-Request', 'HX-Target', 'HX-History-Restore-Request'], // plus the hypermedia clients' own varyHeaders()
    'signed_in_cookies' => [],       // added to the auth marker and the remember cookies
    'hosts' => [],                   // hosts cached besides the host of app.url
    'max_query_variants' => 50,      // pages with a query kept per URL path, oldest evicted first
    'max_pages' => 50000,            // pages kept in all, oldest evicted first
    'explain' => false,              // send X-Page-Cache-Skip (why a miss was not stored)
    'verify' => 'first',             // 'first', 'always' or 'off': render a page twice before storing it
];
```

- **Hosts.** Only requests for the host of `app.url`, or one listed in `hosts`, are cached. An
  alias domain or a forged `Host` header is never stored. `app.url` needs its scheme
  (`https://example.com`, not `example.com`). Without a host from `app.url` and without `hosts`,
  nothing is cached, and an enabled cache logs that once.
- **Limits.** `max_query_variants` and `max_pages` bound the disk a crawler can fill with
  `?x=1`, `?x=2`, … The oldest pages go first, files and index rows together.
- **Releases.** The release key hashes the real path of the base folder (a deploy's `current`
  link resolves to `releases/N`) and the mtimes of the boot manifest and `installed.json`. A new
  release folder, `preflow optimize` or a composer install starts an empty cache. The file
  `storage/cache/pages/active` names the release that last used the cache: a rollback to an
  older release folder finds another release named there and empties its own pages first.
  Folders of other releases are removed after 24 hours unused, never the active one.
- **Deploys.** A deploy never serves a page of the release before it (it could reference
  assets that are gone): the new release key starts empty. The new release notes which release
  was active before it (`storage/cache/pages/{key}/warm-from`). The first time its refresh queue
  is opened (the cron's first `preflow pages:work`, or a write that queues a page), the full
  pages without a query in the previous release's index are queued, last in line, so the pages visitors used
  are rebuilt within minutes. They are verified again (`verify` `'first'`): the templates
  changed. A rollback is warmed the same way (its old queue and pending invalidations are
  dropped with its pages). On a site quiet for more than 24 hours, the previous release's
  folder may be pruned by the new release's first stored page before the cron opens the queue;
  then nothing is warmed and pages are built on visit.
- **In-place deploys** (a `git pull` in the same folder, without `optimize` or a composer
  install) keep the release key, so the pages from before the deploy stay. Run
  `preflow cache:clear pages` or `preflow optimize` as part of such a deploy.
- **What a page depends on.** While a page renders, every read through the `DataManager`
  is noted as a tag: a record (`default:object#1234`), a listing (`default:object`, from
  a query or an aggregate), or the tables a `raw()` query names (`FROM`, `JOIN`).
  The storage is the driver name (`default` for the default driver, whatever it is
  configured as), and the table is as the driver sees it: Folio's published copies are
  `object__published`. A raw read whose tables can't be told, such as one with a `WITH`
  clause, depends on the whole storage (`default:*`).
- **SQL views.** A raw read of a view is tagged with the view's name (`FROM active_jobs` is
  `default:active_jobs`): the parser can't see which tables the view reads, so a write to its
  base table (`job`) does not reach those pages. Read the base tables in such a query, report
  the view as changed where its tables are written
  (`$pageCache->changed('default:active_jobs')`), or add the base table as a dependency of the
  page (`$pageCache->depends('default:job')`).
- **What a write changes.** Every write through the `DataManager` is noted too. That
  covers `save`, `insert`, `update`, `delete`, `saveType`, `deleteIn`, delete plans,
  `execute()`, a write sent through `raw()`, Folio's publisher and Folio's import. The
  writes are merged, and the pages that depend on them are invalidated once, before the
  response goes out, or at the end of a command (a cron import). A command also flushes
  every 30 seconds and past 5000 pending tags, so a killed run loses little; a command
  still running from the release before a deploy reaches the new release's pages too:
  - writing a record invalidates its pages, the pages listing its table, and the
    whole-storage readers;
  - a raw write invalidates every page of the tables it names;
  - a raw write whose tables can't be told, or that names no table (unless it changes no
    data, such as `SET` or `PRAGMA`), invalidates every page.
- **Memos.** A service that keeps what it read for later calls (the media library, Folio's
  site settings and lists) must still report the read on each hit, or a second page rendered
  in the same process won't depend on it: `$dm->reportRead(...)` for one record, or
  `[$value, $reads] = $dm->captureReads(fn () => ...)` once and `$dm->replayReads($reads)` on
  each hit.
- **Writes the data layer can't see**, such as a bare `$pdo->exec()` or a write through
  `$dataManager->driver(...)`, must be reported:

  ```php
  $pageCache = $container->get(\Preflow\Core\PageCache\PageCache::class);
  $pageCache->changed('default:member');      // the member table changed (many rows)
  $pageCache->changed('default:member#42');   // one member
  $pageCache->changed('*');                   // everything
  ```

  The storage name is mapped as the data layer's own tags are (`mysql:member` becomes
  `default:member` when mysql is the default driver).
  `$dataManager->reportWrite('default', 'member', 42)` does the same from data code.
  Both do nothing while the cache is off.
- **Serving.** `PageCacheMiddleware` runs after the locale middleware and before the session
  middleware. It is on when `enabled` is true, `pdo_sqlite` is loaded and `app.debug` is off.
  In the console it is there for rebuilds only (`preflow pages:work`); every other request
  passes through. A hit reads two small files, the release's `active` name and the page, and
  makes about six stats: the release key (the base folder's real path, the mtimes of the boot
  manifest and `installed.json`), the `enabled` marker, the page's stale marker and the
  release's pending invalidations. No database, no SQLite, no session. Responses carry `X-Page-Cache: hit`,
  `stale`, `miss` or `bypass`. With `explain` on, a miss that wasn't stored says why in
  `X-Page-Cache-Skip` (off by default: the reason is for audits, not for visitors).
- **Sessions.** Nothing is stored from a request that started the session. Without
  `auth.session.paths`, every request starts one at boot, so **a site must limit sessions to
  the paths that need them for anything to be cached**; until it does, every miss says
  `X-Page-Cache-Skip: session` (with `explain` on). With `paths`, a session starts on those
  paths, and on any other path only when the visitor brings the session cookie: an anonymous
  visitor gets none (their pages are stored), a signed-in one resumes theirs everywhere:

  ```php
  // config/auth.php
  'session' => [
      'paths' => ['/login', '/logout', '/account', '/folio', '/--component'],
      // ...
  ],
  ```

  A signed-in visitor's public pages show their account (and are never cached: the
  `preflow_auth` marker bypasses the cache). A leftover session cookie of a visitor who signed
  out also resumes a session, so that visitor's misses are not stored (a hit is still served,
  before any session opens). The form of a cached page carries the public (stateless) CSRF
  token; posted on a public path where the session only resumed by its cookie, it is accepted
  as it is for a visitor without one (with a passing origin). A site that needs sessions for
  guests on public pages (a cart before sign-in) must list those paths. The starter lists
  its sign-in, employer and component paths.
- **The key** is the URL as the visitor asked for it (the locale prefix included), the locale
  the locale middleware resolved (a cookie or `Accept-Language` on unprefixed paths), the
  normalised query, the values of the hypermedia clients' `varyHeaders()` and the `vary_headers`, and a forwarded scheme and host
  (`X-Forwarded-Proto`, `X-Forwarded-Host`), so http and https never share a copy.
- **htmx headers.** Only the `vary_headers` (default `HX-Request`, `HX-Target`,
  `HX-History-Restore-Request`, kept for apps that load htmx without preflow/htmx, so a restore
  never shares a fragment's key; since 0.65 with the third, which htmx's own client already adds, so
  htmx apps keep their keys) and the hypermedia clients' `varyHeaders()` are in the key (a
  header in both counts once). A fragment handler that answers differently by `HX-Trigger`, `HX-Trigger-Name`,
  `HX-Boosted`, `HX-Current-URL` or a site header must add it to `vary_headers` (or send
  `Vary` for it, which keeps the response from being stored), or the fragments of one target
  overwrite each other. A history restore (`HX-History-Restore-Request`) is served the full
  page, but what it renders is never stored.
- **Live, never cached:** anything but GET and HEAD; admin, API and component paths
  (non-public paths); internal renders; and requests with a signed-in cookie (preflow/auth's
  `preflow_auth` marker, every guard's remember-me cookie, `signed_in_cookies`) or an
  `Authorization` header. A leftover session cookie alone is not one. The marker is set at
  sign-in for as long as the session cookie (or the remember-me cookie); a sliding session
  (`session.lifetime` > 0) can outlive it, and then that visitor gets cached hits until a page
  that asks for the user sets it again. No leak: a miss with their session open is not stored.
- **Never stored:** a render of another kind than its key (a history restore, which an app
  may answer with a fragment), an empty or the default `app.key` (placeholders could be forged),
  a body that can't be read twice (a stream), a page where a component's error boundary or a
  Folio block that couldn't be built stood in for content, a status other than 200 (404s,
  redirects), a response that sets a cookie
  (a header or a native one), a request that started the session or where a guard resolved a
  user, `Cache-Control: private` or `no-store`, a `Vary` on a header the key doesn't hold
  (`Accept-Language` included: a page that redirects by it says so with `Vary` and is not
  cached), bodies that aren't text, JSON, XML or JavaScript, and a page something it read was
  written while it rendered. Code can refuse the page being rendered with
  `$pageCache->refuse('why')`; `$pageCache->storing()` says whether it may be stored.
- **Render isolation.** Every render the cache may store (a visitor's miss, verify's second
  render, every rebuild) runs under a public, published context of its own, so it starts from
  the state a public render starts from. A package keeps request-scoped state on the context (a
  facet) or keys its memos on `RenderContext::memoKey()` (`PageCache::isolate()` and
  `isolated()`, deprecated since 0.81, are removed in 0.83). A store check is the second line:

  ```php
  $pageCache->refuseWhen('working-copy', static fn (): bool => $content->showsDrafts());
  ```

  A rebuild after a Folio admin request (a publish) runs in that request's process: Folio's
  `Collections` and `Singletons` memos are keyed on the context, so drafts never reach a stored
  page, and a render narrowed to working copies (a share preview) is never stored (`context`).
- **Stored headers** are the response's own, without `Set-Cookie`, the security headers
  (`Content-Security-Policy`, the clients' `nonceHeaders()` such as `HX-Nonce`, `Strict-Transport-Security`, which are added fresh to
  every hit) and `Date`, `Content-Length`, `Transfer-Encoding`, `Connection`, `Keep-Alive`.
- **Per-request values.** The CSP nonce and the CSRF token are stored as signed placeholders
  and filled in on each hit, so every visitor gets their own (and a form from a hit posts).
  A site adds its own in a provider's `boot()`:

  ```php
  $container->get(\Preflow\Core\PageCache\PerRequestValues::class)
      ->register('form_token', fn (): string => FormToken::value());
  ```

  Values shorter than 8 characters are never replaced.
- **Live parts** are what differs per visitor inside an otherwise shared page: a guest's album
  count, "in your album" buttons, a cart count, a greeting. Mark them, and only they are
  rendered on every visit, on the server:

  ```twig
  {% live with {number: object.number} %}
      {% include '_album_button.twig' with {marked: in_album(number)} %}
  {% endlive %}
  ```

  ```blade
  @live(['number' => $object->number])
      @include('album-button', ['marked' => in_album($number)])
  @endlive
  ```

  A component class marked `#[\Preflow\Components\Live]` is a live part as a whole.
  - The block sees only its `with` values and the template globals, whether the cache is on or
    not. The values are scalars and arrays, and the same for every visitor: what identifies the
    part (an object number), never the personal value itself. The part reads that while it
    renders, from the visitor's request:
    `$container->get(\Preflow\Core\Http\RequestContext::class)->request?->getCookieParams()`.
  - While a page renders for the cache, a live part is not rendered. It leaves a signed
    placeholder, `<!--pc:l:{recipe}:{signature}-->` (the recipe is the template's logical name,
    or the component class, with the block and its values, as base64url JSON; the signature is
    an HMAC with `app.key`). That is what is stored. Every `text/html` response the cache
    answers fills the placeholders for its visitor, the miss that stored the page included.
  - Only declared live parts are ever filled: a `{% live %}` block of a template the loader
    finds by name (or of a component's own template, by its class), an `@live` body the Blade
    engine extracted (checked by its hash), a component class marked `#[Live]`. No file path
    is ever read from a recipe. A marker that doesn't verify, or names anything else, is left
    as an inert HTML comment, logged once per response
    (`page cache: N live marker(s) left as comments …`).
  - With an empty `app.key`, the default one or the skeleton's example
    (`change-this-to-a-random-32-char-string!`), nothing is signed or filled: live parts render
    in place, and the page is not stored (`app-key`).
  - Block names starting with `__live_` belong to `{% live %}`: a template's own
    `{% block __live_… %}` is a syntax error.
  - A body that is not `text/html` (a JSON string with a live component in it) is never filled
    and, while it holds a placeholder, never stored (`live-non-html`). A response without a
    `Content-Type` is HTML (PHP sends `text/html` for it), logged once. A template in no
    template folder and of no component (a string) renders its live parts in place and is not
    stored (`refused:live:twig-template`, `live:blade-template`).
  - What a live part reads is not a dependency of the page, `refuse()` inside it does nothing,
    and a part that throws becomes `<div hidden data-live-error="true"></div>` (logged) while
    the rest of the page is served. A live component goes through its error boundary.
  - Many live components of one class are loaded together: a class implementing
    `\Preflow\Components\PrefetchesLive` gets one `prefetchLive($propsList)` call per page.
  - CSS and JS a live part adds while it is filled are not printed: keep them in the page.
    Live parts don't open the session (a hit has none), and see only globals registered at
    boot (a global a middleware adds later is missing on hits).
- **Verify.** A page about to be stored is rendered once more as another anonymous visitor:
  another `REMOTE_ADDR` (and forwarded address), no cookies. If the two differ in their body or
  their stored headers (an `HX-Trigger` with the visitor's album count) outside their live
  parts and per-request values (each render's own), the page is not stored
  (`X-Page-Cache-Skip: differs`) and `page cache: {url} differs per visitor outside live parts`
  is logged: something personal is not in a live part or registered. It never runs on a hit.
  Since 0.75 the second render's queued mail (`Notifier::sendLater()`) and queued cookies are
  dropped, as for an internal render: a GET page that queues a mail sends it once, not twice.
  Other effects it has (a data write, `Mailer::send()`) still happen twice.
  - `'first'` (the default) verifies each key once per release: its first store, by a visitor
    or a rebuild. A verified key is noted in the release's index (kept when the page is
    forgotten, emptied by `cache:clear pages` and a rollback), and is not verified again; a key
    that differed is verified again on its next miss. A forgotten personal value shows up on
    real traffic as a log line and an uncached page, never as a leak. It costs one extra render
    per page and release. It checks the visitor it gets: a part that differs only for visitors
    with a cookie (an album) is caught when such a visitor makes the first store.
  - `'always'` verifies every store: each stored miss costs two renders. For tests and staging;
    preflow/testing's `WebApplication` sets it.
  - `'off'` never verifies. `true` and `false` mean `'always'` and `'off'`.
  - The second render sees the other visitor in the PSR request, `RequestContext` and the
    superglobals (`$_COOKIE` empty, `$_SERVER['REMOTE_ADDR']` another address, no
    `HTTP_COOKIE` or `HTTP_X_FORWARDED_FOR`, `$_REQUEST` without the cookies; all put back
    afterwards; a leftover `$_SESSION` outside an active session is hidden too). A render with a
    session active is not verified, so not stored.
    A site's own memo of an earlier value is the same in both renders and goes unnoticed.
- **Freshness, per dependency.** What a page reads is fresh by default: a write forgets the
  page, so the next visitor gets the new state. A developer can loosen
  that for a part of a page, in the template or the component, never in settings:

  ```twig
  <h1>{{ job.title }}</h1>                         {# fresh #}
  {% freshness 'next-visit' %}
      {% for other in jobs_of(job.company) %}…{% endfor %}
  {% endfreshness %}
  {% freshness 'timed' every '12h' %}{{ weather() }}{% endfreshness %}
  ```

  ```blade
  @freshness('next-visit') … @endfreshness
  @freshness('timed', every: '12h') … @endfreshness
  ```

  ```php
  #[\Preflow\Components\Freshness(Freshness::NextVisit)]           // around resolveState() and render
  #[\Preflow\Components\Freshness(Freshness::Timed, seconds: 43200)]
  $pageCache->within(Freshness::NextVisit, null, fn () => $jobs->ofCompany($id));
  ```

  - `fresh`: a write of what it read forgets the page.
  - `next-visit`: a write marks the page stale. The next visitor still gets it at once, and a
    fresh one is built behind them.
  - `timed` (`every '30m'`, `'12h'`, `'2d'` or seconds): writes are ignored. The page expires
    at its render time plus that time, but never later than `max_age`: with the default 4 h,
    `every '12h'` refreshes every 4 h. Raise `max_age` for longer times (up to 20 h).
  - A tag read several ways counts as the strictest (fresh, then next visit, then timed). Only
    the changed tags count: a page that read "other jobs" timed and its own job fresh is still
    forgotten when its job changes. Nested scopes: the innermost wins. Inside a live part the
    dial does nothing (its reads are no dependencies). `'*'` (a raw write whose tables are
    unsure, `pages:refresh --all`) forgets every page whatever its freshness, and queues every
    full page for rebuilding; `cache:clear pages` empties the cache without rebuilding.
  - The dial applies where a read runs, not where its value is shown: `{% set others = … %}`
    inside a next-visit scope and printed outside it is still next visit. A component's reads
    before `resolveState()` (its constructor) follow the scope around it.
  - A write while the page renders: of something it read fresh, the page is not stored; next
    visit only, it is stored stale; timed only, it is stored.
  - Folio's frontend pages (types with publishing) depend on their record by id and on their
    address (`DataTags::address()`, `~address:/path`), not on the whole type their lookup
    queried. The Publisher reports the addresses a publish, unpublish or delete leaves and
    takes. So "other jobs" next visit works on a job's own Folio page, and publishing another
    record of the type leaves other detail pages alone (unless they list the type, which follows
    its own freshness). Every publishing route a path tries also adds "any record" of its
    table (`{storage}:{table}__published#`), found or not: a table or bulk write around the
    Publisher (an import, a pull) forgets every page another record of that type could claim.
    A single-record write around the Publisher reaches the pages of that record only.
  - `$pageCache->depends('menu')` adds a dependency the data layer can't see, in the scope's
    freshness. Tags starting with `~` are exact: read and changed as they are.
- **Expiry and the maximum age.** A page can say when it goes out of date, an event date or a
  sale ending at midnight; the earliest of several counts:

  ```twig
  {% expires at event.startsAt %}   {# a DateTimeInterface, a unix time or a date string; null: none #}
  {% expires in '1h' %}
  ```

  ```blade
  @expires(at: $event->startsAt)
  @expires(in: '1h')
  ```

  `$pageCache->expiresAt($date)` does it from PHP. A page past its expiry, or older than
  `max_age` (4 h by default, at most 20 h: a cached page carries form and component tokens that
  last 24 h; `0` means those 20 h, a negative or longer value is refused), is
  served as `stale` (an expiry at or before the render is ignored: the page already shows what
  came after it) and its rebuild is queued: it is built right after that response, or by the
  cron. A `HEAD` request (an uptime monitor) is served the stale page and queues nothing. A
  stale fragment or search page is served once and then forgotten (their next visit renders
  them).
- **Rebuilding.** A write forgets the pages that read it fresh, and queues the full pages
  without a query among them for rebuilding (the refresh queue, a table in the release's
  `index.sqlite`): the pages that showed the changed record or address first, then the
  listings. A stale hit queues its page. Fragments and search or filter pages are never queued:
  they are built on their next visit. One page is one queue entry, however often it is queued
  (an import of 300 jobs queues each affected page once).
  - **After the response.** The request that queued something rebuilds right after its
    response went out (`fastcgi_finish_request`/`litespeed_finish_request`), for
    `rebuild_budget` seconds (2.0; checked after each page, so at least one is built; `0`
    leaves everything to the cron). Code can add its own work there with
    `$app->afterResponse(fn () => ...)`.
  - **The cron** takes what is left, every minute:

    ```cron
    * * * * * cd /path/to/site/current && php preflow pages:work >/dev/null 2>&1
    ```

    `preflow pages:work [--budget=50]` rebuilds for up to 50 seconds. `preflow pages:refresh
    {url}` forgets every copy of one URL (a path is taken against `app.url`) and rebuilds it;
    `preflow pages:refresh --all` forgets every page and rebuilds the known full pages. Folio's
    Cache screen has the same two actions. Both record an invalidation first (of the page's
    tags, or of everything), so a render already running can't store the old page after them.
  - A rebuild is an internal anonymous GET of the page's URL through the whole pipeline
    (`Rebuild::request()`, marked `InternalRender` and `PageCache::REBUILD`), from clean request
    state each time (request context, assets, SEO meta, translator locale). It is anonymous in
    PHP's superglobals too, as verify's second render is (`AnonymousGlobals`): after a response
    they are still those of the request that wrote, so during the rebuild `$_COOKIE`, `$_POST`
    and `$_FILES` are empty, `$_GET`/`$_REQUEST` are the page's query, `$_SERVER` has no
    `HTTP_COOKIE` or forwarded address and `REMOTE_ADDR` 127.0.0.1, and `$_SESSION` is unset;
    all are put back afterwards. With a PHP session open, nothing is rebuilt. Mail a page queues
    with `sendLater()` during a rebuild is dropped (since 0.74), not sent with the response that
    queued the rebuild.
  - It carries the key parts the page was stored under: the locale (as `Accept-Language`),
    `X-Forwarded-Proto`/`X-Forwarded-Host` and the vary header values, so it is stored under the
    key visitors read; one that gives another key is not rendered (logged). The stock locale
    middleware resolves a cookie visitor's language the same way from `Accept-Language`; a site
    middleware that chooses the language from a cookie of its own must also understand
    `Accept-Language` (and set the `locale` request attribute), or its pages are only built on
    visit.
  - A page a visitor already rendered again is skipped. A rebuild that is not stored (a 404 or
    redirect, a cookie set, a refusal, another key, an error) forgets the page: a stale copy is
    never kept past its rebuild, and its next visitor renders it. One that a write refused while
    it rendered stays queued for a later pass, and is dropped after 3 such failures in a row.
  - Never a loop: each page is built at most once per pass, and what a rebuild itself writes
    forgets pages as any write does but queues nothing in that pass. A page whose render writes
    what it read (a view counter) is therefore not cached, as before. The work after a response
    is one pass per request; it never schedules more.
  - Claim with lease: each process takes a queue entry in a write transaction and holds it for
    5 minutes, so the after-response work and the cron never build one URL at once, and an
    entry of a process that died is taken again later.
- **Failed invalidations.** An invalidation that can't reach the index (SQLite busy, the file
  unusable) is never dropped: it is kept in `storage/cache/pages/{key}/pending-invalidations`
  and applied by the next request or command that reaches the index. While one is pending, no
  page of the release is served from the cache or stored (one stat per hit), so an index that
  stays unreachable turns the cache off rather than serving pages nothing can refresh. If even
  that file can't be written, the release's pages are removed.
- **Switching it off and on.** `storage/cache/pages/enabled` marks a cache that has been
  emptied since it was switched on. While the cache is off, the first write through the data
  layer removes the marker; the first request after switching it on again finds it missing and
  clears the cache before serving anything.

### Preview tokens (0.81)

A whole-page preview (`Application::preview()`, with the staff member's request and the permissions
they were checked for) hands a signed preview token to the requests the previewed page makes later:
component actions and renders, lazy parts and the page's own htmx calls. Component URLs carry it as
the `_preview` parameter, and the page tells htmx to send it as the `X-Preflow-Preview` header
(`PreviewUrls`, `CarriesRequestHeaders`). `PreviewTokenMiddleware`, right after auth resolves the
user, admits such a request and renders it as the preview, in a frame of its own.

**Security.** A preview token lets the requests a staff member's preview makes later render as that
preview: the same role or anonymous visitor, the same language, and drafts or the published state.
It is signed with a key derived from `app.key`, so it is off unless the key is at least 32 bytes and
not a public example. In production a web app does not start with such a weak key at all
(`WeakAppKey`, a 500 with the message in the PHP error log: run `php preflow key:generate`, or without
preflow/devtools set `APP_KEY` to the output of `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`,
clear the page cache, then deploy again; console commands still run, so the
key can be fixed). In debug mode the app starts and says once what is off; a whole-page preview then
switches its interactive parts off (clicks, forms and htmx requests in the frame are stopped, and the
preview bar says why) instead of letting them run on the live site. It is bound to the issuer's session, so signing out, signing in or another
browser ends it. It is bound to the signed-in staff member, lives at most 15 minutes, and its
permissions are checked again on every request. Requests under a token never change data (they
answer 403), never send mail, and never sign in or out. They never read or write the editor's
session. Their cookies are dropped. Their answers are `private, no-store`, `no-referrer` and
`noindex`, and neither the page cache nor htmx's history ever keeps them. On admin and API paths a
token grants nothing, and a request there that would change something is refused. Only the
framework's own channels are fenced. Site code that writes files, sets cookies with `setcookie()`,
uses `$_SESSION` directly, sends mail without the notify package or calls outside services still
does so during a preview. A token is plain text (it names the issuer's account id and role) and can
appear in web server access logs. It is worthless without the issuer's session. Sites that share
both an `app.key` and a session store accept each other's tokens. Each one checks permissions with
its own rules, so give every site its own key. A CDN that caches regardless of `Cache-Control` must
bypass requests with the `X-Preflow-Preview` header or the `_preview` parameter.

What else to know:

- The preview frame is same-origin and not sandboxed (a sandbox would cut it off from the session the
  token is bound to). A script on the previewed page, the site's own or a third party's, can read
  the token; it is useless without the editor's session, which such a script runs in already.
- Component URLs carry the token in their query string, so web server access logs and error
  reporters that record URLs can hold tokens. They expire with the 15-minute lifetime.
- Pages the page cache serves or stores, and public pages while tokens are on, answer with
  `Vary: X-Preflow-Preview`, so a shared cache never serves a previewed answer to a visitor. Some
  CDNs (Akamai-style) do not cache a page whose `Vary` names more than `Accept-Encoding`; behind
  such a CDN, bypass the cache for requests that carry the token and let it ignore
  `X-Preflow-Preview` in `Vary` for all others (answers under a token are `private, no-store`).
- An htmx app that turns `selfRequestsOnly` off lets htmx send the header to other hosts; the token
  is still useless there without the session.
- A language switch through htmx inside a previewed page sets the editor's own language preference.

### Boot manifest (`preflow optimize`)

`preflow optimize` (preflow/devtools) writes `bootstrap/cache/boot.php`: what boot otherwise
reads and scans on every request although it only changes on deploy. It holds:

- the result of every `config/*.php` (read through `Application::configFile()`);
- the package discovery data (`InstalledPackages`, i.e. `vendor/composer/installed.json`);
- the catalogs packages remember: components, controllers, translation groups, and Folio's
  extensions, extension types, model listings, frontend routes, blocks and interface languages;
- the compiled public routes, per set (`Router::compiled()`, see preflow/routing): the app's own
  (`app`: file pages and controllers), the media core's (`media`), the members pages
  (`members`, `members.landing`) and Folio's frontend catch-all (`folio.frontend`). With a
  manifest no route pattern is compiled per request. Folio's admin routes are not in it: they
  are compiled on the first request under the admin prefix in a process, as without a manifest.
  A set that can't be exported (middleware given as closures or objects) is compiled live, every
  request; so is a stored set whose rows the installed routing code can't rebuild.

A boot uses it only when all of these hold; otherwise it boots live, exactly as without one:

- the request is not in the console (`runningInConsole()`): **CLI commands and cron jobs never
  read it**, so they always see the current files;
- `app.debug` is off (`APP_DEBUG=0`), decided live from `config/app.php` as this request loads
  it: `APP_DEBUG=1` set by the web server, or `'debug' => 1` edited on the server, bypasses the
  manifest at once. `optimize` writes none in debug mode;
- `.env`, `config/folio/extensions.json` and `vendor/composer/installed.json` are unchanged
  (each is stat-ed on every request), and every variable `.env` sets has the value it had when
  the manifest was written. Config files read env values when they load, so the manifest holds
  those values: an edited `.env` applies on the next request (live boots until the next
  `optimize`).

**Environment variables set only by the web server** (`SetEnv`, the FPM pool, the hosting
panel) **and not named in `.env` are not watched**: after changing one, run `preflow optimize`
again. `optimize --check` runs in the CLI and compares the CLI's environment, so it can't see a
variable that the web server sets to a different value than the shell: `--check` says "current"
while every web request boots live (correct, only slower). To confirm a site really uses its
manifest, check from a web request (timing, or a temporary debug header), not only with `--check`.

**Secrets.** A config file that reads a secret (`getenv('DB_PASS')`, `app.key`) puts its value
in the manifest, so a secret that only the web server or the deploy shell sets now also lands on
disk. The file gets the `.env`'s permission bits (0640 without a `.env`), lives under the release
in `bootstrap/cache/`, outside `public/`; keep it there and don't commit it (see below).

**OPcache with `opcache.validate_timestamps=0`.** Running `optimize` again in place (same
release path) doesn't reach the web server's OPcache, which keeps serving the old compiled
manifest until it is reset: reset OPcache afterwards (Folio → Settings → Cache → Reset OPcache,
or your deploy's reset). A deploy to a new release path is not affected.

**Toggling an extension** (Folio's Settings → Extensions, `folio:extensions:*`) rewrites
`extensions.json` and **removes the manifest**: the change applies on the next request, and the
site boots live until the next deploy or `preflow optimize`. Stored settings are never in it. Everything else in it
(config files, code, model files, `installed.json`) is trusted until the next
`preflow optimize`: run it on every deploy, after `composer install` and migrations /
`folio:extensions:apply`, before the release goes live. `preflow optimize --check` lists the
sources that changed since (exit 1), each once, and `preflow cache:clear` removes the manifest
(cache `boot`), as does "Clear all" on Folio's Cache screen: the site stays correct and boots live
until the next deploy or `preflow optimize`. A failed `optimize` (the build or the write) removes
it too, so the manifest of the code before is never left in place. The file holds config values, secrets included:
it gets the `.env`'s file permissions, is per release and must not be committed. Add this to the site's `.gitignore`:

```
/bootstrap/cache/
```

A package keeps its own deploy-time data in the manifest with
`$app->bootManifest()->remember('vendor.key', fn () => …, [$sourcePath])`: the closure runs
live without a manifest and while one is built; with a manifest its stored value comes back.
The value must be exportable (scalars, arrays, enums) and depend only on code, config files
and files that change on deploy, never on stored data or the request.
`$manifest->whenBuilding(fn (Application $app) => …)` resolves a lazy service while the
manifest is built, so its catalog is in it.
A package's routes go in as a set of their own:
`$router->getCollection()->addMany($router->compiled('vendor.name', fn () => [...entries]))`
(`$router` is the `Preflow\Routing\Router` bound as `RouterInterface`); the same rules apply.
A page or controller added on the server without a deploy is not routed until the next
`preflow optimize` (`optimize --check` lists `app/pages` as changed).

### HTTP exceptions

Throw these anywhere in the request lifecycle — `ErrorHandler` converts them to the correct status code automatically.

```php
use Preflow\Core\Exceptions\NotFoundHttpException;
use Preflow\Core\Exceptions\ForbiddenHttpException;
use Preflow\Core\Exceptions\UnauthorizedHttpException;

throw new NotFoundHttpException('Page not found');
throw new ForbiddenHttpException();
throw new UnauthorizedHttpException('Login required');
```

### Your own error pages

A live site answers errors with a plain built-in page. Put templates in `app/pages/_errors/` to
answer with your own pages instead, rendered through the app's engine like any file page, so they
extend your layout (since 0.66):

```
app/pages/_errors/404.twig     the page for a 404 (any status: 403.twig, 500.twig, 503.twig, …)
app/pages/_errors/error.twig   any status without a page of its own (optional)
```

```twig
{% extends "_layout.twig" %}
{% block title %}{{ title }}{% endblock %}
{% block content %}<h1>{{ status }}: {{ title }}</h1><p>{{ message }}</p><p><a href="/">Home</a></p>{% endblock %}
```

- Variables: `status` (404), `title` ("Not Found"), `message` (what a visitor may read: the status
  text for 403, 404, 405 and any exception that is not an `HttpException`; an `HttpException`'s
  own message otherwise), and `request` and `route` as file pages have them. The extension is the
  engine's (`404.blade.php` with Blade). The leading `_` keeps the folder out of the routes.
- Development (`APP_DEBUG` on) keeps the detailed debug page; internal renders (the SEO audit) get
  your page. API paths and clients that ask for JSON keep the JSON answer.
- A status without a page (and no `error` page) gets the built-in page. A page that fails to render
  gets the built-in page too, never a blank one; the reason goes to the log.
- An `HttpException`'s headers (`Retry-After` on a 503) are kept.
- Error pages are never stored by the page cache, so every 404 (bots' probes too) renders your
  layout. Keep the 404 page light.

### Response observers, background work and `ClientIp` (0.98)

Some features need to look at every answer the site gives (counting visits) or do slow work
outside any request (pruning old rows). Without a hook, each package would wrap the whole
pipeline in a middleware, and a middleware never sees the 404 page, which the Kernel renders
outside the pipeline.

- **`Preflow\Core\Http\ResponseObserver`** has one method, `observe($request, $response)`. Add
  one with `$container->get(ResponseObservers::class)->add($observer)`. The Kernel shows it the
  final response of each request that came from outside, whoever answered it: a route, the page
  cache, a 404 error page. Internal renders (a page cache rebuild, a preview, an audit) are not
  shown. An observer only looks; it cannot change the response. One that throws is logged as a
  warning and the response goes out as it was. For slow work, call `Application::afterResponse()`.
- **`Preflow\Core\Work\BackgroundWork`** has `name()` and `run(float $budgetSeconds)`. Add one
  with `$container->get(BackgroundWorks::class)->add($work)`. `preflow pages:work` (the cron)
  runs each one after the page cache queue, with the time left of its budget. A work that throws
  is printed and logged; the others still run.
- **`Preflow\Core\Http\ClientIp::of($request)`** is the client's address: `REMOTE_ADDR`, never
  a forwarded header, because any client can send those. A site behind a proxy sets
  `REMOTE_ADDR` in its server config. `ClientIp::network($ip)` is the network a client counts as:
  an IPv6 address by its /64 prefix, an IPv4-mapped address as IPv4, IPv4 as it is. Keep the
  address in memory; hash it before anything is stored or logged.

`preflow/analytics` is built on these three.

### Non-public paths

`Preflow\Core\Http\NonPublicPaths` is a list of path prefixes that are not public pages. The
application keeps one in the container, holding `/--component` from the start; packages add
theirs in their provider (Folio its admin prefix, members its `path`, media its `private_url`):

```php
use Preflow\Core\Http\NonPublicPaths;

if ($container->bound(NonPublicPaths::class)) {
    $container->get(NonPublicPaths::class)->add('/api');
}
```

A prefix matches whole segments: `/folio` covers `/folio` and `/folio/x`, not `/folios`. `''` and
`/` are ignored (they would cover the whole site). `matches($path)` and `all()` read the list.
Redirects and the not-found list (`preflow/routing`) never answer or record a 404 under these
paths. Add the prefix of any area of your own that is not a page (an API, a webhook endpoint).

### Safe return paths

`Preflow\Core\Http\SafeReturnPath::check($next, $allowedPrefixes)` (since 0.72) judges a
"next" or "return to" value from the request before a redirect goes there. It returns `$next`
unchanged when it is a path on this site under one of the prefixes, else `null`:

```php
use Preflow\Core\Http\SafeReturnPath;

$to = SafeReturnPath::check($request->getQueryParams()['next'] ?? null, ['/employer']) ?? '/employer';
```

- A prefix matches whole segments: `/employer` allows `/employer`, `/employer/jobs` and
  `/employer?tab=x`, not `/employerx`; `/` allows every path. A prefix that does not start
  with `/` (`''`, `employer`, a URL) throws an `InvalidArgumentException`.
- Refused: a URL (`https://…`, `//evil.example`), a backslash (`\evil`), a dot segment
  (`/a/../b`), a double slash, a control, space or non-ASCII character, and each of these
  percent-encoded (`/%2F%2Fevil.example`, `%252e%252e`), decoded down to the fixed point.
- A query string is kept as given. A `#` is allowed only inside the query string, so a fragment
  right after the path (`/employer#top`) is refused.

Members' `SafeNext` builds on it with the member pages and `next.allow`, in every locale.

## Pages from controllers

A file page (`app/pages/*.twig`) answers GET with status 200. Use a controller page when you
need a 404 with your layout, a POST that shows a page, or a choice of template at run time.
Inject `Preflow\View\PageResponder` and call `render($template, $context, $status, $headers)`:
the template gets the same `request` and `route` variables as a file page (your context keys
win), collected CSS/JS is injected, and the answer is `text/html; charset=UTF-8`.

```php
#[Route('/jobs')]
final class JobPageController
{
    public function __construct(private readonly PageResponder $pages, private readonly DataManager $dm) {}

    #[Get('/{id}')]
    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $job = $this->dm->find(Job::class, $request->getAttribute('id'));

        return $job === null
            ? $this->pages->render('_views/not-found.twig', status: 404)
            : $this->pages->render('_views/job.twig', ['job' => $job]);
    }
}
```

`route` is empty in a controller page; pass `'route' => (object) [...]` if the template needs it.
Anonymous GET pages from controllers go through the page cache like file pages do.

## JSON APIs (`config/api.php`)

A controller action that returns an array or a `JsonSerializable` answers JSON; no response
object needed. `Preflow\Core\Http\Json` builds the rest: `Json::response($body, $status, $headers)`,
`Json::data($data, $meta)` (the `{"data": …, "meta": …}` envelope; `meta` only when given),
`Json::noContent()` (204) and `Json::FLAGS` (the encoding flags: unescaped slashes and unicode,
zero fractions kept, exceptions on failure). Every JSON response, errors included, is
`Content-Type: application/json`.

```php
use App\Models\Job;   // your model, with public $uuid and $title
use Preflow\Auth\Http\TokenAuthMiddleware;
use Preflow\Core\Http\Json;
use Preflow\Data\DataManager;
use Preflow\Routing\Attributes\{Get, Middleware, Post, Route};
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

#[Route('/api/jobs')]
final class JobController
{
    public function __construct(private readonly DataManager $dm) {}

    #[Get('/')]
    public function index(): ResponseInterface
    {
        $jobs = $this->dm->query(Job::class)->get()
            ->map(fn (Job $j) => ['id' => $j->uuid, 'title' => $j->title])
            ->items();

        return Json::data($jobs, ['page' => 1]);
    }

    #[Post('/')]
    #[Middleware(TokenAuthMiddleware::class)]
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $job = new Job();
        $job->title = (string) ($request->getParsedBody()['title'] ?? '');

        // A failed validation throws ValidationException: the client gets the 422 shape below.
        $this->dm->save($job);

        return Json::data(['id' => $job->uuid], status: 201);
    }
}
```

`config/api.php` (all keys optional; without the file the defaults apply and CORS is off):

```php
return [
    'prefixes' => ['/api'],        // path prefixes (whole segments) that are the API
    'cors' => [
        'origins' => ['https://app.example.com'],   // empty (default) = CORS off; ['*'] = any
        'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
        'headers' => ['Authorization', 'Content-Type', 'Accept'],
        'expose' => [],            // response headers a browser may read
        'max_age' => 600,          // seconds a preflight answer may be cached
        'credentials' => false,    // cannot be true together with origins ['*']
    ],
    'max_body' => null,            // bytes: largest JSON body under an API prefix (null = no limit)
    'max_json_body' => null,       // bytes: largest JSON body on every other path (null = no limit)
];
```

```
curl -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"title":""}' https://site.test/api/jobs
# 422 {"message":"The given data was invalid.","errors":{"title":["..."]}}
```

Get a token with `preflow auth:token <email-or-id>` (`preflow/devtools`, see
`preflow/auth`'s README).

**Request bodies.** A malformed JSON body answers 400 on every path,
instead of arriving as an empty body. Set `max_body` (API paths) and `max_json_body` (every other
path) in `config/api.php` to cap JSON bodies: a body over the limit answers 413 before it is
parsed, and a request whose `Content-Length` is already over the limit is refused without reading
its body. A body without `Content-Length` is read in chunks and stopped one byte past the limit.
An API path without its own `max_body` uses `max_json_body`. Both default to no limit; `post_max_size`
does not limit a raw JSON body, so set one if the API takes uploads from the open internet.
Under an API prefix the 413 is the JSON error shape below. Since 0.79.0.

**Errors.** For a path under an API prefix, or a request whose `Accept` asks for JSON without
`text/html`, an error answers `{"message": "<text>"}` instead of the HTML error page. A 422 adds
`"errors": {"<field>": ["<message>", …]}`; in debug mode `"debug": {"exception", "message",
"file", "line"}` is added. An `HttpException`'s own message is shown (it is written for the
client); any other exception shows `Server Error`, never its message outside debug. An
`HttpException` can carry `$headers` (`Allow`, `WWW-Authenticate`), which go on the response.

**CORS.** With `cors.origins` set, `CorsMiddleware` runs outermost: it answers preflight
(`OPTIONS` with `Access-Control-Request-Method`) for API paths without reaching the router, and
adds its headers to every API response, error responses included. Every API response also gets `Vary: Origin`, so a shared cache keeps the origins apart.

**The page cache never stores API paths** (they are non-public paths, and every `api.prefixes`
entry is registered as one). Caching API GETs is on the roadmap; it needs its own design, because
bearer requests must never get or store a shared copy.

**Upgrading to 0.62.** A site without `config/api.php` changes in five visible ways:

1. A wrong method on an existing path (not a catch-all) answers 405 with `Allow` instead of 404.
2. An uncaught `ValidationException` answers 422 instead of 500 (HTML pages too).
3. A malformed JSON request body answers 400; it used to be ignored.
4. A request with `Accept: application/json` (without `text/html`) gets a JSON error body instead of
   the HTML error page. A 404 that a site middleware catches (`NotFoundHttpException`, a branded
   not-found page) stays the site's HTML.
5. `/api` is the default API prefix: paths under it are non-public (page cache, redirects, not-found list, SEO and GEO skip them) and answer errors as JSON; set `'prefixes' => []` in `config/api.php` to opt out.

A site middleware that catches `NotFoundHttpException` does not see 405s: they render the framework's
error page. HTML error pages, CSRF and sessions behave as before for everything else, and so does the
page cache outside `/api`.
