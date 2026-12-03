<?php

declare(strict_types=1);

namespace Preflow\Fields\Maps;

use Preflow\Fields\Values\Location;
use Preflow\View\AssetCollector;
use Preflow\View\JsPosition;

/**
 * The click-to-load map (what location_map() prints): the address, a button the visitor clicks to
 * load the provider's map, a note that loading contacts the provider, and a link that opens the
 * place on the provider's site in a new tab (loads nothing until clicked). Before the click the page holds no iframe and no provider address in any src: the map's address waits in a data attribute, and the script
 * (assets/map.js) makes the iframe on the click.
 *
 *     <div class="preflow-map" data-preflow-map data-provider="google" data-map-src="…" data-map-title="…">
 *       <p class="preflow-map-address">Bahnhofplatz 1, Zürich</p>   (when there is an address)
 *       <p class="preflow-map-note" data-preflow-map-note>Loading the map contacts Google Maps.</p>
 *       <button type="button" class="preflow-map-load" data-preflow-map-load>Load map (Google Maps)</button>
 *       <a class="preflow-map-open" href="https://www.google.com/maps/search/?api=1&amp;query=47.3769,8.5417" target="_blank" rel="noopener noreferrer">Open in maps</a>
 *     </div>
 *
 * No inline handler and no style attribute: the script and the few layout rules (assets/map.css)
 * come through the page's asset collector with its nonce. The button and the note show only once the
 * script has marked the page (data-preflow-maps on <html>), so a browser without JS sees the address
 * and the open link, no button that does nothing. Without a collector the script could not reach
 * the page, so the box holds the address and the open link only.
 *
 * @since 0.100.0
 */
final class PrivacyMap
{
    /** The texts per language (en, de, fr; any other reads English); :provider is replaced. */
    public const array TEXTS = [
        'en' => ['load' => 'Load map (:provider)', 'note' => 'Loading the map contacts :provider, which may store data about your visit.', 'open' => 'Open in maps', 'title' => 'Map (:provider)'],
        'de' => ['load' => 'Karte laden (:provider)', 'note' => 'Beim Laden der Karte wird :provider kontaktiert; dort können Daten über Ihren Besuch gespeichert werden.', 'open' => 'In Karten öffnen', 'title' => 'Karte (:provider)'],
        'fr' => ['load' => 'Charger la carte (:provider)', 'note' => 'Le chargement de la carte contacte :provider, qui peut enregistrer des données sur votre visite.', 'open' => 'Ouvrir dans Plans', 'title' => 'Carte (:provider)'],
    ];

    /** @var array<string, string> the asset files' contents, read once per instance */
    private array $files = [];

    /**
     * @param \Closure(): MapProviders $providers
     * @param \Closure(): ?AssetCollector $assets
     */
    public function __construct(
        private readonly \Closure $providers,
        private readonly \Closure $assets,
    ) {}

    /**
     * The map box for $value ('' for no place), with the provider named by $provider.
     *
     * @throws \LogicException for a provider key nobody registered
     */
    public function html(mixed $value, string $title, string $provider, string $locale): string
    {
        $place = Location::fromStored($value);
        if ($place === null) {
            return '';
        }
        $providers = ($this->providers)();
        $host = $providers->get($provider);
        if ($host === null) {
            throw new \LogicException('No map provider named "' . $provider . '"; known: ' . implode(', ', $providers->keys()) . '.');
        }
        $text = fn (string $key): string => strtr(self::raw($key, $locale), [':provider' => $host->label()]);
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $assets = ($this->assets)();
        $open = '<a class="preflow-map-open" href="' . $e($host->placeUrl($place)) . '" target="_blank" rel="noopener noreferrer">' . $e($text('open')) . '</a>';
        $address = $place->address !== null ? '<p class="preflow-map-address">' . $e($place->address) . '</p>' : '';

        if ($assets === null) {
            return '<div class="preflow-map" data-provider="' . $e($host->key()) . '">' . $address . $open . '</div>';
        }
        $assets->addCss($this->file('map.css'), 'preflow-map');
        $assets->addJs($this->file('map.js'), JsPosition::Body, 'preflow-map');

        $name = trim($title) !== '' ? trim($title) : ($place->address ?? $text('title'));

        return '<div class="preflow-map" data-preflow-map data-provider="' . $e($host->key()) . '" data-map-src="' . $e($host->embedUrl($place)) . '" data-map-title="' . $e($name) . '">'
            . $address
            . '<p class="preflow-map-note" data-preflow-map-note>' . $e($text('note')) . '</p>'
            . '<button type="button" class="preflow-map-load" data-preflow-map-load>' . $e($text('load')) . '</button>'
            . $open . '</div>';
    }

    private static function raw(string $key, string $locale): string
    {
        $language = strtolower(explode('-', str_replace('_', '-', $locale), 2)[0]);

        return self::TEXTS[$language][$key] ?? self::TEXTS['en'][$key] ?? $key;
    }

    private function file(string $name): string
    {
        return $this->files[$name] ??= (string) file_get_contents(__DIR__ . '/../../assets/' . $name);
    }
}
