<?php

declare(strict_types=1);

namespace Preflow\Testing\Tests\Fixtures\State;

use Preflow\Components\Component;
use Preflow\Core\Http\Session\SessionInterface;
use Preflow\Htmx\Guarded;
use Psr\Http\Message\ServerRequestInterface;

/** A component without state that keeps a name in the visitor's session and says it back. */
final class Remember extends Component implements Guarded
{
    public string $line = 'nobody';

    public function actions(): array
    {
        return ['keep', 'say'];
    }

    public function authorize(string $action, ServerRequestInterface $request): void
    {
        $session = $request->getAttribute(SessionInterface::class);
        if ($action === 'keep' && $session instanceof SessionInterface) {
            $session->set('remembered', 'ada');
        }
        $this->line = $session instanceof SessionInterface ? (string) $session->get('remembered', 'nobody') : 'no session';
    }

    public function actionKeep(): void
    {
    }

    public function actionSay(): void
    {
    }

    public function getTemplatePath(string $extension = 'twig'): string
    {
        return __DIR__ . '/Remember.' . $extension;
    }
}
