<?php

declare(strict_types=1);

namespace Preflow\Core\Http;

/**
 * The response observers, in the order added. The container holds one; a provider adds its
 * observer in register() or boot():
 *
 *     $container->get(ResponseObservers::class)->add(new CountVisits(...));
 *
 * The kernel takes the registry when boot ends, and only when it holds an observer: an app
 * without one pays nothing per request. So when no observer was added by the end of boot, one
 * added later is never called; when one was, the kernel holds this registry and also calls
 * observers added after boot.
 *
 * @since 0.98.0
 */
final class ResponseObservers
{
    /** @var list<ResponseObserver> */
    private array $observers = [];

    public function add(ResponseObserver $observer): void
    {
        $this->observers[] = $observer;
    }

    /** @return list<ResponseObserver> */
    public function all(): array
    {
        return $this->observers;
    }
}
