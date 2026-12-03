<?php

declare(strict_types=1);

namespace Preflow\Fields\Maps;

use Preflow\Fields\Values\Location;

/**
 * The built-in map host: Google Maps' embeddable map (no API key), centred on the place with a
 * marker, at street level (zoom 15).
 *
 * @since 0.100.0
 */
final class GoogleMaps implements MapProvider
{
    public function key(): string
    {
        return 'google';
    }

    public function label(): string
    {
        return 'Google Maps';
    }

    public function embedUrl(Location $place): string
    {
        return 'https://www.google.com/maps?q=' . Location::coordinate($place->lat) . ',' . Location::coordinate($place->lng) . '&z=15&output=embed';
    }

    public function placeUrl(Location $place): string
    {
        return 'https://www.google.com/maps/search/?api=1&query=' . Location::coordinate($place->lat) . ',' . Location::coordinate($place->lng);
    }

    public function frameOrigin(): string
    {
        return 'https://www.google.com';
    }
}
