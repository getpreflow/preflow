<?php

declare(strict_types=1);

namespace Preflow\Folio\Http;

use Nyholm\Psr7\Response;
use Preflow\Core\Context\Contexts;
use Preflow\Data\DataManager;
use Preflow\Data\TypeDefinition;
use Preflow\Folio\Content\DraftRecordFactory;
use Preflow\Folio\Content\FrontendResolver;
use Preflow\Folio\Content\TypeCatalog;
use Preflow\Publishing\Publisher;
use Preflow\Publishing\PreviewLinks;
use Preflow\Publishing\PublishState;
use Preflow\Publishing\RecordWriter;
use Preflow\Publishing\SaveOptions;
use Preflow\Publishing\VersionConflict;
use Preflow\Publishing\WriteKind;
use Preflow\Validation\ValidationException;
use Preflow\View\TemplateEngineInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Publishing actions besides the form save: autosave, unpublish, discard, restore, share links. */
final class PublishingController
{
    public function __construct(
        private readonly TypeCatalog $catalog,
        private readonly Publisher $publisher,
        private readonly string $prefix,
        private readonly DataManager $dm,
        private readonly DraftRecordFactory $drafts,
        private readonly TemplateEngineInterface $engine,
        /** Autosave and restore save through it (since 0.71). */
        private readonly RecordWriter $writer,
        private readonly ?PreviewLinks $links = null,
        private readonly ?FrontendResolver $resolver = null,
        private readonly ?\Preflow\Auth\Access\Access $access = null,
    ) {}

    /**
     * Save the working copy from the form (no rules, no uploads) through the RecordWriter (the
     * type's save hooks run; saved by someone who may not publish, a pending schedule is cancelled)
     * and answer with the header's save state plus the new _version (out-of-band), so the editor's
     * next save is not taken for a conflict.
     */
    public function autosave(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $id] = $this->target($request);
        $current = $type !== null ? $this->dm->findType($type, $id) : null;
        if ($type === null || $current === null) {
            return NotFound::response($request, \Preflow\Folio\FolioText::get('folio.errors.not_found'));
        }

        $typeDef = $current->getType();
        $body = (array) $request->getParsedBody();
        $locale = is_string($body['_locale'] ?? null) ? $body['_locale'] : $typeDef->locales->default;
        $record = $this->drafts->build($typeDef, $request, $current->toArray(), $locale, writeUploads: false);
        // A page's layout or areas the core refused (0.92): not saved, said as any refusal is, so no
        // area edit is dropped silently; the record then holds them as posted, not as they may be stored.
        $refused = array_filter($this->drafts->buildErrors(), static fn (string $key): bool => $key === '_layout' || $key === '_areas' || str_starts_with($key, '_areas.'), ARRAY_FILTER_USE_KEY);
        if ($refused !== []) {
            return $this->status(self::refusal('folio.publishing.not_saved_invalid', $typeDef, $refused), null, true);
        }
        $loaded = is_string($body['_version'] ?? null) && ctype_digit($body['_version']) ? (int) $body['_version'] : null;

        try {
            $this->writer->save($record, new SaveOptions(by: self::userId($request), mayPublish: $this->mayPublish($type), loadedVersion: $loaded, kind: WriteKind::Autosave));
        } catch (VersionConflict) {
            return $this->status(\Preflow\Folio\FolioText::get('folio.publishing.not_saved_conflict'), null, true);
        } catch (ValidationException $e) {
            // What a #[BeforeSave] hook or the storage refuses (a taken unique value, an overlong bounded one): the editor keeps its version.
            return $this->status(self::refusal('folio.publishing.not_saved_invalid', $typeDef, $e->errors()), null, true);
        }

