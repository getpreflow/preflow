<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration\Fixtures;

use Preflow\Components\Component;
use Preflow\Components\State;
use Preflow\Core\Context\Contexts;

/** A component that records the tenant facet it sees in mount() (it has #[State], so mount() runs) and in its action. */
final class FacetProbe extends Component
{
    /** @var array<string, ?string> where the tenant was read: 'mount', 'action' */
    public static array $seen = [];

    #[State] public string $note = '';

    public function mount(): void
    {
        self::$seen['mount'] = Contexts::current()->get(TenantFacet::class)?->tenant;
    }

    public function actions(): array
    {
        return ['touch'];
    }

    public function actionTouch(array $params = []): void
    {
        self::$seen['action'] = Contexts::current()->get(TenantFacet::class)?->tenant;
    }
}
