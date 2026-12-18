<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Events\Fixtures;

use Preflow\Analytics\Events\AnalyticsEvents;
use Preflow\Components\Component;

/** A form as an app writes one: its action records an event through the injected AnalyticsEvents. */
final class SignupForm extends Component
{
    public bool $done = false;

    public function __construct(private readonly AnalyticsEvents $events)
    {
    }

    public function actions(): array
    {
        return ['signup'];
    }

    /** @param array<string, mixed> $params */
    public function actionSignup(array $params = []): void
    {
        $this->events->record('signup', ['plan' => 'pro']);
        $this->done = true;
    }
}
