<?php

declare(strict_types=1);

namespace Preflow\Fields\Maps;

use Preflow\Fields\Values\Location;

/**
 * A map host the click-to-load map (location_map()) can show: the address of its embeddable map
 * for a place, loaded only after a visitor clicks (never before: see PrivacyMap).
 *
 * Google Maps is built in (GoogleMaps). A site adds another host by implementing this and adding
 * it to the MapProviders in a service provider's boot()
 * ($container->get(MapProviders::class)->add(new MyMaps())); a template picks it by its key:
 * `location_map(place, "", "mymaps")`. The site's Content-Security-Policy must allow
 * frameOrigin() in `frame-src`; the map function adds nothing to the headers.
 *
 * @since 0.100.0
 */
interface MapProvider
{
    /** The provider's name in templates ("google"): lowercase letters, digits, - and _. */
    public function key(): string;

    /** The provider's name for people ("Google Maps"), used in the button and the note. */
    public function label(): string;

    /** The address of the embeddable map of $place: the iframe's src, loaded only after a click. */
    public function embedUrl(Location $place): string;

    /** The address of the place on the provider's own site or app: the "Open in maps" link, which opens in a new tab and loads nothing until clicked. */
    public function placeUrl(Location $place): string;

    /** The origin the iframe loads from ("https://www.google.com"): what the site allows in `frame-src`. */
    public function frameOrigin(): string;
}
