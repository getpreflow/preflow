<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Data\FieldVisibility;
use Preflow\Data\Records\RecordOutput;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Validation\Message;

/**
 * Block fields declared "hidden": true (0.94), as a type's own fields since 0.93
 * (RecordOutput::declaredHidden()): no API reads them (BlocksFieldValue::outputBlock()), describes
 * them (ContentDescription) or writes them — a write that gives one is refused with
 * validation.record.unknown_field at "<prefix><uid>.<field>" (nested "<prefix><uid>.<child>.<cuid>.<field>",
 * an areas field's "<prefix><uid>.<child>.areas.<area>.<cuid>.<field>"; 0.95: the block's label
 * as the caller words it, a key-shaped one translated), and a block written without one keeps the
 * value the stored block with its uid holds, wherever in the stored value it was (0.95: byUid()). Folio's form edits them (it is
 * no API path): its merge takes them (LayoutInput::merge(hiddenFields: true)).
 *
 * @internal
 * @since 0.94.0
 */
final class HiddenBlockFields
{
    /** Whether the block field is declared "hidden": true. */
    public static function declared(TypeFieldDefinition $field): bool
    {
        return RecordOutput::declaredHidden($field);
    }

    /**
     * The refusals of the declared hidden fields the blocks of a value hold, at any depth.
     *
     * @param string $prefix the value's key with a trailing dot ("sections.", "columns.")
     * @param (\Closure(string): string)|null $label a block's label as the refusal names it (0.95:
     *        a key-shaped one translated in the request's language); null: as declared
     * @return array<string, Message>
     */
    public static function given(BlockRegistry $blocks, TypeFieldDefinition $field, mixed $value, string $prefix, ?\Closure $label = null): array
    {
        $refused = [];
        foreach (BlockLists::of($field, $value) as $path => $list) {
            $refused += self::inList($blocks, $list, $prefix . ($path === '' ? '' : $path . '.'), $label);
        }

        return $refused;
    }

    /**
     * given() for one list of blocks; a block is named by its "_uid", or by its place when it has
     * none (a new block).
     *
     * @param array<mixed> $list
     * @param string       $prefix the list's key with a trailing dot ("_areas.main.")
     * @param (\Closure(string): string)|null $label as given()'s
     * @return array<string, Message>
     */
    public static function inList(BlockRegistry $blocks, array $list, string $prefix, ?\Closure $label = null): array
    {
        $refused = [];
        foreach (array_values($list) as $index => $block) {
            $definition = is_array($block) ? $blocks->get(is_string($block['_block'] ?? null) ? $block['_block'] : '') : null;
            if ($definition === null) {
                continue;
            }
            $uid = is_string($block['_uid'] ?? null) && $block['_uid'] !== '' ? $block['_uid'] : (string) $index;
            foreach ($definition->fields as $name => $field) {
                if (!array_key_exists($name, $block)) {
                    continue;
                }
                if (self::declared($field)) {
                    $refused[$prefix . $uid . '.' . $name] = new Message('validation.record.unknown_field', [
                        'type' => $label !== null ? $label($definition->label) : $definition->label,
                        'field' => $name,
                    ]);
                } elseif (BlockLists::holds($field)) {
                    $refused += self::given($blocks, $field, $block[$name], $prefix . $uid . '.' . $name . '.', $label);
                }
            }
        }

        return $refused;
    }

    /**
     * Every block a stored value holds, by uid, at any depth (0.95): nested blocks, the areas of
     * an areas field, the columns of a block. A block written without a hidden field keeps the
     * value of the stored block with its uid wherever it was stored, so a move to another parent
     * keeps it (uids are unique in one value: LayoutInput and BlocksFieldValue refuse one given
     * twice). The first block with a uid wins.
     *
     * @param iterable<array<mixed>> $lists the value's block lists (BlockLists::of())
     * @param array<string, array<string, mixed>> $into
     * @return array<string, array<string, mixed>>
     */
    public static function byUid(BlockRegistry $blocks, iterable $lists, array $into = []): array
    {
        foreach ($lists as $list) {
            foreach ($list as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $uid = $block['_uid'] ?? null;
                if (is_string($uid) && $uid !== '') {
                    $into[$uid] ??= $block;
                }
                $definition = $blocks->get(is_string($block['_block'] ?? null) ? $block['_block'] : '');
                foreach ($definition === null ? [] : $definition->fields as $name => $field) {
                    if (BlockLists::holds($field) && ($block[$name] ?? null) !== null) {
                        $into = self::byUid($blocks, BlockLists::of($field, $block[$name]), $into);
                    }
                }
            }
        }

        return $into;
    }