        return $this->status(self::stateText($this->publisher->state($record), Contexts::clock()->now()), (int) $record->get('_version'));
    }

    /**
     * Copy a revision into the working copy (publish again to make it live), through the
     * RecordWriter: restored by someone who may not publish, a pending schedule is cancelled with it.
     */
    public function restore(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $id] = $this->target($request);
        $revision = (string) $request->getAttribute('rev', '');
        try {
            $restored = $type !== null ? $this->writer->restore($type, $id, $revision, new SaveOptions(by: self::userId($request), mayPublish: $this->mayPublish($type))) : null;
        } catch (ValidationException $e) {
            \assert($type !== null);
            self::flash($request, 'error', self::refusal('folio.revisions.not_restored', $this->dm->getTypeRegistry()?->get($type), $e->errors()));

            return $this->backToEditor($type, $id);
        }
        if ($type === null || $restored === null) {
            return NotFound::response($request, \Preflow\Folio\FolioText::get('folio.errors.not_found'));
        }

        return $this->backToEditor($type, $id, '?restored=1');
    }

    /**
     * A signed link to the working copy on its real URL, for people who are not logged in. The
     * editor gets the share fragment; a request that accepts JSON (the list's "Copy preview link")
     * gets {url, message, days} to write to the clipboard.
     */
    public function share(ServerRequestInterface $request): ResponseInterface
    {
        // The route asks {type}.edit; asked again here, so no link is made for anyone else (the JSON answer too).
        $type = (string) $request->getAttribute('type', '');
        if ($this->access !== null && !$this->access->can($type . '.edit')) {
            return Forbidden::response($request, $this->engine, $this->prefix, $this->catalog);
        }
        $working = $this->shareable($request);
        if ($working === null) {
            return NotFound::response($request, \Preflow\Folio\FolioText::get('folio.errors.not_found'));
        }

        $nonce = $working->get('_share_token');
        if (!is_string($nonce) || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1) {
            $nonce = $this->rotateShareToken($working);
        }

        $typeDef = $working->getType();
        $locale = ((array) $request->getParsedBody())['_locale'] ?? null;
        $locale = is_string($locale) && $typeDef->locales->has($locale) ? $locale : $typeDef->locales->default;
        $path = $this->resolver?->urlFor($working, $locale);
        $url = $path !== null
            ? self::origin($request) . $path . '?folio_preview=' . $this->links?->create($typeDef->key, (string) $working->getId(), $nonce)
            : null;

        $message = $url === null ? \Preflow\Folio\FolioText::get('folio.publishing.no_url') : null;
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return new Response(200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], (string) json_encode(
                ['url' => $url, 'message' => $message, 'days' => intdiv($this->links?->ttl() ?? 0, 86400)],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ));
        }

        return $this->shareFragment($working, $url, $message);
    }

    /** Rotate the record's share token: every earlier preview link stops working. */
    public function revoke(ServerRequestInterface $request): ResponseInterface
    {
        $working = $this->shareable($request);
        if ($working === null) {
            return NotFound::response($request, \Preflow\Folio\FolioText::get('folio.errors.not_found'));
        }
        $this->rotateShareToken($working);

        return $this->shareFragment($working, null, \Preflow\Folio\FolioText::get('folio.publishing.revoked'));
    }

    /** Who is saving: the signed-in user's id (the activity log's "by"). */
    private static function userId(ServerRequestInterface $request): ?string
    {
        $user = $request->getAttribute(\Preflow\Auth\Authenticatable::class);

        return $user instanceof \Preflow\Auth\Authenticatable ? $user->getAuthId() : null;
    }

    private function mayPublish(string $type): bool
    {
        return $this->access?->can($type . '.publish') ?? true;
    }

    /**
     * The editor's save state (#folio-save-state): "No changes" when the working copy is what is
     * live, else "Draft saved 19:37" right after a save at that time, or "Saved · not published"
     * when the page is loaded (the time of the last save is not kept).
     *
     * @since 0.75
     */
    public static function stateText(PublishState $state, ?\DateTimeInterface $savedAt = null): string
    {
        return match (true) {
            $state === PublishState::Published => \Preflow\Folio\FolioText::get('folio.publishing.no_changes'),
            $savedAt !== null => \Preflow\Folio\FolioText::get('folio.publishing.draft_saved', ['time' => $savedAt->format('H:i')]),
            default => \Preflow\Folio\FolioText::get('folio.publishing.saved_not_published'),
        };
    }

    public function unpublish(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $id] = $this->target($request);
        if ($type === null) {
            return NotFound::response($request, \Preflow\Folio\FolioText::get('folio.errors.unknown_type'));
        }
        // "Send its old links to…": none chosen leaves them answering 404.
        // 0.102: a record that stays published (a singleton, a type's home) is refused, with the reason.
        $refusal = $this->publisher->unpublishRefusal($type, $id);
        if ($refusal !== null) {
            self::flash($request, 'error', \Preflow\Folio\FolioText::get($refusal->key, $refusal->params));

            return $this->backToEditor($type, $id);
        }
        $target = \Preflow\Folio\Redirects\RemovalTarget::parse(((array) $request->getParsedBody())['_redirect_to'] ?? null, $this->resolver);
        $this->publisher->unpublish($type, $id, $target, self::userId($request));

        // From the list's row menu: back to the same view (its posted "_query", read and checked again).
        if ((((array) $request->getParsedBody())['_from'] ?? null) === 'list' && $this->catalog->get($type)?->singleton !== true) {
            $def = $this->dm->getTypeRegistry()->get($type);
            $view = \Preflow\Folio\Content\ListQuery::fromPosted($request, $def, $this->catalog->get($type)?->list ?? [], true, $this->dm->changeDateOf($def) !== null);

            return new Response(302, ['Location' => $view->url($this->prefix . '/' . $type)]);
        }

        return $this->backToEditor($type, $id);
    }

    public function discard(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $id] = $this->target($request);
        if ($type === null) {
            return NotFound::response($request, \Preflow\Folio\FolioText::get('folio.errors.unknown_type'));
        }
        try {
            $this->writer->discard($type, $id, new SaveOptions(by: self::userId($request), mayPublish: $this->mayPublish($type)));
        } catch (ValidationException $e) {
            self::flash($request, 'error', self::refusal('folio.publishing.not_discarded', $this->dm->getTypeRegistry()?->get($type), $e->errors()));
        }

        return $this->backToEditor($type, $id);
    }

    private function shareable(ServerRequestInterface $request): ?\Preflow\Data\DynamicRecord
    {
        [$type, $id] = $this->target($request);
        if ($type === null || $this->links === null || !$this->links->enabled() || $this->resolver?->routeFor($type) === null) {
            return null;
        }

        return $this->dm->findType($type, $id);
    }

    /** The share token is not content: changing it does not bump _version. */
    private function rotateShareToken(\Preflow\Data\DynamicRecord $working): string
    {
        $nonce = bin2hex(random_bytes(16));
        $working->set('_share_token', $nonce);
        // Only the token, without a new version (a save would bump it).
        $this->publisher->saveSystemKeys($working->getType()->key, (string) $working->getId(), ['_share_token' => $nonce]);

        return $nonce;
    }

    private function shareFragment(\Preflow\Data\DynamicRecord $working, ?string $url, ?string $message): ResponseInterface
    {
        $base = $this->prefix . '/' . $working->getType()->key . '/' . rawurlencode((string) $working->getId());

        return new Response(200, ['Content-Type' => 'text/html; charset=UTF-8'], $this->engine->render('@folio/admin/publishing/share.twig', [
            'url' => $url,
            'message' => $message,
            'days' => intdiv($this->links?->ttl() ?? 0, 86400),
            'revoke_url' => $base . '/share/revoke',
        ]));
    }

    /**
     * A refused write's text: the first field error with the field's label ("Not saved — Slug: This value is already taken.").
     *
     * @param array<string, list<string>> $errors
     */
    private static function refusal(string $key, ?TypeDefinition $def, array $errors): string
    {
        $first = (string) array_key_first($errors);
        [$name, $locale] = array_pad(explode('.', $first, 2), 2, null);
        $field = $def?->fields[$name] ?? null;
        $label = \Preflow\Folio\FolioText::label($field?->label ?? ucfirst(str_replace('_', ' ', $name)));
        if ($name === '_layout' || $name === '_areas') {
            // A page's layout and areas (0.92), as the change list names them; the message names the area.
            $label = \Preflow\Folio\FolioText::get($name === '_layout' ? 'folio.form.change_layout' : 'folio.form.change_areas');
        } elseif ($locale !== null) {
            $label .= ' (' . strtoupper($locale) . ')';
        }

        return \Preflow\Folio\FolioText::get($key, ['field' => $label, 'message' => (string) ($errors[$first][0] ?? '')]);
    }

    private static function flash(ServerRequestInterface $request, string $type, string $message): void
    {
        $session = $request->getAttribute(\Preflow\Core\Http\Session\SessionInterface::class);
        if ($session instanceof \Preflow\Core\Http\Session\SessionInterface) {
            $session->flash($type, $message);
        }
    }

    private static function origin(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();

        return $uri->getHost() !== ''
            ? $uri->getScheme() . '://' . $uri->getHost() . ($uri->getPort() !== null ? ':' . $uri->getPort() : '')
            : '';
    }

    private function status(string $text, ?int $version, bool $conflict = false): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/html; charset=UTF-8'], $this->engine->render('@folio/admin/publishing/status.twig', [
            'text' => $text,
            'version' => $version,
            'conflict' => $conflict,
        ]));
    }

    /** @return array{0: string|null, 1: string} the type (null unless it publishes) and id */
    private function target(ServerRequestInterface $request): array
    {
        $type = (string) $request->getAttribute('type', '');
        $id = (string) $request->getAttribute('id', '');

        return [$this->catalog->has($type) && $this->publisher->enabled($type) ? $type : null, $id];
    }

    private function backToEditor(string $type, string $id, string $query = ''): ResponseInterface
    {
        $url = $this->catalog->get($type)?->singleton === true
            ? $this->prefix . '/' . $type
            : $this->prefix . '/' . $type . '/' . rawurlencode($id) . '/edit';

        return new Response(302, ['Location' => $url . $query]);
    }
}
