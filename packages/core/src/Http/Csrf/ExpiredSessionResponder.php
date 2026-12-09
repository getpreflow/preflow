<?php

declare(strict_types=1);

namespace Preflow\Core\Http\Csrf;

use Nyholm\Psr7\Response;
use Preflow\Core\Http\Hypermedia\ActionCall;
use Preflow\Core\Http\Hypermedia\DrivesComponentActions;
use Preflow\Core\Http\OldInput;
use Preflow\Core\Http\Session\SessionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The framework's answer to a POST whose session expired, when the site has no
 * ExpiredSessionHandler of its own. The request is never applied: nothing runs in the
 * visitor's name (a remember-me cookie could sign them in again), so the data waits for
 * one more click from a page with a fresh token. A form is sent back with a warning and
 * its fields kept as old input (never a component call's state and token fields; except on the paths and fields config/csrf.php forget_input and
 * forget_fields name, for forms that promise to store nothing); htmx reloads the page; JSON
 * clients get a 409.
 */
final class ExpiredSessionResponder
{
    public const string TRANSLATION_KEY = 'csrf.session_expired';

    private const array MESSAGES = [
        'en' => 'Your session had expired. Please send the form again.',
        'de' => 'Deine Sitzung war abgelaufen. Bitte sende das Formular noch einmal.',
        'fr' => 'Votre session avait expiré. Veuillez renvoyer le formulaire.',
        'it' => 'La sessione era scaduta. Invia di nuovo il modulo.',
    ];

    private readonly ?string $appOrigin;

    /**
     * @param string    $defaultLocale app.locale, when the request carries none
     * @param ?\Closure $translator    fn(): ?\Preflow\I18n\Translator; a site's text for
     *                                 csrf.session_expired wins over the built-in one
     * @param ?string   $appUrl        app.url: its origin counts as this site's (behind a TLS proxy
     *                                 the request itself looks like http://...)
     * @param ?CsrfConfig $config      where and which fields are never kept (forget_input, forget_fields; since 0.78)
     */
    public function __construct(
        private readonly string $defaultLocale = 'en',
        private readonly ?\Closure $translator = null,
        ?string $appUrl = null,
        private readonly ?\Preflow\Core\Http\Hypermedia\HypermediaProtocols $hypermedia = null,
        private readonly ?CsrfConfig $config = null,
    ) {
        $this->appOrigin = $appUrl !== null ? OriginCheck::normalize($appUrl) : null;
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        // A hypermedia client's request (htmx, or the app's driver) reloads the page instead
        $client = $this->hypermedia?->for($request);
        $fragment = $client !== null && $client->isFragmentRequest($request);

        if (!$fragment && str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json')) {
            return new Response(409, ['Content-Type' => 'application/json'], json_encode(['error' => 'session_expired'], JSON_THROW_ON_ERROR));
        }

        $session = $request->getAttribute(SessionInterface::class);
        if ($session instanceof SessionInterface) {
            $body = $request->getParsedBody();
            if (is_array($body) && !($this->config?->forgetsInputOf($request->getUri()->getPath()) ?? false)) {
                // A component call's own fields (its state and token) are plumbing, never the visitor's input.
                OldInput::keep($session, $body, [
                    ...($this->config->forgetFields ?? []),
                    DrivesComponentActions::STATE_FIELD,
                    ActionCall::TOKEN_FIELD,
                ]);
            }
            $session->flash('warning', $this->message($request));
        }

        if ($fragment) {
            return $client->navigate(new Response(204), null);
        }

        return new Response(303, ['Location' => $this->back($request)]);
    }

    private function message(ServerRequestInterface $request): string
    {
        $locale = $request->getAttribute('locale');
        $locale = is_string($locale) && $locale !== '' ? $locale : $this->defaultLocale;

        $translator = $this->translator !== null ? ($this->translator)() : null;
        if ($translator !== null && $translator->has(self::TRANSLATION_KEY, $locale)) {
            return $translator->get(self::TRANSLATION_KEY, [], $locale);
        }

        $language = strtolower(strtok($locale, '-_') ?: $locale);

        return self::MESSAGES[$language] ?? self::MESSAGES['en'];
    }

    /** The Referer's path and query when it is a page of this site (app.url or the request's origin), else the home page. */
    private function back(ServerRequestInterface $request): string
    {
        $referer = $request->getHeaderLine('Referer');
        $source = OriginCheck::normalize($referer);
        $own = OriginCheck::normalize((string) $request->getUri()->withPath('')->withQuery('')->withFragment(''));
        if ($source === null || ($source !== $own && $source !== $this->appOrigin)) {
            return '/';
        }

        $path = (string) parse_url($referer, PHP_URL_PATH);
        $query = (string) parse_url($referer, PHP_URL_QUERY);
        // "//host/..." (or "/\host", which browsers read the same) would leave the site.
        $path = '/' . ltrim($path, '/\\');

        return $path . ($query !== '' ? '?' . $query : '');
    }
}
