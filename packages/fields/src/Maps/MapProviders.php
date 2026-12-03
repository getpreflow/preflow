<?php

declare(strict_types=1);

namespace Preflow\Fields\Maps;

/**
 * The map hosts the site knows: Google Maps, and those the site adds (add()). FieldsServiceProvider
 * binds one for the app; a site adds its own in a service provider's boot().
 *
 * @since 0.100.0
 */
final class MapProviders
{
    /** @var array<string, MapProvider> */
    private array $providers = [];

    public function __construct(MapProvider ...$added)
    {
        $this->providers = ['google' => new GoogleMaps()];
        foreach ($added as $provider) {
            $this->add($provider);
        }
    }

    /**
     * Adds a map host a template may name.
     *
     * @throws \LogicException for a key that is taken or malformed
     */
    public function add(MapProvider $provider): void
    {
        $key = $provider->key();
        if (preg_match('/^[a-z0-9_-]+\z/', $key) !== 1) {
            throw new \LogicException('A MapProvider\'s key is lowercase letters, digits, - and _; "' . $key . '" is not.');
        }
        if (isset($this->providers[$key])) {
            throw new \LogicException('A MapProvider with the key "' . $key . '" is already registered; give yours another key.');
        }
        $this->providers[$key] = $provider;
    }

    public function get(string $key): ?MapProvider
    {
        return $this->providers[$key] ?? null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->providers);
    }

    /**
     * A closure that gives the built-in providers, made on its first call and kept by the closure:
     * the default where no app registry is given.
     *
     * @return \Closure(): self
     */
    public static function lazyBuiltIn(): \Closure
    {
        $providers = null;

        return static function () use (&$providers): self {
            return $providers ??= new self();
        };
    }
}
