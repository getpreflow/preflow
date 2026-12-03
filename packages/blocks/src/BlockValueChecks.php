<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Blocks\Layouts\AreaDefinition;
use Preflow\Blocks\Layouts\AreaLayoutSets;
use Preflow\Blocks\Layouts\AreasValue;
use Preflow\Blocks\Layouts\PageLayouts;
use Preflow\Blocks\Layouts\Rules\MessageRule;
use Preflow\Data\FieldKinds;
use Preflow\Data\FieldLabels;
use Preflow\Data\FieldVisibility;
use Preflow\Data\LocaleValue;
use Preflow\Data\Locales;
use Preflow\Data\TypeDefinition;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Validation\SelectRules;
use Preflow\Validation\Message;
use Preflow\Validation\ValidationRule;
use Preflow\Validation\ValidatorFactory;

/**
 * The values inside block lists, checked as a record's own fields are: every block list of every
 * field (BlockLists) and, for a type with page layouts, each area of "_areas" the layout shows
 * (an area it does not show is not checked: it is not shown). Each block is checked on its own
 * values, in the default language: each field's "validate" ("required" included), a select's
 * options (SelectRules, "options_from" reading the same block), the field type's checks
 * (FieldKinds::rules(): since 0.94 a nested blocks field's "min" and "max", Rules\BlockCount, keyed
 * "<field>.<uid>.<child>") and the rules an adapter or package adds (extraRules(), BlockRuleSources). A field its show_when hides
 * is not checked, nor is a field of the record its show_when hides or that the caller gives no
 * rules ([]: Folio's read-only fields). Lists nest to any depth; a block no class declares (any
 * more) is skipped.
 *
 * An areas field (0.92) is checked in the areas its layout shows, as a page's areas are.
 *
 * A nested-only block (#[Block(nested: true)], since 0.95) in a list whose field or area does not
 * list it in "allowed" is refused, keyed "<…><uid>._block" (validation.blocks.nested_only, naming the block's
 * label, translated by $blockLabels), and its
 * fields are not checked. In an area (a page's, an areas field's) that does not take the block at
 * all ("allowed" leaves it out, or "except" names it) the area's own check refuses it
 * (validation.layout.area_block, AreaContents), so it is not refused a second time here.
 * A block a blocks field's "except" names (since 0.100: a section's inner blocks leave out the
 * section) is refused the same way, keyed "<…><uid>._block" (validation.blocks.excepted, naming the
 * block's label), and its fields are not checked; a stored one is kept as a nested-only block is.
 * Since 0.101 a block a blocks field's "allowed" does not list (a non-empty "allowed": the only
 * blocks the field takes) is refused on every write path the same way and with the same message
 * (validation.blocks.excepted: it cannot be placed here), not only in Folio's picker; one already
 * stored in that list is kept, so a field whose "allowed" is narrowed later keeps its pages saving.
 * Since 0.96 a nested-only block already stored is kept: given the stored value, a block whose
 * [_uid, _block] pair the stored value holds in the same list (the same field or area, under the
 * same parent blocks) is not refused, as AreaContents keeps a stored block; one added, or moved
 * into another list, is.
 *
 * Error keys: "<field>.<uid>.<leaf>", nested "<field>.<uid>.<child>.<cuid>.<leaf>", page areas
 * "_areas.<area>.<uid>.<leaf>", an areas field "<field>.areas.<area>.<uid>.<leaf>".
 * BlocksServiceProvider runs these on every validated write of a typed record (a RecordRules
 * check), so Folio, imports, seeds and REST refuse the same values.
 *
 * @since 0.92.0
 */
