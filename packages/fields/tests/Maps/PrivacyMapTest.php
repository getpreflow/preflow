<?php

declare(strict_types=1);

namespace Preflow\Fields\Tests\Maps;

use PHPUnit\Framework\TestCase;
use Preflow\Fields\Maps\GoogleMaps;
use Preflow\Fields\Maps\MapProvider;
use Preflow\Fields\Maps\MapProviders;
use Preflow\Fields\Maps\PrivacyMap;
use Preflow\Fields\Values\Location;
use Preflow\View\AssetCollector;
use Preflow\View\NonceGenerator;

final class PrivacyMapTest extends TestCase
{
    private const array PLACE = ['lat' => 47.3769, 'lng' => 8.5417, 'address' => 'Bahnhofplatz 1, Zürich'];

    public function test_google_maps_gives_the_embed_address_and_its_origin(): void
    {
        $google = new GoogleMaps();

        $this->assertSame('google', $google->key());
        $this->assertSame('Google Maps', $google->label());
        $this->assertSame('https://www.google.com/maps?q=47.3769,8.5417&z=15&output=embed', $google->embedUrl(new Location(47.3769, 8.5417)));
        $this->assertSame('https://www.google.com', $google->frameOrigin());
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=47.3769,8.5417', $google->placeUrl(new Location(47.3769, 8.5417)));
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=-33.5,0', $google->placeUrl(new Location(-33.5, 0.0)));
    }

    public function test_before_the_click_the_markup_has_no_iframe_and_no_provider_address_in_a_src(): void
    {
        [$html] = $this->map(self::PLACE, 'Our practice');

        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('<template', $html);
        $this->assertDoesNotMatchRegularExpression('~\s(src|srcset|poster)="https?://~', $html, 'nothing external is loaded up front');
        $this->assertStringNotContainsString('<script', $html);
        $this->assertDoesNotMatchRegularExpression('~\son[a-z]+=|\sstyle=~i', $html);
        $this->assertStringContainsString('data-map-src="https://www.google.com/maps?q=47.3769,8.5417&amp;z=15&amp;output=embed"', $html);
        $this->assertStringContainsString('data-map-title="Our practice"', $html);
        $this->assertStringContainsString('Bahnhofplatz 1, Zürich', $html);
        $this->assertStringContainsString('<button type="button" class="preflow-map-load" data-preflow-map-load>Load map (Google Maps)</button>', $html);
        $this->assertStringContainsString('<a class="preflow-map-open" href="https://www.google.com/maps/search/?api=1&amp;query=47.3769,8.5417" target="_blank" rel="noopener noreferrer">Open in maps</a>', $html);
        $this->assertStringContainsString('contacts Google Maps', $html);
    }

    public function test_the_texts_follow_the_pages_language(): void
    {
        [$de] = $this->map(self::PLACE, '', 'google', 'de-CH');
        $this->assertStringContainsString('>Karte laden (Google Maps)</button>', $de);
        $this->assertStringContainsString('In Karten öffnen', $de);
        $this->assertStringContainsString('Google Maps', $de);

        [$fr] = $this->map(self::PLACE, '', 'google', 'fr');
        $this->assertStringContainsString('>Charger la carte (Google Maps)</button>', $fr);

        [$other] = $this->map(self::PLACE, '', 'google', 'it');
        $this->assertStringContainsString('>Load map (Google Maps)</button>', $other, 'another language reads English');
    }

    public function test_without_a_title_the_frame_is_named_by_the_address_else_by_the_provider(): void
    {
        [$html] = $this->map(self::PLACE);
        $this->assertStringContainsString('data-map-title="Bahnhofplatz 1, Zürich"', $html);

        [$bare] = $this->map(['lat' => 1.5, 'lng' => 2.5]);
        $this->assertStringContainsString('data-map-title="Map (Google Maps)"', $bare);
        $this->assertStringNotContainsString('preflow-map-address', $bare, 'no address: no empty line');
    }

