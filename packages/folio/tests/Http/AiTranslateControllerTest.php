<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Http;

use Preflow\Folio\Tests\Support\TempRoots;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Preflow\Ai\AiRequest;
use Preflow\Ai\AiUnavailable;
use Preflow\Ai\Testing\FakeAiClient;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Folio\Http\AiTranslateController;
use Preflow\Folio\Tests\Support\AiScaffold;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\I18n\Machine\JobStore;
use Psr\Http\Message\ResponseInterface;
use Preflow\Testing\ChecksFrameBalance;

/**
 * The edit form's estimate and queue endpoints and the suggestion endpoint: units come from the
 * type's text source, the record is never written here, and with AI off the routes do not exist.
 */
final class AiTranslateControllerTest extends TestCase
{
    use \Preflow\Testing\CarriesCookies;

    use ChecksFrameBalance;

    use PublishingScaffold;
    use AiScaffold;

    private const A = 'aaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $this->aiConfig(true);
        $this->script = [self::echo()];
        $this->working('post', 'p1', [
            'title' => ['en' => 'Hello'],
            'slug' => ['en' => 'hello'],
            'body' => ['en' => 'Body text'],
            'sections' => [['_uid' => self::A, '_block' => 'hero', 'headline' => ['en' => 'Big news'], 'intro' => ['en' => 'Read on']]],
            '_version' => 3,
        ]);
    }

    protected function tearDown(): void
    {
        putenv(self::aiKeyEnv());
        $this->removeScaffold();
    }

    /** @param array<string, mixed> $body */
    private function call(string $uri, array $body): ResponseInterface
    {
        $request = (new Psr17Factory())->createServerRequest('POST', $uri)->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody($body + ['_csrf_token' => $this->token]);

        return $this->cookieJar()->send($this->session ?? $this->aiApp(), $request);
    }

    /** @return array<string, mixed> */
    private static function json(ResponseInterface $res): array
    {
        return json_decode((string) $res->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_routes_404_when_ai_off(): void
    {
        $this->aiConfig(false);

        $this->assertSame(404, $this->post('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
        $this->assertSame(404, $this->post('/folio/post/p1/_ai/estimate', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
    }

    public function test_routes_404_without_key(): void
    {
        putenv(self::aiKeyEnv());

        $this->assertSame(404, $this->post('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
    }

    public function test_suggest_returns_texts_without_writing(): void
    {
        $before = $this->stored('post', 'p1')->toArray();

        $res = $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed', 'note' => 'Keep it short']);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $this->assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
        $data = self::json($res);
        $this->assertSame(['text' => 'DE:Hello', 'source' => 'Hello', 'previous' => null, 'warnings' => []], $data['texts']['title']);
        $this->assertSame('DE:Big news', $data['texts']['sections.' . self::A . '.headline']['text']);
        $this->assertSame('DE:Read on', $data['texts']['sections.' . self::A . '.intro']['text']);
        $this->assertSame([], $data['failed']);
        $this->assertGreaterThan(0, $data['costUsd']);
        $this->assertStringContainsString('Keep it short', print_r($this->fake->requests()[0], true), 'the note goes along');
        $after = $this->stored('post', 'p1')->toArray();
        $this->assertSame($before, $after, 'the record is unchanged');
        $this->assertSame(3, (int) $after['_version']);
    }

    public function test_suggest_cost_is_null_when_the_model_has_no_price(): void
    {
        $this->aiModel = 'unpriced-model';

        $data = self::json($this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']));

        $this->assertNotEmpty($data['texts']);
        $this->assertArrayHasKey('costUsd', $data);
        $this->assertNull($data['costUsd'], 'unknown, not $0.00');
    }

    public function test_invalid_utf8_in_a_reason_is_replaced_not_a_failed_response(): void
    {
        $this->script = [new \Preflow\Ai\AiRequestFailed("Gemini returned HTTP 500: bad \xB1 byte")];

        $res = $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $this->assertSame("Gemini returned HTTP 500: bad \u{FFFD} byte", self::json($res)['failed']['title']);
    }

    public function test_scope_all_sends_current_translation_as_previous(): void
    {
        $this->working('post', 'p1', ['title' => ['en' => 'Hello', 'de' => 'Hallo'], 'slug' => ['en' => 'hello', 'de' => 'hallo']]);

        $needed = self::json($this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']));
        $all = self::json($this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'all']));

        $this->assertArrayNotHasKey('title', $needed['texts'], 'a current translation is not needed');
        $this->assertSame('Hallo', $all['texts']['title']['previous']);
    }

    public function test_failed_units_are_listed(): void
    {
        $this->script = [self::echo(skip: 'hello')];

        $data = self::json($this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']));

        $this->assertSame('DE:Hello', $data['texts']['title']['text']);
        $this->assertArrayHasKey('slug', $data['failed']);
        $this->assertIsString($data['failed']['slug']);
    }

    public function test_prefix_limits_paths(): void
    {
        $data = self::json($this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed', 'prefix' => 'sections']));

        $this->assertSame(['sections.' . self::A . '.headline', 'sections.' . self::A . '.intro'], array_keys($data['texts']));
        // "sections" must not match a field that merely starts with the same letters.
        $none = self::json($this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed', 'prefix' => 'sect']));
        $this->assertSame([], $none['texts']);
        $this->assertCount(0, $this->fake->requests(), 'nothing to translate sends nothing');
    }

    public function test_unavailable_503(): void
    {
        $this->script = [new AiUnavailable('The quota is used up.')];

        $res = $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']);

        $this->assertSame(503, $res->getStatusCode());
        $this->assertSame('The quota is used up.', self::json($res)['error']);
    }

    public function test_estimate(): void
    {
        $res = $this->call('/folio/post/p1/_ai/estimate', ['locale' => 'de', 'scope' => 'needed']);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $data = self::json($res);
        $this->assertSame(5, $data['units']); // title, slug, body, the hero's headline and intro
        $this->assertSame(1, $data['requests']);
        $this->assertGreaterThan(0, $data['costUsd']);
        $this->assertCount(0, $this->fake->requests(), 'an estimate sends nothing');

        $sections = self::json($this->call('/folio/post/p1/_ai/estimate', ['locale' => 'de', 'scope' => 'needed', 'prefix' => 'sections']));
        $this->assertSame(2, $sections['units']);
    }

    public function test_bad_locale_and_unknown_record(): void
    {
        $this->assertSame(422, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'en', 'scope' => 'needed'])->getStatusCode(), 'the default language is the source');
        $this->assertSame(422, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'xx', 'scope' => 'needed'])->getStatusCode());
        $this->assertSame(422, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'some'])->getStatusCode());
        $this->assertSame(404, $this->call('/folio/post/nope/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
        $this->assertSame(404, $this->call('/folio/nope/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
    }

    /** @return list<\Preflow\I18n\Machine\Job> */
    private function jobs(): array
    {
        return $this->aiApp()->container()->get(JobStore::class)->recent(50);
    }

    #[RunInSeparateProcess]
    public function test_queue_plans_and_queues_one_record(): void
    {
        $before = $this->stored('post', 'p1')->toArray();
        $this->staff('translator');

        $res = $this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed', 'note' => 'Keep it short']);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $data = self::json($res);
        $this->assertSame('queued', $data['state']);
        $this->assertFalse($data['existing']);
        $this->assertSame(\Preflow\Folio\FolioText::get('folio.ai_queue.queued'), $data['message']);
        $job = $this->session->container()->get(JobStore::class)->get($data['job']);
        $this->assertNotNull($job);
        $this->assertSame(['p1'], array_map('strval', array_keys($job->items)));
        $this->assertSame(['de'], $job->locales);
        $this->assertSame('Keep it short', $job->note);
        $this->assertSame('translator@site.test', $job->queuedBy);
        $this->assertNotNull($job->queuedAt);
        $this->assertCount(0, $this->fake->requests(), 'queuing asks no AI');
        $this->assertSame($before, $this->stored('post', 'p1')->toArray(), 'nothing written to the record');
    }

    public function test_queue_twice_returns_the_pending_job(): void
    {
        $first = self::json($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed']));
        $second = self::json($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'all']));

        $this->assertFalse($first['existing']);
        $this->assertTrue($second['existing']);
        $this->assertSame($first['job'], $second['job']);
        $this->assertSame(\Preflow\Folio\FolioText::get('folio.ai_queue.existing'), $second['message']);
        $this->assertCount(1, $this->jobs());
    }

    public function test_queue_live_type_needs_confirmation(): void
    {
        $this->writeModel('faq', ['label' => 'FAQ', 'fields' => ['question' => ['type' => 'string', 'translatable' => true]]]);
        $this->working('faq', 'f1', ['question' => ['en' => 'Why?']]);

        $refused = $this->call('/folio/faq/f1/_ai/queue', ['locale' => 'de', 'scope' => 'needed']);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame(\Preflow\Folio\FolioText::get('folio.ai_queue.confirm_live'), self::json($refused)['error']);
        $this->assertCount(0, $this->jobs());

        $res = $this->call('/folio/faq/f1/_ai/queue', ['locale' => 'de', 'scope' => 'needed', 'confirm_live' => '1']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $job = $this->aiApp()->container()->get(JobStore::class)->get(self::json($res)['job']);
        $this->assertTrue($job?->confirmedLive);
    }

    public function test_queue_with_prefix(): void
    {
        $data = self::json($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed', 'prefix' => 'sections']));

        $this->assertSame('sections', $this->aiApp()->container()->get(JobStore::class)->get($data['job'])?->prefix);
        $other = self::json($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed']));
        $this->assertFalse($other['existing'], 'a job for part of the record is not one for all of it');
    }

    public function test_queue_404_when_ai_off(): void
    {
        $this->aiConfig(false);

        $this->assertSame(404, $this->post('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
    }

    public function test_queue_422_and_404_for_bad_input(): void
    {
        $this->assertSame(422, $this->call('/folio/post/p1/_ai/queue', ['locale' => 'en', 'scope' => 'needed'])->getStatusCode());
        $this->assertSame(422, $this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'some'])->getStatusCode());
        $this->assertSame(404, $this->call('/folio/post/nope/_ai/queue', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
        $this->assertCount(0, $this->jobs());
    }

    #[RunInSeparateProcess]
    public function test_queue_403_without_permission(): void
    {
        $this->staff('editor');

        $this->assertSame(403, $this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode(), 'edit without ai.translate');
        $this->assertCount(0, $this->jobs());
    }

    public function test_queue_reports_no_worker(): void
    {
        $this->assertFalse(self::json($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed']))['worker'], 'no heartbeat');

        $this->write('storage/ai/worker.json', (string) json_encode(['last_run' => (new \DateTimeImmutable('-10 minutes'))->format(\DATE_ATOM)]));
        $this->assertFalse(self::json($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed']))['worker'], 'last run too long ago');

        $this->write('storage/ai/worker.json', (string) json_encode(['last_run' => (new \DateTimeImmutable('-1 minute'))->format(\DATE_ATOM)]));
        $this->assertTrue(self::json($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed']))['worker']);
    }

    #[RunInSeparateProcess]
    public function test_post_without_csrf_token_refused(): void
    {
        $this->staff('translator');
        $request = (new Psr17Factory())->createServerRequest('POST', '/folio/post/p1/_ai/suggest')->withHeader('Sec-Fetch-Site', 'same-origin')->withParsedBody(['locale' => 'de', 'scope' => 'needed']);

        $this->assertSame(403, $this->cookieJar()->send($this->session, $request)->getStatusCode());
        $this->assertSame(403, $this->cookieJar()->send($this->session, $request->withUri($request->getUri()->withPath('/folio/post/p1/_ai/estimate')))->getStatusCode());
        $this->assertCount(0, $this->fake->requests());
        $this->assertSame(200, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode(), 'with the token it passes');
    }

    /** AI on with a `translate` limit of $max, signed in as a person who may use every translate button. */
    private function limitedTranslator(int $max): void
    {
        $this->write('config/ai.php', "<?php\nreturn " . var_export([
            'enabled' => true,
            'provider' => 'claude',
            'models' => ['claude' => 'claude-sonnet-5-5'],
            'keys' => ['claude' => self::aiKeyEnv()],
            'limits' => ['translate' => ['max' => $max]],
        ], true) . ";\n");
        $this->write('config/folio.php', "<?php\nreturn ['path' => '/folio', 'translations' => ['editable' => ['shop']]];\n");
        $this->write('lang/en/shop.php', "<?php\nreturn ['bye' => 'Goodbye'];\n");
        $this->staff('limited', ['limited' => ['folio.dashboard', 'post.view', 'post.edit', 'ai.translate', 'translations.view', 'translations.edit', 'assets.view', 'assets.edit']]);
    }

    private function assertLimitReached(ResponseInterface $res, string $what): void
    {
        $this->assertSame(429, $res->getStatusCode(), $what . ': ' . $res->getBody());
        $this->assertMatchesRegularExpression('/^\d+$/', $res->getHeaderLine('Retry-After'), $what);
        $this->assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'), $what);
        $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'), $what);
        $minutes = (int) ceil((int) $res->getHeaderLine('Retry-After') / 60);
        $this->assertSame("You have reached your limit of 1 AI translations. You can translate again in {$minutes} min.", self::json($res)['error'], $what);
    }

    /** The limits as an app without a usable APP_KEY gets them (sign-in needs a key, so the binding is swapped after it). */
    private function limitsWithoutKey(): void
    {
        $dir = TempRoots::path('preflow-nokey-');
        $throttle = new \Preflow\Core\Throttle\Throttle(new \Preflow\Data\DataManager(['default' => new \Preflow\Data\Driver\JsonFileDriver($dir)]), '');
        $this->session->container()->instance(\Preflow\Ai\Limits\AiLimits::class, new \Preflow\Ai\Limits\AiLimits($throttle, ['translate' => ['max' => 5]]));
    }

    #[RunInSeparateProcess]
    public function test_limits_without_the_app_key_answer_503_naming_it_not_500(): void
    {
        $this->limitedTranslator(5);
        $this->limitsWithoutKey();

        $res = $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']);

        $this->assertSame(503, $res->getStatusCode(), (string) $res->getBody());
        $this->assertStringContainsString('APP_KEY', self::json($res)['error']);
        $this->assertStringContainsString('ai.limits.translate.max', self::json($res)['error']);
        $this->assertCount(0, $this->fake->requests(), 'nothing reached the translator');
    }

    #[RunInSeparateProcess]
    public function test_suggest_over_the_limit_answers_429(): void
    {
        $this->limitedTranslator(1);
        $asset = $this->session->container()->get(\Preflow\Media\MediaLibrary::class);
        $png = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($png);
        $bytes = (string) ob_get_clean();
        $file = (new Psr17Factory())->createUploadedFile((new Psr17Factory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'door.png', 'image/png');
        $door = $asset->update($asset->upload($file, null)->id, ['alt' => ['en' => 'A red door', 'de' => '']]);

        $this->assertSame(200, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());

        $this->assertLimitReached($this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']), 'suggest');
        $this->assertLimitReached($this->call('/folio/translations/_ai/suggest', ['group' => 'shop', 'locale' => 'de', 'scope' => 'needed']), 'suggestLabels');
        $this->assertLimitReached($this->call('/folio/assets/' . $door->id . '/_ai/suggest', ['locale' => 'de']), 'suggestAlt');
        $this->assertCount(1, $this->fake->requests(), 'only the first one reached the translator');
    }

    #[RunInSeparateProcess]
    public function test_queue_without_budget_answers_429_and_queues_nothing(): void
    {
        $this->limitedTranslator(1);
        $this->assertSame(200, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());

        $this->assertLimitReached($this->call('/folio/post/p1/_ai/queue', ['locale' => 'de', 'scope' => 'needed']), 'queue');
        $this->assertSame([], $this->session->container()->get(JobStore::class)->recent(50), 'nothing queued');
    }

    #[RunInSeparateProcess]
    public function test_a_run_step_over_the_limit_shows_the_notice_with_429(): void
    {
        $this->working('post', 'p2', ['title' => ['en' => 'World'], 'slug' => ['en' => 'world'], '_version' => 1]);
        $this->limitedTranslator(1);
        $htmx = function (string $uri, array $body = []): ResponseInterface {
            $request = (new Psr17Factory())->createServerRequest('POST', $uri)->withHeader('Sec-Fetch-Site', 'same-origin')->withHeader('HX-Request', 'true')
                ->withParsedBody($body + ['_csrf_token' => $this->token]);

            return $this->cookieJar()->send($this->session, $request);
        };
        $plan = $this->call('/folio/post/_ai/run', ['step' => 'estimate', 'locales' => ['de'], 'scope' => 'needed']);
        preg_match('#/folio/post/_ai/jobs/([0-9a-f]{16})/start#', (string) $plan->getBody(), $m);
        $id = $m[1];
        $this->assertSame(200, $htmx("/folio/post/_ai/jobs/{$id}/start")->getStatusCode());
        $this->assertSame(200, $htmx("/folio/post/_ai/jobs/{$id}/step")->getStatusCode());

        $res = $htmx("/folio/post/_ai/jobs/{$id}/step");

        $this->assertSame(429, $res->getStatusCode(), (string) $res->getBody());
        $retry = (int) $res->getHeaderLine('Retry-After');
        $this->assertGreaterThan(0, $retry);
        $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $html = (string) $res->getBody();
        $minutes = (int) ceil($retry / 60);
        $this->assertStringContainsString("You have reached your limit of 1 AI translations. You can translate again in {$minutes} min.", $html);
        $this->assertStringContainsString('class="folio-notice is-warning" role="status" data-folio-ai-limit', $html);
        $this->assertStringContainsString('hx-post="/folio/post/_ai/jobs/' . $id . '/step" hx-trigger="load delay:' . $retry . 's"', $html, 'polls again after Retry-After');
        $job = $this->session->container()->get(JobStore::class)->get($id);
        $this->assertSame('running', $job->state, 'the job waits, it is not stopped');
        $this->assertNull($job->message);
        $this->assertSame(['done', 'pending'], array_column($job->items, 'status'));
        $this->assertCount(1, $this->fake->requests());

        // Continue checks the budget too: still none left.
        $this->assertSame(429, $htmx("/folio/post/_ai/jobs/{$id}/start")->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function test_403_without_permission(): void
    {
        $this->staff('editor');
        $this->assertSame(403, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode(), 'edit without ai.translate');
        $this->assertSame(403, $this->call('/folio/post/p1/_ai/estimate', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode());
        $this->assertCount(0, $this->fake->requests());
    }

    #[RunInSeparateProcess]
    public function test_403_without_edit_permission(): void
    {
        $this->staff('reader');
        $this->assertSame(403, $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed'])->getStatusCode(), 'ai.translate without post.edit');
    }

    #[RunInSeparateProcess]
    public function test_translator_may_suggest(): void
    {
        $this->staff('translator');
        $res = $this->call('/folio/post/p1/_ai/suggest', ['locale' => 'de', 'scope' => 'needed']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $this->assertSame('DE:Hello', self::json($res)['texts']['title']['text']);
    }

    public function test_suggest_releases_the_session_before_asking_the_provider(): void
    {
        // A file session stays locked while it is open: every other request of the same browser
        // would wait for the minutes a translation takes.
        $closed = false;
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())->method('close')->willReturnCallback(static function () use (&$closed): void {
            $closed = true;
        });
        $echo = self::echo();
        $asked = 0;
        $this->script = [function (AiRequest $r) use (&$closed, &$asked, $echo) {
            $asked++;
            $this->assertTrue($closed, 'the session is closed before the provider is asked');

            return $echo($r);
        }];
        $controller = $this->aiApp()->container()->get(AiTranslateController::class);
        $request = (new Psr17Factory())->createServerRequest('POST', '/folio/post/p1/_ai/suggest')->withHeader('Sec-Fetch-Site', 'same-origin')
            ->withParsedBody(['locale' => 'de', 'scope' => 'needed'])
            ->withAttribute('type', 'post')
            ->withAttribute('id', 'p1')
            ->withAttribute(SessionInterface::class, $session);

        $res = $controller->suggest($request);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $this->assertGreaterThan(0, $asked);
    }

    public function test_the_german_background_hint_names_the_stop_button(): void
    {
        $de = require dirname(__DIR__, 2) . '/lang/de/folio.php';

        $this->assertStringContainsString($de['ai_run']['stop'], $de['ai_run']['running_background']);
    }
}
