<?php

declare(strict_types=1);

namespace Preflow\Auth;

use Preflow\Core\Http\Csrf\CsrfToken;
use Preflow\Core\Http\Csrf\StatelessCsrfToken;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\View\TemplateFunctionDefinition;
use Preflow\View\TemplateExtensionProvider;

final class AuthExtensionProvider implements TemplateExtensionProvider
{
    /**
     * @param SessionInterface|(\Closure(): ?SessionInterface)|null $session the session flash() and
     *        csrf_token() read; a closure gives the current one each time (since 0.81: the current
     *        render's, so an internal render never reads the visitor's)
     */
    public function __construct(
        private readonly AuthManager $authManager,
        private readonly SessionInterface|\Closure|null $session = null,
        private readonly ?Access\Access $access = null,
        /** prints a signed token on pages without a session */
        private readonly ?StatelessCsrfToken $stateless = null,
        /**
         * The token of the current render, when the app has a fuller rule than "the session's, else
         * the stateless one" (a Folio preview posts with the staff session's token): csrf_token() and
         * csrf_field() print what it returns, so they never differ from the token component calls
         * send. Null: the session/stateless rule above (@since 0.104.0)
         *
         * @var (\Closure(): ?string)|null
         */
        private readonly ?\Closure $currentToken = null,
    ) {}

    public function getTemplateFunctions(): array
    {
        return [
            new TemplateFunctionDefinition(
                name: 'auth_user',
                callable: fn () => $this->authManager->user(),
                isSafe: false,
            ),
            new TemplateFunctionDefinition(
                name: 'auth_check',
                callable: fn () => $this->authManager->user() !== null,
                isSafe: true,
            ),
            new TemplateFunctionDefinition(
                name: 'can',
                callable: fn (string $permission, ?object $subject = null): bool => $this->access?->can($permission, $subject) ?? true,
                isSafe: true,
            ),
            new TemplateFunctionDefinition(
                name: 'csrf_token',
                callable: fn () => $this->csrfValue(),
                isSafe: false, // raw string, needs escaping in HTML
            ),
            new TemplateFunctionDefinition(
                name: 'csrf_field',
                callable: fn () => $this->csrfField(),
                isSafe: true, // pre-escaped HTML
            ),
            new TemplateFunctionDefinition(
                name: 'flash',
                callable: fn (string $key, mixed $default = null) => $this->session()?->getFlash($key, $default),
                isSafe: false,
            ),
        ];
    }

    public function getTemplateGlobals(): array
    {
        return [];
    }

    private function session(): ?SessionInterface
    {
        return $this->session instanceof \Closure ? ($this->session)() : $this->session;
    }

    private function csrfValue(): string
    {
        if ($this->currentToken !== null) {
            return ($this->currentToken)() ?? '';
        }

        $session = $this->session();
        $token = $session !== null ? CsrfToken::fromSession($session) : null;
        if ($token !== null) {
            return $token->getValue();
        }

        // No session on this page (a public path): the stateless token, when app.key allows it.
        return $this->stateless?->enabled() === true ? $this->stateless->issue() : '';
    }

    private function csrfField(): string
    {
        $value = $this->csrfValue();
        if ($value === '') {
            return '';
        }
        $escaped = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="_csrf_token" value="' . $escaped . '">';
    }
}
