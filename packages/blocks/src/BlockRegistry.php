<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Components\Component;
use Preflow\Components\ComponentMap;
use Preflow\Data\FieldVisibility;
use Preflow\Data\Html\RichTextHeadings;
use Preflow\Data\LocaleValue;
use Preflow\Data\Locales;
use Preflow\Blocks\Menu\Anchors;
use Preflow\Blocks\Menu\MenuSection;
use Preflow\Data\SelectOptionsFrom;
use Preflow\Data\ShowWhenException;
use Preflow\Data\TypeFamily;
use Preflow\Data\TypeFieldDefinition;

/**
 * All declared blocks, by key, built from classes carrying #[Block]. A key declared twice fails,
 * except (since 0.95) a site's class (app/Components, app/Blocks, config/blocks.php 'classes') with
 * the key of a package's class: the site's wins, and replaced() names each such replacement. Two
 * site classes or two package classes with one key still fail.
 */
final class BlockRegistry
{
    /** @var array<string, BlockDefinition> */
    private array $blocks = [];

    /** @var array<string, array{site: class-string, package: class-string}> the package blocks a site block replaces, by key */
    private array $replaced = [];

    /** @var array<string, true> the keys of registered blocks an installed package declares (since 0.95; grouped() offers their groups after the site's) */
    private array $fromPackage = [];

    /** @var array<string, true>|null the keys of blocks with a show_when field; null until first asked */
    private ?array $ruled = null;

    /**
     * @param list<class-string> $classes
     * @param list<\Closure(array<string, TypeFieldDefinition>): void> $checks packages' checks of each block's fields (BlockFieldChecks, since 0.91)
     * @param list<class-string> $fromPackages the classes of $classes installed packages declare (since 0.95): a
     *                                         class of the others (the site's) with the same key replaces one (replaced())
     */
    public function __construct(array $classes = [], array $checks = [], array $fromPackages = [])
    {
        $fromPackages = array_flip($fromPackages);
        $definitions = [];
        $site = [];
        $package = [];
        foreach ($classes as $class) {
            $definition = self::define($class, $checks);
            if ($definition === null) {
                continue;
            }
            $isPackage = isset($fromPackages[$class]);
            $definitions[] = [$definition, $isPackage];
            if (!$isPackage) {
                $site[$definition->key] ??= $definition->class;
            } elseif (isset($package[$definition->key])) {
                // Two packages' classes with one key: no site class decides between them.
                throw self::doubled($definition->key, $package[$definition->key], $definition->class);
            } else {
                $package[$definition->key] = $definition->class;
            }
        }
        foreach ($definitions as [$definition, $isPackage]) {
            if ($isPackage && isset($site[$definition->key])) {
                $this->replaced[$definition->key] = ['site' => $site[$definition->key], 'package' => $definition->class];
                continue;
            }
            $this->add($definition);
            if ($isPackage) {
                $this->fromPackage[$definition->key] = true;
            }
        }
    }

    /**
     * @param ComponentMap|array<string, class-string> $components discovered components
     * @param string                                   $blocksDir  app/Blocks (data-only blocks, PSR-4 App\Blocks\…)
     * @param list<class-string>                       $classes    extra block classes of the site (config/blocks.php 'classes'; before 0.95 also the packages')
     * @param list<\Closure(array<string, TypeFieldDefinition>): void> $checks packages' checks of each block's fields (BlockFieldChecks, since 0.91): run here, not for a cached registry
     * @param list<class-string>                       $packageClasses the block classes of installed packages a site switched on (since 0.95;
     *                                                                 BlocksServiceProvider filters them by config/blocks.php 'packages'), registered
     *                                                                 before $classes; a site class with the same key replaces one (replaced())
     */
    public static function discover(
        ComponentMap|array $components,
        string $blocksDir,
        array $classes = [],
        ?string $cacheFile = null,
        bool $useCache = false,
        array $checks = [],
        array $packageClasses = [],
    ): self {
        $site = array_values($components instanceof ComponentMap ? $components->all() : $components);
        $site = [...$site, ...self::scanBlocksDir($blocksDir)];
        // A class listed by the site and a package is the site's.
        $packageClasses = array_values(array_diff(array_unique($packageClasses), $site, $classes));
        $all = array_values(array_unique([...$site, ...$packageClasses, ...$classes]));

        // The cache is keyed by the candidate classes, their origin (site or package) and their
        // files' mtimes, so adding, removing, editing or switching off a block rebuilds it (no manual clearing).
        $signature = $useCache && $cacheFile !== null ? self::signature($all, $packageClasses) : null;
        if ($signature !== null && is_file($cacheFile)) {
            $cached = @unserialize((string) file_get_contents($cacheFile), ['allowed_classes' => [BlockDefinition::class, TypeFieldDefinition::class, TypeFamily::class]]);
            if (is_array($cached) && ($cached['signature'] ?? null) === $signature && is_array($cached['blocks'] ?? null)) {
                $registry = new self();
                foreach ($cached['blocks'] as $definition) {
                    if ($definition instanceof BlockDefinition) {
                        $registry->add($definition);
                    }
                }
                $registry->replaced = is_array($cached['replaced'] ?? null) ? $cached['replaced'] : [];
                $registry->fromPackage = is_array($cached['packages'] ?? null) ? array_fill_keys(array_filter($cached['packages'], 'is_string'), true) : [];

                return $registry;
            }
        }

        $registry = new self($all, $checks, $packageClasses);

        if ($signature !== null) {
            @mkdir(dirname($cacheFile), 0755, true);
            @file_put_contents($cacheFile, serialize(['signature' => $signature, 'blocks' => array_values($registry->blocks), 'replaced' => $registry->replaced, 'packages' => array_keys($registry->fromPackage)]), LOCK_EX);
        }

        return $registry;
    }