    /**
     * The block with each declared hidden field it leaves out taken from $previous (the stored
     * block with its uid and key), this block only. A block that keeps one has its declared
     * fields in their declared order (0.95), as Folio's form builds a block.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $previous
     * @return array<string, mixed>
     */
    public static function keepStored(BlockDefinition $definition, array $block, array $previous): array
    {
        $kept = false;
        foreach ($definition->fields as $name => $field) {
            if (self::declared($field) && !array_key_exists($name, $block) && array_key_exists($name, $previous)) {
                $block[$name] = $previous[$name];
                $kept = true;
            }
        }

        return $kept ? self::inDeclaredOrder($definition, $block) : $block;
    }

    /**
     * keepStored() for every block of a list and the lists nested in its blocks, each matched by
     * uid and key anywhere in the stored value (0.95: byUid(); before, at the same place only);
     * entries that are no known block stay as given. Since 0.95 a field its show_when hides keeps
     * the stored block's value as well (FieldVisibility::keepStored(): whatever the write gives,
     * null or nothing included; a block without a stored one keeps nothing for it), so an API
     * round trip, which reads such a field as null, never loses it.
     *
     * @param array<mixed> $list
     * @param array<string, array<string, mixed>> $stored every stored block of the value by uid (byUid())
     * @return array<mixed>
     */
    public static function keepList(BlockRegistry $blocks, array $list, array $stored): array
    {
        foreach ($list as $i => $block) {
            $definition = is_array($block) ? $blocks->get(is_string($block['_block'] ?? null) ? $block['_block'] : '') : null;
            if ($definition === null) {
                continue;
            }
            $was = is_string($block['_uid'] ?? null) ? ($stored[$block['_uid']] ?? []) : [];
            if (($was['_block'] ?? null) !== $definition->key) {
                $was = [];
            }
            // A field its show_when hides keeps the stored value too (given null, another value or
            // left out; none on a new block), as LayoutInput keeps it in areas and RecordInput on a type.
            $list[$i] = self::keepStored($definition, FieldVisibility::keepStored($definition->fields, self::keepNested($blocks, $definition, $block, $stored), $was), $was);
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, array<string, mixed>> $stored
     * @return array<string, mixed>
     */
    private static function keepNested(BlockRegistry $blocks, BlockDefinition $definition, array $block, array $stored): array
    {
        foreach ($definition->fields as $name => $field) {
            if (!BlockLists::holds($field) || !array_key_exists($name, $block)) {
                continue;
            }
            $kept = BlockLists::map($field, $block[$name], static fn (array $list): array => array_values(self::keepList($blocks, $list, $stored)));
            // Nothing kept: the value as given (its shape, JSON text included).
            if ($kept !== BlockLists::map($field, $block[$name], static fn (array $list): array => $list)) {
                $block[$name] = $kept;
            }
        }

        return $block;
    }

    /**
     * The block's system keys ("_uid", "_block") first, then its declared fields in their order,
     * then any other key as it was.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private static function inDeclaredOrder(BlockDefinition $definition, array $block): array
    {
        $out = [];
        foreach ($block as $key => $value) {
            if (str_starts_with($key, '_') && !isset($definition->fields[$key])) {
                $out[$key] = $value;
            }
        }
        foreach ($definition->fields as $name => $field) {
            if (array_key_exists($name, $block)) {
                $out[$name] = $block[$name];
            }
        }

        return $out + $block;
    }
}