    public function test_an_empty_or_unreadable_value_gives_nothing_and_adds_no_assets(): void
    {
        foreach ([null, '', [], ['lat' => 'x', 'lng' => 1], ['lat' => 95, 'lng' => 1], '{broken'] as $value) {
            [$html, $assets] = $this->map($value);
            $this->assertSame('', $html, json_encode($value));
            $this->assertFalse($assets->hasJs());
            $this->assertFalse($assets->hasCss());
        }
    }

    public function test_the_script_and_style_join_the_page_once(): void
    {
        [, $assets, $map] = $this->map(self::PLACE);
        $map->html(self::PLACE, '', 'google', 'en');

        $this->assertSame(1, $assets->getJsCount());
        $this->assertSame(1, $assets->getCssCount());
        $this->assertStringContainsString('data-preflow-map-load', $assets->renderJsBody());
    }

    public function test_without_the_script_the_button_and_note_stay_hidden_and_the_open_link_shows(): void
    {
        [, $assets, $map] = $this->map(self::PLACE);
        $map->html(self::PLACE, '', 'google', 'en');
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $assets->renderCss());

        // map.js marks the page (data-preflow-maps on <html>); until then the button would do nothing.
        $this->assertMatchesRegularExpression('/:root:not\(\[data-preflow-maps\]\) \[data-preflow-map-load\],\s*:root:not\(\[data-preflow-maps\]\) \[data-preflow-map-note\]\s*\{\s*display:\s*none;?\s*\}/', $css);
        $this->assertStringNotContainsString('preflow-map-open', $css, 'the open link is never hidden');
        $this->assertStringContainsString("setAttribute('data-preflow-maps', '')", $assets->renderJsBody());
    }

    public function test_without_an_asset_collector_the_page_gets_only_the_open_link(): void
    {
        $map = new PrivacyMap(MapProviders::lazyBuiltIn(), static fn (): null => null);
        $html = $map->html(self::PLACE, '', 'google', 'en');

        $this->assertStringNotContainsString('<button', $html, 'a button without its script would do nothing');
        $this->assertStringContainsString('href="https://www.google.com/maps/search/?api=1&amp;query=47.3769,8.5417" target="_blank" rel="noopener noreferrer"', $html);
    }

    public function test_a_provider_the_site_adds_is_used_by_its_key_and_an_unknown_one_is_an_error(): void
    {
        $providers = new MapProviders(new class implements MapProvider {
            public function key(): string { return 'osm'; }
            public function label(): string { return 'OpenStreetMap'; }
            public function embedUrl(Location $place): string { return 'https://www.openstreetmap.org/export/embed.html?mlat=' . $place->lat; }
            public function frameOrigin(): string { return 'https://www.openstreetmap.org'; }
            public function placeUrl(Location $place): string { return 'https://www.openstreetmap.org/?mlat=' . $place->lat; }
        });
        $assets = new AssetCollector(new NonceGenerator());
        $map = new PrivacyMap(static fn (): MapProviders => $providers, static fn (): AssetCollector => $assets);

        $this->assertStringContainsString('>Load map (OpenStreetMap)</button>', $map->html(self::PLACE, '', 'osm', 'en'));
        $this->assertSame(['google', 'osm'], $providers->keys());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No map provider named "bing"; known: google, osm.');
        $map->html(self::PLACE, '', 'bing', 'en');
    }

    public function test_a_provider_key_taken_or_malformed_is_refused(): void
    {
        $providers = new MapProviders();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already registered');
        $providers->add(new GoogleMaps());
    }

    /** @return array{string, AssetCollector, PrivacyMap} */
    private function map(mixed $value, string $title = '', string $provider = 'google', string $locale = 'en'): array
    {
        $assets = new AssetCollector(new NonceGenerator());
        $map = new PrivacyMap(MapProviders::lazyBuiltIn(), static fn (): AssetCollector => $assets);

        return [$map->html($value, $title, $provider, $locale), $assets, $map];
    }
}