    /**
     * The blocks as plain data (the boot manifest stores it), for fromArray(). A family is its
     * value ("asset"), null when the block has none. A site block that replaces a package's block
     * (since 0.95) has "replaces": the package's class; a block an installed package declares (since 0.95)
     * has "package": true.
     *
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->blocks as $key => $definition) {
            $block = get_object_vars($definition);
            $block['fields'] = array_map(static fn (TypeFieldDefinition $field): array => get_object_vars($field), $definition->fields);
            $block['family'] = $definition->family?->value;
            if (isset($this->replaced[$key])) {
                $block['replaces'] = $this->replaced[$key]['package'];
            }
            if (isset($this->fromPackage[$key])) {
                $block['package'] = true;
            }
            $out[] = $block;
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $blocks toArray()'s */
    public static function fromArray(array $blocks): self
    {
        $registry = new self();
        foreach ($blocks as $block) {
            $replaces = $block['replaces'] ?? null;
            $fromPackage = ($block['package'] ?? false) === true;
            unset($block['replaces'], $block['package']);
            $block['fields'] = array_map(static fn (array $field): TypeFieldDefinition => new TypeFieldDefinition(...$field), (array) $block['fields']);
            // A manifest written before 0.75 has no family (before 0.95 no "nested": the default, false).
            $block['family'] = is_string($block['family'] ?? null) ? TypeFamily::tryFrom($block['family']) : null;
            $definition = new BlockDefinition(...$block);
            $registry->add($definition);
            if ($fromPackage) {
                $registry->fromPackage[$definition->key] = true;
            }
            if (is_string($replaces) && $replaces !== '') {
                /** @var class-string $replaces */
                $registry->replaced[$definition->key] = ['site' => $definition->class, 'package' => $replaces];
            }
        }

        return $registry;
    }

    /**
     * This registry with the config the sources give its blocks' fields (BlockFieldConfigSources);
     * this one when there are none. BlocksServiceProvider applies them every time the registry is
     * made, so what blocks.cache and the boot manifest keep stays the fields as declared.
     *
     * @since 0.100.0
     */
    public function withFieldConfigs(BlockFieldConfigSources $sources): self
    {
        if ($sources->isEmpty()) {
            return $this;
        }
        $copy = clone $this;
        foreach ($copy->blocks as $key => $definition) {
            $copy->blocks[$key] = $sources->apply($definition);
        }
        $copy->ruled = null;

        return $copy;
    }

    /**
     * The package blocks a site block replaces (a class of app/Components, app/Blocks or
     * config/blocks.php 'classes' with the key of a block an installed package declares), by key:
     * the site's class, which is registered, and the package's, which is not.
     *
     * @return array<string, array{site: class-string, package: class-string}>
     * @since 0.95.0
     */
    public function replaced(): array
    {
        return $this->replaced;
    }

    public function get(string $key): ?BlockDefinition
    {
        return $this->blocks[$key] ?? null;
    }

    /** @return array<string, BlockDefinition> */
    public function all(): array
    {
        return $this->blocks;
    }

