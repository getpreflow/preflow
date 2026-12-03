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
 * Names and icons are read once per instance (IconSets keeps one per set).
 *
 * @since 0.100.0
 */
final class FolderIconSet implements IconSet
{
    private const string NAME = '/^[a-z0-9][a-z0-9-]*$/';

    /** @var list<string>|null */
    private ?array $names = null;

    /** @var array<string, string> */
    private array $svgs = [];

    public function __construct(
        private readonly string $directory,
    ) {}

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
