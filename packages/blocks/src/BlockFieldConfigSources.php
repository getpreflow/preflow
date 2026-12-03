<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Data\TypeFieldDefinition;

/**
 * Config a package fills in for a block's field from the site's settings: a select's options
 * from config/blocks.php, say (preflow/block-library: the section block's backgrounds from
 * 'section_backgrounds'). An attribute holds fixed values only; a source gives the field's config
 * when the registry is made.
 *
 * A source is added for a block key and a field name. It gets the field's config (as declared, or
 * as an earlier source left it) and the block's definition, and returns the config to use: a source
 * that fills in a package block's field checks $block->class, so a site block that replaces it
 * (same key, a class of its own) keeps its own config.
 *
 * BlocksServiceProvider applies the sources (BlockRegistry::withFieldConfigs()) every time the
 * registry is made, whether built from the classes or read from blocks.cache or the boot
 * manifest, which store the fields as declared. So the registry's caches never hold a filled config
 * (no blocks cache to clear after a config change; config/blocks.php itself is held by the boot
 * manifest in production, so run `preflow optimize` after changing it, like any config), and every reader of
 * the registry gets the filled config: the
 * core checks (SelectRules: a select's value is one of the options), an editor (Folio's select),
 * the content description of the API. BlocksServiceProvider binds one instance in register(), or
 * keeps one a provider listed before it bound; a provider adds its source in register(), before the
 * registry is first asked for.
 *
 * @since 0.100.0
 */
final class BlockFieldConfigSources
{
    /** @var array<string, array<string, list<\Closure(array<string, mixed>, BlockDefinition): array<string, mixed>>>> by block key, then field name */
    private array $sources = [];

    /** @param \Closure(array<string, mixed> $config, BlockDefinition $block): array<string, mixed> $source */
    public function add(string $block, string $field, \Closure $source): void
    {
        $this->sources[$block][$field][] = $source;
    }

    /** True when no source is added. */
    public function isEmpty(): bool
    {
        return $this->sources === [];
    }

    /** $definition with the config its sources give its fields; the same object when it has none. */
    public function apply(BlockDefinition $definition): BlockDefinition
    {
        $sources = $this->sources[$definition->key] ?? [];
        if ($sources === []) {
            return $definition;
        }
        $fields = $definition->fields;
        foreach ($sources as $name => $list) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                continue;
            }
            $config = $field->config;
            foreach ($list as $source) {
                $config = $source($config, $definition);
            }
            $fields[$name] = new TypeFieldDefinition(
                $field->name, $field->type, $field->searchable, $field->transform, $field->validate, $field->label, $field->help,
                $config, $field->translatable, $field->labels, $field->helps, $field->unique, $field->index, $field->length, $field->exact,
            );
        }

        return new BlockDefinition(
            $definition->key, $definition->label, $definition->group, $definition->icon, $definition->description,
            $definition->class, $definition->isComponent, $fields, $definition->family, $definition->nested,
        );
    }
}