    /**
     * Whether a block has a field with show_when (since 0.91.0). Without one, visibleBlock() and
     * visibleBlocksIn() give their values back unchanged.
     */
    public function hasShowWhen(): bool
    {
        return $this->ruled() !== [];
    }

    /**
     * The fields of a block its show_when hides on the block's values (FieldVisibility::hiddenFields();
     * the source is a field of the same block). [] for an unknown block or one without show_when.
     *
     * @param array<string, mixed> $values the block's values
     * @return list<string>
     * @since 0.91.0
     */
    public function hiddenFieldsOf(string $key, array $values): array
    {
        $definition = $this->blocks[$key] ?? null;
        if ($definition === null || !isset($this->ruled()[$key])) {
            return [];
        }

        return FieldVisibility::hiddenFields($definition->fields, $values);
    }

    /**
     * Blocks with their values in one locale, read as a record's top-level values are (since 0.95):
     * a translatable field through LocaleValue::resolve() (its locale map with the fallback chain; a
     * locale the site does not configure, from content of a site with one more language or one it
     * dropped, does not hide the text), the blocks of a blocks or areas field the same way by their
     * own fields, and every other value through LocaleValue::resolveTree() (only an object whose keys
     * are all configured locales counts as a map: an asset's or a link's object stays as stored). A
     * block whose key is unknown has no field to go by and is read by resolveTree() whole. Values that
     * are no arrays (a list's stray entries) come back as given.
     *
     * @param array<mixed> $blocks a blocks field's list
     * @return array<mixed>
     * @since 0.95.0
     */
    public function localized(array $blocks, Locales $locales, string $locale): array
    {
        return array_map(
            fn (mixed $block): mixed => is_array($block) ? $this->localizedBlock($block, $locales, $locale) : $block,
            $blocks,
        );
    }

    /**
     * One block in one locale, as localized() reads each. A section (Menu\MenuSection, since 0.100)
     * gets its anchor field set to its anchor (Anchors::fromStored()): the stored anchor as a slug,
     * else its title's slug, each read through the locale chain with blank values skipped.
     *
     * @param array<string, mixed> $block a block ("_block", "_uid", its fields)
     * @return array<string, mixed>
     * @since 0.95.0
     */
    public function localizedBlock(array $block, Locales $locales, string $locale): array
    {
        $definition = $this->blocks[is_string($block['_block'] ?? null) ? $block['_block'] : ''] ?? null;
        if ($definition === null) {
            return LocaleValue::resolveTree($block, $locales, $locale);
        }
        // A section (Menu\MenuSection, since 0.100) carries its anchor as read from the stored block
        // (Anchors::fromStored()), so the menu, the rule, Folio's Duplicate and its rendered id agree.
        $anchor = is_subclass_of($definition->class, MenuSection::class)
            ? [$definition->class::anchorField(), Anchors::fromStored($block, $definition->class, $locales, $locale)]
            : null;
        foreach ($block as $name => $value) {
            $field = $definition->fields[$name] ?? null;
            if ($field === null) {
                $block[$name] = LocaleValue::resolveTree($value, $locales, $locale);
            } elseif ($field->translatable) {
                $block[$name] = LocaleValue::resolveTree(LocaleValue::resolve($value, $locales, $locale)[0], $locales, $locale);
            } elseif ($field->type === BlockLists::BLOCKS && is_array($value)) {
                $block[$name] = $this->localized($value, $locales, $locale);
            } elseif ($field->type === BlockLists::AREAS && is_array($value) && is_array($value['areas'] ?? null)) {
                foreach ($value['areas'] as $area => $list) {
                    $value['areas'][$area] = is_array($list) ? $this->localized($list, $locales, $locale) : $list;
                }
                $block[$name] = $value;
            } else {
                $block[$name] = LocaleValue::resolveTree($value, $locales, $locale);
            }
        }

        if ($anchor !== null) {
            $block[$anchor[0]] = $anchor[1];
        }

        return $block;
    }

    /**
     * A block's values as its output reads them: a field its show_when hides is null, in the block
     * and in every block nested in its blocks fields (and, since 0.92, in the areas of its areas
     * fields), each deciding on its own values. The renderer
     * gives a block's component these values (data-only children its template prints included);
     * the stored block is unchanged. Without show_when, $block comes back as given.
     *
     * @param array<string, mixed> $block a block ("_block", "_uid", its fields)
     * @return array<string, mixed>
     * @since 0.91.0
     */
    public function visibleBlock(array $block): array
    {
        return $this->hasShowWhen() ? $this->visible($block) : $block;
    }

