<?php

declare(strict_types=1);

namespace Preflow\Fields\Icons;

/**
 * The icons of a folder: each `*.svg` file whose name is lowercase letters, digits and dashes
 * (`^[a-z0-9][a-z0-9-]*$`, "arrow-up.svg" is "arrow-up") is an icon; other files are left out. A
 * folder that is not there has no icons.
 *
 * svg() is the file's drawing only (Svg::sanitize()): an allowlist of SVG elements (shapes, groups,
 * definitions, gradients, clips, masks, patterns), without event handler and style attributes and
 * `href`/`xlink:href` that leave the document (only `#…` stays), with `aria-hidden="true"
 * focusable="false"` on the root `<svg>` (the icon is decorative: the text next to it says what it
 * means). A file that is no SVG (does not parse) is ''. A plain comment directly inside the `<svg>`
 * (a licence's attribution) stays.
 *
 * Labels (0.103): an optional `labels.json` in the folder, `{"heart": {"en": "Heart", "de": "Herz"}}`
 * (icon, then language, then label). label() takes the exact locale, then its language (`de-CH` finds
 * `de`), else null. No file, a file that is not valid JSON (one warning, no labels) and labels for
 * icons the folder lacks (ignored) all leave the names working. `labels.json` is never an icon.
 *
 * Names and icons are read once per instance (IconSets keeps one per set).
 *
 * @since 0.100.0
 */
final class FolderIconSet implements IconSet, LabelsIcons
{
    private const string NAME = '/^[a-z0-9][a-z0-9-]*$/';

    /** @var list<string>|null */
    private ?array $names = null;

    /** @var array<string, string> */
    private array $svgs = [];

    /** @var array<string, array<string, string>>|null */
    private ?array $labels = null;

    /**
     * @param (\Closure(string): void)|null $warn told of a labels file that cannot be read (default: silent; since 0.103.0)
     */
    public function __construct(
        private readonly string $directory,
        private readonly ?\Closure $warn = null,
    ) {}

    /** @since 0.103.0 */
    public function label(string $name, string $locale): ?string
    {
        $labels = $this->labels()[$name] ?? null;
        if ($labels === null || !in_array($name, $this->names(), true)) {
            return null;
        }
        $locale = self::localeTag($locale);
        foreach ([$locale, explode('-', $locale)[0]] as $candidate) {
            if ($candidate !== '' && isset($labels[$candidate])) {
                return $labels[$candidate];
            }
        }

        return null;
    }

    /** @return array<string, array<string, string>> icon, then lowercase locale, then label */
    private function labels(): array
    {
        if ($this->labels !== null) {
            return $this->labels;
        }
        $file = $this->directory . '/labels.json';
        $json = is_file($file) ? @file_get_contents($file) : false;
        if (!is_string($json)) {
            return $this->labels = [];
        }
        $data = json_decode($json, true);
        // Every icon maps languages to labels: {"heart": {"de": "Herz"}}; anything else is a file of the wrong shape.
        $wrong = !is_array($data) || (array_is_list($data) && $data !== []);
        foreach (is_array($data) ? $data : [] as $perLocale) {
            $wrong = $wrong || !is_array($perLocale) || ($perLocale !== [] && array_is_list($perLocale));
        }
        if ($wrong) {
            if ($this->warn !== null) {
                ($this->warn)("The icon labels file {$file} is not a JSON object of icons, each with its labels per language; the icons show their names.");
            }

            return $this->labels = [];
        }
        $labels = [];
        foreach ($data as $icon => $perLocale) {
            foreach ($perLocale as $locale => $text) {
                if (is_string($locale) && is_string($text) && trim($text) !== '') {
                    $labels[(string) $icon][self::localeTag($locale)] = trim($text);
                }
            }
        }

        return $this->labels = $labels;
    }

    /** A locale as the labels are keyed: lowercase, "de-ch" for "de_CH". */
    private static function localeTag(string $locale): string
    {
        return str_replace('_', '-', strtolower(trim($locale)));
    }

    public function names(): array
    {
        if ($this->names !== null) {
            return $this->names;
        }
        $names = [];
        foreach (is_dir($this->directory) ? (scandir($this->directory) ?: []) : [] as $file) {
            if (!str_ends_with($file, '.svg')) {
                continue;
            }
            $name = substr($file, 0, -4);
            if (preg_match(self::NAME, $name) === 1 && is_file($this->directory . '/' . $file)) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);

        return $this->names = $names;
    }

    public function svg(string $name): string
    {
        if (array_key_exists($name, $this->svgs)) {
            return $this->svgs[$name];
        }
        if (!in_array($name, $this->names(), true)) {
            return '';
        }
        $xml = @file_get_contents($this->directory . '/' . $name . '.svg');

        return $this->svgs[$name] = Svg::sanitize(is_string($xml) ? $xml : '');
    }
}
