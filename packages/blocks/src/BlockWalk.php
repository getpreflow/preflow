<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Blocks\Layouts\AreaLayoutSets;

/**
 * The one walk of a tree of blocks: every block of a list, then the lists its blocks and areas
 * fields hold (BlockLists), at any depth. A block is named by its path, the key its errors are
 * given at: "<at>.<index>", a nested one "<at>.<index>.<field>.<index>", one in an area of an
 * areas field "<at>.<index>.<field>.areas.<area>.<index>". Entries that are no arrays are no
 * blocks; a block no registered class declares holds no lists.
 *
 * each() reads; map() rebuilds the list from what its visitor gives for each block, and the
 * visitor decides when (and whether) the block's nested lists are walked: before its own work,
 * after it, or not at all.
 *
 * @internal
 * @since 0.96.0
 */
final class BlockWalk
{
    /**
     * Calls $visit for every block of the lists, pre-order (a block, then the blocks nested in it).
     * Each list is named by its key under $at ("" names none: ['' => $list] at "sections" gives
     * "sections.0"; a page's areas ['main' => $list] at "_areas" give "_areas.main.0").
     *
     * @param iterable<array-key, array<mixed>> $lists
     * @param \Closure(array<string, mixed> $block, ?BlockDefinition $definition, string $at): void $visit
     * @param AreaLayoutSets|null $sets with them, an areas field's areas the layout shows only (BlockLists::of())
     */
    public static function each(BlockRegistry $registry, iterable $lists, \Closure $visit, string $at = '', ?AreaLayoutSets $sets = null): void
    {
        foreach ($lists as $key => $list) {
            self::eachIn($registry, $list, $visit, self::path($at, (string) $key), $sets);
        }
    }

    /**
     * The list with each block replaced by what $visit gives for it; entries that are no arrays
     * stay as they are, keys included. $children walks the nested lists of the block it is given
     * (with this same visitor) and gives that block with them replaced, the shape of each field's
     * value kept as BlockLists::map() keeps it; a visitor that never calls it leaves them as given.
     *
     * @param array<mixed> $list
     * @param \Closure(array<string, mixed> $block, ?BlockDefinition $definition, string $at, \Closure(array<string, mixed>): array<string, mixed> $children): array<string, mixed> $visit
     * @param AreaLayoutSets|null $sets with them, only the areas an areas field's layout shows are walked; the others stay as stored
     * @return array<mixed>
     */
    public static function map(BlockRegistry $registry, array $list, \Closure $visit, string $at = '', ?AreaLayoutSets $sets = null): array
    {
        foreach ($list as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            $here = self::path($at, (string) $index);
            $children = static fn (array $block): array => self::children($registry, $block, $visit, $here, $sets);
            $list[$index] = $visit($block, self::definitionOf($registry, $block), $here, $children);
        }

        return $list;
    }

    /**
     * @param array<mixed> $list
     * @param \Closure(array<string, mixed>, ?BlockDefinition, string): void $visit
     */
    private static function eachIn(BlockRegistry $registry, array $list, \Closure $visit, string $at, ?AreaLayoutSets $sets): void
    {
        foreach ($list as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            $here = self::path($at, (string) $index);
            $definition = self::definitionOf($registry, $block);
            $visit($block, $definition, $here);
            foreach ($definition === null ? [] : $definition->fields as $name => $field) {
                if (!BlockLists::holds($field) || !array_key_exists($name, $block)) {
                    continue;
                }
                foreach (BlockLists::of($field, $block[$name], $sets) as $path => $nested) {
                    self::eachIn($registry, $nested, $visit, self::path(self::path($here, $name), $path), $sets);
                }
            }
        }
    }

    /**
     * The block with the lists its fields hold mapped by $visit.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private static function children(BlockRegistry $registry, array $block, \Closure $visit, string $at, ?AreaLayoutSets $sets): array
    {
        $definition = self::definitionOf($registry, $block);
        foreach ($definition === null ? [] : $definition->fields as $name => $field) {
            if (!BlockLists::holds($field) || !array_key_exists($name, $block)) {
                continue;
            }
            $shown = $sets === null ? null : BlockLists::of($field, $block[$name], $sets);
            $block[$name] = BlockLists::map($field, $block[$name], static function (array $list, string $path) use ($registry, $visit, $at, $name, $sets, $shown): array {
                if ($shown !== null && !array_key_exists($path, $shown)) {
                    return $list;
                }

                return array_values(self::map($registry, $list, $visit, self::path(self::path($at, $name), $path), $sets));
            });
        }

        return $block;
    }

    /** @param array<mixed> $block */
    private static function definitionOf(BlockRegistry $registry, array $block): ?BlockDefinition
    {
        return $registry->get(is_string($block['_block'] ?? null) ? $block['_block'] : '');
    }

    /** $at and $segment joined by a dot; an empty one adds nothing. */
    private static function path(string $at, string $segment): string
    {
        return $at === '' ? $segment : ($segment === '' ? $at : $at . '.' . $segment);
    }
}