    /**
     * A block list without the blocks their editor hid (BlockLists::isHidden(), since 0.101), and
     * each block left as shownBlock() reads it: what a page shows. Entries that are no blocks stay.
     *
     * @param array<mixed> $list
     * @return list<mixed>
     * @since 0.101.0
     */
    public function shownList(array $list): array
    {
        $out = [];
        foreach ($list as $block) {
            if (is_array($block) && BlockLists::isHidden($block)) {
                continue;
            }
            $out[] = is_array($block) ? $this->shownBlock($block) : $block;
        }

        return $out;
    }

    /**
     * A block with the hidden blocks (BlockLists::isHidden(), since 0.101) left out of every list
     * it holds (its blocks fields, the areas of its areas fields), to any depth: the values its
     * template gets. The block's own flag is not read: shownList() leaves a hidden block out.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     * @since 0.101.0
     */
    public function shownBlock(array $block): array
    {
        $definition = $this->blocks[is_string($block['_block'] ?? null) ? $block['_block'] : ''] ?? null;
        if ($definition === null) {
            return $block;
        }
        foreach ($definition->fields as $name => $field) {
            if (BlockLists::holds($field) && is_array($block[$name] ?? null)) {
                $block[$name] = $this->shownLists($field, $block[$name]);
            }
        }

        return $block;
    }

