<?php

declare(strict_types=1);

namespace Preflow\Core\Tests\Integration\Fixtures;

use Preflow\Core\Context\Facet;

/** A tenant, as a render context facet (the example from the core README). */
final readonly class TenantFacet implements Facet
{
    public function __construct(public string $tenant) {}

    public function isPublicDefault(): bool
    {
        return false;
    }

    public function memoKey(): string
    {
        return 'tenant:' . $this->tenant;
    }
}