final class BlockValueChecks
{
    /** @var list<\Closure(TypeFieldDefinition, BlockDefinition): list<string|ValidationRule>> */
    private array $extraRules = [];

    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly FieldKinds $kinds,
        private readonly ValidatorFactory $validators,
        private readonly ?PageLayouts $layouts = null,
        /** @var (\Closure(): ?FieldLabels)|null names a select's source in its message (DataManager::fieldLabels()) */
        private readonly ?\Closure $labels = null,
        /** The area layout sets (0.92): an areas field's blocks are checked in the areas its layout shows only. */
        private readonly ?AreaLayoutSets $sets = null,
        /** @var (\Closure(string): string)|null a block's label as a refusal names it (since 0.95: translated); null: the label as declared */
        private readonly ?\Closure $blockLabels = null,
        /** The packages' rule sources (0.96), asked on every check: a source added later (in a provider's boot()) applies too. */
        private readonly ?BlockRuleSources $sources = null,
    ) {}

    /**
     * Rules an adapter adds for a field of a block (Folio: its field types' rules that read the
     * block, HasBlockRules), after the field's own and its type's.
     *
     * @param \Closure(TypeFieldDefinition $field, BlockDefinition $block): list<string|ValidationRule> $rules
     */
    public function extraRules(\Closure $rules): void
    {
        $this->extraRules[] = $rules;
    }

    /**
     * The errors of the block values of a record of $def.
     *
     * @param array<string, mixed>       $values the record's values
     * @param array<string, list<mixed>> $given  the rules the caller gave per field ([] for a field: not checked)
     * @param array<string, mixed>|(\Closure(): ?array<string, mixed>)|null $stored the stored record's values (since 0.96):
     *        the nested-only blocks they hold in a list are kept there; null: every one is new. A closure
     *        giving them is called once at most, and only when a nested-only block would be refused
     *        (so a write that refuses none reads no stored record).
     * @return array<string, list<string>>
     */
    public function errors(TypeDefinition $def, array $values, array $given = [], array|\Closure|null $stored = null): array
    {
        $errors = [];
        $kept = $this->keptOnce(fn (): array => ($storedValues = $stored instanceof \Closure ? $stored() : $stored) === null ? [] : $this->keptIn($this->listsOf($def, $storedValues)));
        $hidden = array_flip(FieldVisibility::hiddenFieldsOf($def, $values));
        foreach ($def->fields as $name => $field) {
            if (isset($hidden[$name]) || ($given[$name] ?? null) === []) {
                continue;
            }
            foreach (BlockLists::of($field, $values[$name] ?? null, $this->sets) as $path => $list) {
                $errors += $this->listErrors($list, $def->locales, $name . '.' . ($path === '' ? '' : $path . '.'), $kept, ...$this->offeredIn($field, $values[$name] ?? null, $path));
            }
        }

        $type = $this->layouts?->forType($def->key);
        if ($type !== null && ($given[PageLayouts::AREAS] ?? null) !== []) {
            $resolved = $this->layouts->resolveValues($def, $values);
            foreach ($resolved?->placement->placed() ?? [] as $area => $list) {
                $definition = $resolved->layout?->areas[$area] ?? null;
                $errors += $this->listErrors($list, $def->locales, PageLayouts::AREAS . '.' . $area . '.', $kept, $definition->allowed ?? [], $definition);
            }
        }

        return $errors;
    }

    /**
     * The errors of one block list, keyed "<prefix><uid>.<leaf>".
     *
     * @param list<array<string, mixed>> $list
     * @param list<string>|null $offered the keys the list's field or area lists in "allowed" (since 0.95): a
     *                                   nested-only block it does not list is refused; null: not checked
     * @param array<mixed>|null $stored the stored value of the same list (since 0.96): the nested-only blocks it
     *                                  holds are kept, in their lists; null: every one is new
     * @param list<string> $except the keys the list's field leaves out ("except", since 0.100.0): refused, unless stored there
     * @return array<string, list<string>>
     *
     * The list is a blocks field's: since 0.101 a non-empty $offered (its "allowed") is the only
     * blocks it takes, and any other block is refused, unless stored there.
     */
    public function blocks(array $list, Locales $locales, string $prefix = '', ?array $offered = null, ?array $stored = null, array $except = []): array
    {
        $kept = $this->keptOnce(fn (): array => $stored === null ? [] : $this->keptIn([rtrim($prefix, '.') => $stored]));

        return $this->listErrors($list, $locales, $prefix, $kept, $offered, null, $except, $offered ?? []);
    }

    /**
     * $kept, called once at most: on first use, its result kept for the walk.
     *
     * @param \Closure(): array<string, list<array{string, string}>> $kept
     * @return \Closure(): array<string, list<array{string, string}>>
     */
    private function keptOnce(\Closure $kept): \Closure
    {
        $pairs = null;

        return static function () use (&$pairs, $kept): array {
            return $pairs ??= $kept();
        };
    }

    /**
     * The block lists of a record's values, keyed by their error prefix without its last dot:
     * "<field>", "<field>.areas.<area>", "_areas.<area>" (the areas its layout shows).
     *
     * @param array<string, mixed> $values
     * @return array<string, array<mixed>>
     */
    private function listsOf(TypeDefinition $def, array $values): array
    {
        $lists = [];
        foreach ($def->fields as $name => $field) {
            foreach (BlockLists::of($field, $values[$name] ?? null, $this->sets) as $path => $list) {
                $lists[$name . ($path === '' ? '' : '.' . $path)] = $list;
            }
        }
        if ($this->layouts?->forType($def->key) !== null) {
            foreach ($this->layouts->resolveValues($def, $values)?->placement->placed() ?? [] as $area => $list) {
                $lists[PageLayouts::AREAS . '.' . $area] = $list;
            }
        }

        return $lists;
    }

    /**
     * The [_uid, _block] pairs of the blocks in $lists, at any depth, keyed by the error prefix of
     * the list that holds them ("<field>.", "<field>.<uid>.<child>."): a block is kept only in the
     * list it is stored in, wherever that list's parents moved to.
     *
     * @param array<string, array<mixed>> $lists keyed by their prefix without its last dot
     * @return array<string, list<array{string, string}>>
     */
    private function keptIn(array $lists): array
    {
        $kept = [];
        $errorPathOf = []; // a block's walk path ("sections.0") => its error path ("sections.<uid>")
        BlockWalk::each($this->blocks, $lists, static function (array $block, ?BlockDefinition $definition, string $at) use (&$kept, &$errorPathOf): void {
            $dot = strrpos($at, '.');
            $list = $dot === false ? '' : substr($at, 0, $dot);
            $index = $dot === false ? $at : substr($at, $dot + 1);
            // The list's error path: its parent block's, with the rest of the list's walk path.
            $listPath = $list;
            for ($parent = $list; ($cut = strrpos($parent, '.')) !== false;) {
                $parent = substr($parent, 0, $cut);
                if (isset($errorPathOf[$parent])) {
                    $listPath = $errorPathOf[$parent] . substr($list, strlen($parent));
                    break;
                }
            }
            $errorPathOf[$at] = ($listPath === '' ? '' : $listPath . '.') . BlockLists::uidOf($block, (int) $index);
            $uid = $block['_uid'] ?? null;
            if (is_string($uid) && $uid !== '' && is_string($block['_block'] ?? null)) {
                $kept[$listPath === '' ? '' : $listPath . '.'][] = [$uid, $block['_block']];
            }
        }, '', $this->sets);

        return $kept;
    }

    /**
     * blocks(), for a list in $area (a page's area, an areas field's): a nested-only block the area
     * does not take is left to the area's check (AreaContents), which refuses it already.
     *
     * @param list<array<string, mixed>> $list
     * @param \Closure(): array<string, list<array{string, string}>> $kept the stored [_uid, _block] pairs per list prefix (keptIn()), asked only for a block it would refuse
     * @param list<string>|null $offered
     * @param list<string> $except the keys the list's blocks field leaves out (since 0.100)
     * @param list<string> $only the keys a blocks field's "allowed" lists (since 0.101): when not empty, the only blocks the list takes
     * @return array<string, list<string>>
     */
    private function listErrors(array $list, Locales $locales, string $prefix, \Closure $kept, ?array $offered, ?AreaDefinition $area, array $except = [], array $only = []): array
    {
        $errors = [];
        foreach (array_values(array_filter($list, 'is_array')) as $index => $block) {
            $definition = $this->blocks->get((string) ($block['_block'] ?? ''));
            if ($definition === null) {
                continue;
            }
            $uid = BlockLists::uidOf($block, $index);
            // A block the list's field leaves out ("except") or does not allow ("allowed", since
            // 0.101), or a nested-only block the list does not offer, unless the stored value holds it there.
            // A nested-only block keeps its own message (it names where the block belongs).
            $excepted = in_array($definition->key, $except, true);
            $refused = $excepted ? 'validation.blocks.excepted' : ($definition->nested && $offered !== null && !in_array($definition->key, $offered, true) && ($area === null || $area->accepts($definition->key)) ? 'validation.blocks.nested_only' : null);
            if ($refused === null && $only !== [] && !in_array($definition->key, $only, true)) {
                $refused = 'validation.blocks.excepted';
            }
            if ($refused !== null && !(is_string($block['_uid'] ?? null) && in_array([$block['_uid'], $definition->key], $kept()[$prefix] ?? [], true))) {
                $key = $prefix . $uid . '._block';
                $errors += $this->validators->make([$key => [new MessageRule(new Message($refused, ['block' => $this->blockLabels !== null ? ($this->blockLabels)($definition->label) : $definition->label]))]], [])->validate()->errors();
                continue;
            }
            $hidden = array_flip($this->blocks->hiddenFieldsOf($definition->key, $block));
            // The whole block is the data (in the default language), so a rule may read another
            // field of it (a select's "options_from"); only the fields with rules are checked.
            $data = [];
            $rules = [];
            foreach ($definition->fields as $name => $field) {
                $nested = BlockLists::of($field, $block[$name] ?? null, $this->sets);
                if (BlockLists::holds($field)) {
                    $data[$name] = $block[$name] ?? null;
                    if (!isset($hidden[$name])) {
                        foreach ($nested as $path => $children) {
                            $errors += $this->listErrors($children, $locales, $prefix . $uid . '.' . $name . '.' . ($path === '' ? '' : $path . '.'), $kept, ...$this->offeredIn($field, $block[$name] ?? null, $path));
                        }
                    }
                } else {
                    $data[$name] = $field->translatable
                        ? LocaleValue::pick($block[$name] ?? null, $locales, $locales->default)
                        : LocaleValue::default($block[$name] ?? null, $locales);
                }
                if (isset($hidden[$name])) {
                    continue;
                }
                $fieldRules = $this->rulesOf($field, $definition, $locales);
                if ($fieldRules !== []) {
                    $rules[$name] = $fieldRules;
                }
            }
            if ($rules === []) {
                continue;
            }
            foreach ($this->validators->make($rules, $data)->validate()->errors() as $field => $messages) {
                $errors[$prefix . $uid . '.' . $field] ??= $messages;
            }
        }

        return $errors;
    }

    /**
     * The keys the list at $path of a field's value is offered: a blocks field's "allowed", an
     * areas field's area's (of the layout its set resolves; none without the set), with that area
     * (null for a blocks field, or an area the layout does not have), and the keys a blocks field
     * leaves out ("except", since 0.100; an area's own check refuses those of an area), and the
     * keys a blocks field allows ("allowed", since 0.101: when not empty the only blocks it takes;
     * [] for an area, whose own check refuses what it does not take). [] lists none, so a
     * nested-only block is refused there.
     *
     * @return array{list<string>, ?AreaDefinition, list<string>, list<string>}
     */
    private function offeredIn(TypeFieldDefinition $field, mixed $value, string $path): array
    {
        if ($field->type === BlockLists::BLOCKS) {
            $allowed = self::keys($field->config['allowed'] ?? []);

            return [$allowed, null, self::keys($field->config['except'] ?? []), $allowed];
        }
        $set = BlockLists::setName($field);
        if ($set === null || $this->sets === null || !$this->sets->has($set) || !str_starts_with($path, 'areas.')) {
            return [[], null, [], []];
        }
        $area = AreasValue::fromStored($value)->resolve($this->sets->get($set))?->areas[substr($path, 6)] ?? null;

        return [$area->allowed ?? [], $area, [], []];
    }

    /**
     * The block keys of a blocks field's "allowed" or "except".
     *
     * @return list<string>
     */
    private static function keys(mixed $keys): array
    {
        return array_values(array_filter((array) $keys, 'is_string'));
    }

    /**
     * A block field's rules: its "validate", a select's options, its type's checks, the adapters'
     * rules, the packages' rule sources (given the locales the block values are checked in); a rule
     * name once, a rule object once.
     *
     * @return list<string|ValidationRule>
     */
    private function rulesOf(TypeFieldDefinition $field, BlockDefinition $block, Locales $locales): array
    {
        $lists = [$field->validate, SelectRules::of($field, $block->fields, $this->kinds, $this->labels !== null ? ($this->labels)() : null), $this->kinds->rulesOf($field)];
        foreach ($this->extraRules as $extra) {
            $lists[] = $extra($field, $block);
        }
        foreach ($this->sources?->all() ?? [] as $source) {
            $lists[] = $source($field, $block, $locales);
        }
        $rules = [];
        $seen = [];
        foreach ($lists as $list) {
            foreach ($list as $rule) {
                $id = is_object($rule) ? 'o' . spl_object_id($rule) : 's' . $rule;
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $rules[] = $rule;
                }
            }
        }

        return $rules;
    }
}
