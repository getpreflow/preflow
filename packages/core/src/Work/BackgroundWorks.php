<?php

declare(strict_types=1);

namespace Preflow\Core\Work;

/**
 * The background work registered for pages:work, in the order added. The container holds one; a
 * provider adds its work in register() or boot():
 *
 *     $container->get(BackgroundWorks::class)->add(new PruneOldRows(...));
 *
 * @since 0.98.0
 */
final class BackgroundWorks
{
    /** @var list<BackgroundWork> */
    private array $works = [];

    public function add(BackgroundWork $work): void
    {
        $this->works[] = $work;
    }

    /** @return list<BackgroundWork> */
    public function all(): array
    {
        return $this->works;
    }
}