    /**
     * A value holding blocks with the hidden blocks left out of each of its lists.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private function shownLists(TypeFieldDefinition $field, array $value): array
    {
        return BlockLists::map($field, $value, fn (array $list): array => $this->shownList($list));
    }

    /**
     * visibleBlock() for every block of a record's blocks fields and (since 0.92) areas fields (for
     * templates that read a record's values: folio_get, folio_list, a page's record). Other values
     * stay as given; so does a value that is not an array. Since 0.101 the blocks their editor hid
     * ("_hidden": true) are left out, at any depth (shownList()): a template never shows them; a
     * value SQL storage gives as JSON text is decoded first, so this holds on every storage.
     *
     * @param array<string, mixed> $values a record's values
     * @param array<string, TypeFieldDefinition> $fields its type's fields
     * @return array<string, mixed>
     * @since 0.91.0
     */
    public function visibleBlocksIn(array $values, array $fields): array
    {
        foreach ($fields as $name => $field) {
            if (!BlockLists::holds($field)) {
                continue;
            }
            // SQL storage hands a block list (or an areas value) over as JSON text (since 0.101 decoded
            // here, so hidden blocks are left out on every storage).
            if (is_string($values[$name] ?? null) && ($text = trim($values[$name])) !== '' && ($text[0] === '[' || $text[0] === '{')) {
                $decoded = json_decode($text, true);
                if (is_array($decoded)) {
                    $values[$name] = $decoded;
                }
            }
            if (is_array($values[$name] ?? null)) {
                $values[$name] = $this->shownLists($field, $values[$name]);
                if ($this->hasShowWhen()) {
                    $values[$name] = $this->visibleLists($field, $values[$name]);
                }
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function visible(array $block): array
    {
        $key = is_string($block['_block'] ?? null) ? $block['_block'] : '';
        $definition = $this->blocks[$key] ?? null;
        if ($definition === null) {
            return $block;
        }
        foreach ($this->hiddenFieldsOf($key, $block) as $hidden) {
            $block[$hidden] = null;
        }
        foreach ($definition->fields as $name => $field) {
            if (BlockLists::holds($field) && is_array($block[$name] ?? null)) {
                $block[$name] = $this->visibleLists($field, $block[$name]);
            }
        }

        return $block;
    }

    /**
     * A value holding blocks (a blocks field's list, an areas field's areas: BlockLists) with each
     * block as visible() reads it.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private function visibleLists(TypeFieldDefinition $field, array $value): array
    {
        return BlockLists::map($field, $value, fn (array $list): array => array_map($this->visible(...), $list));
    }

    /** @return array<string, true> */
    private function ruled(): array
    {
        if ($this->ruled === null) {
            $this->ruled = [];
            foreach ($this->blocks as $key => $definition) {
                if (FieldVisibility::rulesOf($definition->fields) !== []) {
                    $this->ruled[$key] = true;
                }
            }
        }

        return $this->ruled;
    }

    /**
     * The blocks a field offers, by group, in declaration order: those its "allowed" lists, or,
     * without one (null, since 0.95), every block but the nested-only ones (#[Block(nested: true)]),
     * which only a field listing them offers; less those its "except" names (since 0.100).
     *
     * The groups come in the order their first block is registered, the site's first (since 0.95): the
     * groups of the site's blocks (app/Components, app/Blocks, config/blocks.php 'classes'), then those
     * of the installed packages' blocks, each package's in the order it states them (the order its
     * extra.preflow.blocks-on-request and then extra.preflow.blocks first name a block of the group,
     * whichever of its blocks a site switched off or replaced). Within a group, blocks keep their
     * registration order.
     *
     * @param list<string>|null $allowed the field's "allowed"; null: it has none
     * @param list<string>      $except  the field's "except" (since 0.100.0): left out, after "allowed"
     * @return array<string, list<BlockDefinition>>
     */
    public function grouped(?array $allowed = null, array $except = []): array
    {
        $offered = array_filter(
            $this->blocks,
            static fn (BlockDefinition $definition, string $key): bool => !in_array($key, $except, true)
                && ($allowed === null ? !$definition->nested : in_array($key, $allowed, true)),
            ARRAY_FILTER_USE_BOTH,
        );
        $groups = [];
        foreach ([false, true] as $packages) {
            foreach ($offered as $key => $definition) {
                if (isset($this->fromPackage[$key]) === $packages) {
                    $groups[$definition->group] ??= [];
                }
            }
        }
        foreach ($offered as $definition) {
            $groups[$definition->group][] = $definition;
        }

        return $groups;
    }

    /**
     * @param list<class-string> $classes
     * @param list<class-string> $fromPackages
     */
    private static function signature(array $classes, array $fromPackages = []): string
    {
        // The shape of a cached BlockDefinition: a cache written before it gained $family (0.75) is rebuilt.
        // 3 (0.91): a registry built before the packages' field checks (BlockFieldChecks) is built again;
        // 4 (0.95): $nested, the replaced package blocks and each class's origin (the cache keeps the
        // package blocks' keys, for grouped()'s order).
        // 5 (0.96): a class declared by two packages registers once.
        $parts = ['definition:5'];
        $fromPackages = array_flip($fromPackages);
        foreach ($classes as $class) {
            $file = class_exists($class) ? (new \ReflectionClass($class))->getFileName() : false;
            $parts[] = (isset($fromPackages[$class]) ? 'package:' : '') . $class . '@' . ($file !== false && is_file($file) ? filemtime($file) : 0);
        }

        return hash('xxh3', implode('|', $parts));
    }

    private function add(BlockDefinition $definition): void
    {
        if (isset($this->blocks[$definition->key])) {
            throw self::doubled($definition->key, $this->blocks[$definition->key]->class, $definition->class);
        }
        $this->blocks[$definition->key] = $definition;
        $this->ruled = null;
    }

    private static function doubled(string $key, string $first, string $second): BlockConfigException
    {
        return new BlockConfigException(sprintf('Block key "%s" is declared by both %s and %s.', $key, $first, $second));
    }

    /**
     * @param class-string $class
     * @param list<\Closure(array<string, TypeFieldDefinition>): void> $checks
     */
    private static function define(string $class, array $checks = []): ?BlockDefinition
    {
        if (!class_exists($class)) {
            return null;
        }
        $reflection = new \ReflectionClass($class);
        $attribute = $reflection->getAttributes(Block::class, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;
        if ($attribute === null) {
            return null;
        }
        /** @var Block $block */
        $block = $attribute->newInstance();

        $fields = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $fieldAttribute = $property->getAttributes(BlockField::class, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;
            if ($fieldAttribute === null) {
                continue;
            }
            /** @var BlockField $field */
            $field = $fieldAttribute->newInstance();
            if (str_starts_with($property->getName(), '_')) {
                throw new BlockConfigException(sprintf(
                    'Block field "%s" on %s uses a reserved name (names starting with "_" are system keys such as _uid, _block, _order).',
                    $property->getName(),
                    $class,
                ));
            }
            $fields[$property->getName()] = new TypeFieldDefinition(
                name: $property->getName(),
                type: $field->type,
                validate: $field->validate,
                label: $field->label,
                help: $field->help,
                config: $field->fieldConfig(),
                translatable: $field->translatable,
            );
        }

        self::checkOptionsFrom($block->key, $fields);
        self::checkShowWhen($block->key, $fields);
        self::checkSearchable($block->key, $fields);
        self::checkHeadings($block->key, $fields);
        foreach ($checks as $check) {
            try {
                $check($fields);
            } catch (\LogicException $e) {
                throw new BlockConfigException(sprintf('Block "%s": %s', $block->key, $e->getMessage()), 0, $e);
            }
        }

        return new BlockDefinition(
            key: $block->key,
            label: $block->label,
            group: $block->group,
            icon: $block->icon,
            description: $block->description,
            class: $class,
            isComponent: $reflection->isSubclassOf(Component::class),
            fields: $fields,
            family: $block->family,
            nested: $block->nested,
        );
    }

    /**
     * A select's "options_from" (since 0.90 in blocks) names another field of the same block; the
     * select's options are that block's values of it. Checked like a type's (SelectOptionsFrom), the
     * error naming the block.
     *
     * @param array<string, TypeFieldDefinition> $fields
     * @throws BlockConfigException
     */
    private static function checkOptionsFrom(string $key, array $fields): void
    {
        $types = [];
        foreach ($fields as $name => $field) {
            $types[(string) $name] = $field->type;
        }
        foreach ($fields as $name => $field) {
            if (!array_key_exists('options_from', $field->config)) {
                continue;
            }
            if ($field->type !== 'select') {
                throw new BlockConfigException(sprintf(
                    'Block "%s": field "%s": "options_from" is an option of a select field; make the field type "select" or remove it.',
                    $key,
                    $name,
                ));
            }
            try {
                SelectOptionsFrom::check($field->config, (string) $name, $types, 'block');
            } catch (\LogicException $e) {
                throw new BlockConfigException(sprintf('Block "%s": field "%s": %s', $key, $name, $e->getMessage()), 0, $e);
            }
        }
    }

    /**
     * A field's "show_when" (since 0.91) names another field of the same block, checked like a type's
     * (FieldVisibility::assertRules()): a malformed rule, an unknown field, the field itself, a
     * translatable field or a cycle fails, the error naming the block and the field.
     *
     * @param array<string, TypeFieldDefinition> $fields
     * @throws BlockConfigException
     */
    private static function checkShowWhen(string $key, array $fields): void
    {
        try {
            FieldVisibility::assertRules(
                sprintf('Block "%s"', $key),
                $fields,
                static fn (string $name): bool => $fields[$name]->translatable,
                'block',
            );
        } catch (ShowWhenException $e) {
            throw new BlockConfigException($e->getMessage(), 0, $e);
        }
    }

    /**
     * A block field's "searchable" (0.95: whether its words count in a record's search text) is
     * true or false; anything else ("false" as text) is refused, naming the block and the field.
     *
     * @param array<string, TypeFieldDefinition> $fields
     */
    private static function checkSearchable(string $key, array $fields): void
    {
        foreach ($fields as $name => $field) {
            if (array_key_exists('searchable', $field->config) && !is_bool($field->config['searchable'])) {
                throw new BlockConfigException(sprintf(
                    'Block "%s": field "%s": "searchable" is true or false, got %s; write \'searchable\' => false (or true) in its config.',
                    $key,
                    $name,
                    json_encode($field->config['searchable']),
                ));
            }
        }
    }

    /**
     * A rich text field's "headings" (0.103: the heading levels its editor offers) is a list of levels
     * from 1 to 6, each once; anything else is refused, naming the block and the field.
     *
     * @param array<string, TypeFieldDefinition> $fields
     */
    private static function checkHeadings(string $key, array $fields): void
    {
        foreach ($fields as $name => $field) {
            if ($field->type === 'richtext' && ($problem = RichTextHeadings::problem($field->config)) !== null) {
                throw new BlockConfigException(sprintf('Block "%s": field "%s": %s', $key, $name, $problem));
            }
        }
    }

    /** @return list<class-string> data-only block classes under app/Blocks (App\Blocks\…) */
    private static function scanBlocksDir(string $dir): array
    {
        return self::scanClasses($dir, 'App\\Blocks\\');
    }

    /**
     * The classes of the PHP files under a directory, named from their path below it (PSR-4 under
     * $namespace); a file that declares no such class is left out. Layouts use it for app/Layouts,
     * as blocks do for app/Blocks.
     *
     * @param string $namespace with its trailing backslash
     * @return list<class-string>
     * @since 0.92.0
     */
    public static function scanClasses(string $dir, string $namespace): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $classes = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen(rtrim($dir, '/')) + 1, -4);
            $class = $namespace . str_replace('/', '\\', $relative);
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }
        sort($classes);

        return $classes;
    }
}
