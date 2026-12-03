<?php

declare(strict_types=1);

namespace Preflow\Blocks\Values;

use Preflow\Blocks\BlockLists;
use Preflow\Blocks\Layouts\AreaLayoutSets;
use Preflow\Blocks\Layouts\AreasValue;
use Preflow\Blocks\Layouts\LayoutConfigException;
use Preflow\Blocks\Layouts\LayoutInput;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\CleansOnWrite;
use Preflow\Data\Values\DescribesShapes;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\HoldsSearchText;
use Preflow\Data\Values\ListsReferences;
use Preflow\Data\Values\ListsRichText;
use Preflow\Data\Values\ListsVisibleReferences;
use Preflow\Data\Values\MergesInput;

/**
 * An "areas" field's value (0.93; the columns block's columns), shape "areas_value": a layout from
 * the field's set and the blocks of each area, stored as {"layout": key or null, "areas": {name:
 * [blocks…]}} (AreasValue; JSON text on SQL).
 *
 * - toStored(): the input's blocks through BlocksFieldValue (each block field through its value),
 *   in every area; any other input passes through for the rules.
 * - toOutput(): {"layout": the stored key or null, "resolved": {"key", "fallback"} of the layout of
 *   the field's set the value shows with (AreaLayoutSet::resolve(); "fallback" true when a stored
 *   key could not be used; null for an empty set), "areas": that layout's areas in its order,
 *   "unplaced": the stored areas it lacks that hold blocks}, each block as a blocks field's
 *   (BlocksFieldValue::outputBlock()); an empty map is an object. (Until 0.94
 *   LayoutResource::areasField() read it; removed in 0.95.)
 * - merge(): LayoutInput's merge of an areas value (mergeField()'s rules): the areas the input names replace the stored ones, the
 *   others are kept (refusals as ValidationException with the field's keys).
 * - clean() and references(): every stored area's blocks, as a blocks field's (BlocksFieldValue).
 * - searchText() (HoldsSearchText, 0.95): the words of the blocks of the areas the stored layout
 *   shows (the layout of the field's set it resolves to, as toOutput()'s "areas"), as a blocks
 *   field's (BlocksFieldValue::listsText()); an area the layout lacks is never rendered and gives
 *   none. A field whose set is not registered gives every stored area's words.
 *
 * @since 0.93.0
 */
final class AreasFieldValue implements FieldValue, CleansOnWrite, MergesInput, ListsReferences, ListsVisibleReferences, DescribesShapes, HoldsSearchText, ListsRichText
{
    public const array SHAPES = [
        'areas_value' => 'A layout and its areas: an object {"layout": a key of the field\'s area layout set or null, "resolved": {"key", "fallback"} or null, "areas": the shown areas, "unplaced": stored areas the layout lacks}, each area a list of blocks. Written as {"layout", "areas"}.',
    ];

    /**
     * @param \Closure(): mixed        $sets  asked on read; must return AreaLayoutSets (0.95; a
     *        LayoutResource before), checked on read since a \Closure cannot be typed by its result
     * @param \Closure(): LayoutInput    $input asked on merge
     */
    public function __construct(
        private readonly BlocksFieldValue $blocks,
        private readonly \Closure $sets,
        private readonly \Closure $input,
    ) {}

    public function toStored(mixed $input, TypeFieldDefinition $field): mixed
    {
        if (!is_array($input) && !(is_string($input) && is_array(json_decode($input, true)))) {
            return $input;
        }

        return BlockLists::map($field, $input, $this->blocks->storedList(...));
    }

    /**
     * @return array{layout: ?string, resolved: array{key: string, fallback: bool}|null, areas: array<string, list<array<string, mixed>>>|\stdClass, unplaced: array<string, list<array<string, mixed>>>|\stdClass}
     * @throws LayoutConfigException when the field is no areas field, its set is not registered, or
     *         the second constructor argument gives no AreaLayoutSets (a 0.94 caller's LayoutResource)
     */
    public function toOutput(mixed $stored, TypeFieldDefinition $field): mixed
    {
        $name = BlockLists::setName($field);
        if ($field->type !== BlockLists::AREAS || $name === null) {
            throw new LayoutConfigException(sprintf('The field "%s" is no areas field with a set ("type": "areas", "layouts": "<set>").', $field->name));
        }
        $sets = ($this->sets)();
        if (!$sets instanceof AreaLayoutSets) {
            throw new LayoutConfigException('AreasFieldValue\'s second argument must return AreaLayoutSets (since 0.95; it was a LayoutResource): pass static fn () => $container->get(AreaLayoutSets::class).');
        }
        $set = $sets->get($name);
        $areas = AreasValue::fromStored($stored);
        $resolved = $areas->resolve($set);
        $placement = $areas->placement($set);

        return [
            'layout' => $areas->layout,
            'resolved' => $resolved === null ? null : ['key' => $resolved->key, 'fallback' => $areas->fallback($set)],
            'areas' => $this->map($placement->placed()),
            'unplaced' => $this->map($placement->unplaced()),
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $areas
     * @return array<string, list<array<string, mixed>>>|\stdClass
     */
    private function map(array $areas): array|\stdClass
    {
        if ($areas === []) {
            return new \stdClass();
        }
        foreach ($areas as $name => $list) {
            $areas[$name] = array_map($this->blocks->outputBlock(...), $list);
        }

        return $areas;
    }

    public function shape(TypeFieldDefinition $field): string
    {
        return 'areas_value';
    }

    public function shapes(): array
    {
        return self::SHAPES;
    }

    public function merge(mixed $stored, mixed $input, TypeFieldDefinition $field): mixed
    {
        return ($this->input)()->mergeAreasValue($field, $stored, $input);
    }

    public function clean(mixed $value, TypeFieldDefinition $field): mixed
    {
        return $this->blocks->clean($value, $field);
    }

    public function references(mixed $stored, TypeFieldDefinition $field): array
    {
        return $this->blocks->references($stored, $field);
    }

    public function visibleReferences(mixed $stored, TypeFieldDefinition $field): array
    {
        return $this->blocks->visibleReferences($stored, $field);
    }

    /**
     * The rich text of the blocks of every stored area (ListsRichText, 0.102.1), as
     * BlocksFieldValue::richTexts() gives it ("areas.<area>.<uid>.<field>").
     *
     * @return list<array{path: string, locale: ?string, html: string}>
     */
    public function richTexts(mixed $stored, TypeFieldDefinition $field): array
    {
        return $this->blocks->richTexts($stored, $field);
    }

    public function searchText(mixed $stored, TypeFieldDefinition $field): array
    {
        $sets = ($this->sets)();

        return $this->blocks->listsText(BlockLists::of($field, $stored, $sets instanceof AreaLayoutSets ? $sets : null));
    }
}
