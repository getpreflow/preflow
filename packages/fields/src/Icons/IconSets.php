<?php

declare(strict_types=1);

namespace Preflow\Fields\Icons;

/**
 * The site's icon sets, from config/icons.php:
 *
 *     return ['sets' => ['site' => 'resources/icons', 'brand' => App\Icons\BrandIcons::class]];
 *
 * Each set is a folder (a path relative to the app root, or absolute; FolderIconSet) or the name of
 * a class implementing IconSet (built by the container). The first set is the default: an "icon"
 * field without "set" and icon_svg() without a set use it. Without config/icons.php there is no set,
 * and the field's check refuses any icon ("No icon set is configured.").
 *
 * Bound by FieldsServiceProvider; a set is built when it is first asked for.
 *
 * @since 0.100.0
 */
final class IconSets
{
    /** @var array<string, IconSet> */
    private array $built = [];

    /**
     * @param array<string, string|IconSet> $sets a folder, a class name or an IconSet per set name
     * @param string $basePath the app root, for relative folders
     * @param (\Closure(class-string): object)|null $make builds a set's class (default: new $class())
     */
    public function __construct(
        private readonly array $sets = [],
        private readonly string $basePath = '',
        private readonly ?\Closure $make = null,
        private readonly ?\Closure $warn = null,
    ) {}

    /**
     * The sets of config/icons.php (its "sets"); null (no file) is no set.
     *
     * @param (\Closure(class-string): object)|null $make builds a set's class (default: new $class())
     * @param (\Closure(string): void)|null $warn told of a folder's unreadable labels file (default: silent; since 0.103.0)
     * @throws \LogicException for a config whose "sets" is no object of names
     */
    public static function fromConfig(mixed $config, string $basePath, ?\Closure $make = null, ?\Closure $warn = null): self
    {
        if ($config === null) {
            return new self([], $basePath, $make, $warn);
        }
        $sets = is_array($config) ? ($config['sets'] ?? null) : null;
        if (!is_array($sets)) {
            throw new \LogicException('config/icons.php returns no "sets"; write return [\'sets\' => [\'site\' => \'resources/icons\']] (a folder of SVG files relative to the app root, or a class implementing ' . IconSet::class . ').');
        }
        $named = [];
        foreach ($sets as $name => $set) {
            if (!is_string($name) || $name === '' || !(is_string($set) || $set instanceof IconSet)) {
                throw new \LogicException('config/icons.php "sets": each entry is a name and a folder or a class name, such as \'site\' => \'resources/icons\'.');
            }
            $named[$name] = $set;
        }

        return new self($named, $basePath, $make, $warn);
    }

    /**
     * The set of that name, or the first (the default) for null; null when there is none of that
     * name or no set at all.
     *
     * @throws \LogicException for a class that does not implement IconSet
     */
    public function get(?string $set = null): ?IconSet
    {
        $set ??= array_key_first($this->sets);
        if ($set === null || !array_key_exists($set, $this->sets)) {
            return null;
        }

        return $this->built[$set] ??= $this->build($set, $this->sets[$set]);
    }

    /**
     * The set names, in the config's order (the first is the default).
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->sets);
    }

    /**
     * The icon's inline SVG with `class="pf-icon {class}"` on its root, from the set named or the
     * default; '' for an empty name, a name the set lacks or a set that is not there (no markup at
     * all). The template function icon_svg() is this.
     */
    public function html(?string $name, ?string $set = null, string $class = ''): string
    {
        if ($name === null || $name === '') {
            return '';
        }
        $svg = $this->get($set)?->svg($name) ?? '';

        return $svg === '' ? '' : Svg::withClass($svg, trim('pf-icon ' . $class));
    }

    /**
     * The icon's label in the language, from the set named or the default; null when the set has no
     * labels (it does not implement LabelsIcons), none for that icon or language, or there is no such set.
     *
     * @since 0.103.0
     */
    public function label(string $name, ?string $set, string $locale): ?string
    {
        $built = $this->get($set);

        return $built instanceof LabelsIcons ? $built->label($name, $locale) : null;
    }

    private function build(string $name, string|IconSet $set): IconSet
    {
        if ($set instanceof IconSet) {
            return $set;
        }
        if (class_exists($set)) {
            if (!is_subclass_of($set, IconSet::class)) {
                throw new \LogicException("config/icons.php \"sets.{$name}\" names the class {$set}, which does not implement " . IconSet::class . '. Name a folder of SVG files, or a class implementing it.');
            }
            $built = $this->make !== null ? ($this->make)($set) : new $set();
            if (!$built instanceof IconSet) {
                throw new \LogicException("config/icons.php \"sets.{$name}\": the container built no " . IconSet::class . " for {$set}.");
            }

            return $built;
        }
        $path = str_starts_with($set, '/') ? $set : rtrim($this->basePath, '/') . '/' . $set;

        return new FolderIconSet(rtrim($path, '/'), $this->warn);
    }
}
