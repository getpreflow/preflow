<?php

declare(strict_types=1);

namespace Preflow\Core\Context\Preview;

use Preflow\Core\Context\Facet;

/**
 * The facet of a context rendered under a preview token (PreviewToken::grant(), PreviewClaims::apply()):
 * it holds the token only so the render can hand it on to its follow-up requests (component URLs,
 * hx-headers). Never the public default, so the page cache neither stores nor serves such a render.
 *
 * Since 0.104 it may also hold the CSRF token of the staff member's session: a preview renders on a
 * clean request without that session, yet its component calls are posted by the staff member's
 * browser, with that session, so they must send its token to pass the CSRF check.
 *
 * The token never leaves it: a dump shows it masked, json_encode() and memo keys show only
 * 'preview', and serialize() leaves it out (a restored grant has none: token() is null).
 *
 * @since 0.81.0
 */
final readonly class PreviewGrant implements Facet
{
    /**
     * @param ?string $csrfToken the CSRF token of the staff member's session, which the preview's
     *        component calls send (@since 0.104.0)
     */
    public function __construct(
        #[\SensitiveParameter] private ?string $token,
        #[\SensitiveParameter] private ?string $csrfToken = null,
    ) {}

    /** The token to re-emit; null for a grant restored from serialize(), which re-emits nothing. */
    public function token(): ?string
    {
        return $this->token;
    }

    /**
     * The CSRF token of the staff member's session, for the preview's component calls; null when
     * none was given or for a grant restored from serialize().
     *
     * @since 0.104.0
     */
    public function csrfToken(): ?string
    {
        return $this->csrfToken;
    }

    public function isPublicDefault(): bool
    {
        return false;
    }

    public function memoKey(): string
    {
        return 'preview';
    }

    /** @return array{} the token is never serialized */
    public function __serialize(): array
    {
        return [];
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->token = null;
        $this->csrfToken = null;
    }

    /** @return array{token: ?string, csrfToken: ?string} masked */
    public function __debugInfo(): array
    {
        return ['token' => $this->token === null ? null : '[hidden]', 'csrfToken' => $this->csrfToken === null ? null : '[hidden]'];
    }
}
