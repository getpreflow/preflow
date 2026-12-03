<?php

declare(strict_types=1);

namespace Preflow\Blocks\Values;

use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockLists;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\BlockWalk;
use Preflow\Blocks\HiddenBlockFields;
use Preflow\Blocks\Layouts\Rules\MessageRule;
use Preflow\Data\FieldKinds;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Data\Values\CleansOnWrite;
use Preflow\Data\Values\DescribesShapes;
use Preflow\Data\Values\FieldValue;
use Preflow\Data\Values\HoldsSearchText;
use Preflow\Data\Values\ListsReferences;
use Preflow\Data\Values\ListsRichText;
use Preflow\Data\Values\ListsVisibleReferences;
use Preflow\Data\Values\MergesInput;
use Preflow\Data\Values\StoredCleaning;
use Preflow\Validation\Message;
use Preflow\Validation\RuleFactory;
use Preflow\Validation\ValidationException;
use Preflow\Validation\ValidatorFactory;

/**
 * A "blocks" field's value (0.93), shape "blocks": a list of blocks, each an object with "_uid",
 * "_block" (a block key) and its fields. Each block field is read and written through its own
 * value (FieldKinds::valueOf(): a number stored as text reads as a number, rich text is cleaned,
 * a nested blocks or areas field through this value or AreasFieldValue, to any depth); a
 * translatable block field keeps its locale map, each locale through the value. A block no class
 * declares, and a key its block does not declare, are kept as given.
 *
 * - toStored(): a list (or its JSON text) with each block's fields through their toStored(); any
 *   other input passes through for the rules. A block's "_hidden" (since 0.101, BlockLists::HIDDEN)
 *   is kept when true and dropped otherwise, so a block shown again stores nothing.
 * - toOutput(): the stored list (JSON text on SQL included) as BlockRegistry::visibleBlock() reads
 *   it (a field its show_when hides is null), each field through its toOutput(); none is [], and
 *   so is a stored value that is no list (reading never writes: it stays as stored). A field
 *   declared "hidden": true is left out (0.94, as a type's own: no API reads it).
 * - merge() (MergesInput, 0.94: the write class, RecordInput): toStored() of the given list, a
 *   block field declared hidden refused when given (validation.record.unknown_field at
 *   "<field>.<uid>.<leaf>", nested lists too) and its stored value kept when the block (matched by
 *   uid and key anywhere in the stored value, 0.95) leaves it out; a uid given to two blocks
 *   anywhere in the list refused (0.95, validation.layout.uid_twice as LayoutInput's). Folio's
 *   form builds its value itself and edits such fields.
 * - clean() (on every typed write, StoredCleaning): each block's fields cleaned that clean on
 *   write (rich text), in every list the value holds (BlockLists::map()), and (since 0.101) a
 *   "_hidden" that is not true dropped, as toStored() drops it; a clean value comes back
 *   as given, the same array or the same JSON text, so its bytes and the change date stay; a
 *   cleaned JSON text stays JSON text.
 * - references(): the records every block field references (ListsReferences), by target type, each
 *   id once (a hidden field's too: media's usage check counts them). visibleReferences()
 *   (ListsVisibleReferences, 0.93): the same without the fields their show_when hides and (0.94)
 *   those declared hidden, for the read side.
 * - searchText() (HoldsSearchText, 0.95: a type with "searchValues", Search\SearchTexts): the words
 *   of every block, nested lists included, at any depth, and of the areas an areas field's layout
 *   shows (through that field's own value, AreasFieldValue: an area the layout lacks is never
 *   rendered, so it gives no words): its text kinds (string, text,
 *   rich text without its tags, entities decoded; each locale of a translatable one) and the words
 *   of a field whose own value gives words (a link's label). Never code or another kind, a field
 *   whose config says "searchable": false, one declared hidden (unless it says "searchable": true,
 *   as a type's own), or one its show_when hides (BlockRegistry::hiddenFieldsOf()). Since 0.101 a
 *   block its editor hid ("_hidden": true) gives no words, nor the blocks nested in it, and
 *   visibleReferences() leaves it out too (references() keeps it: media's usage check counts it).
 *
 * - richTexts() (ListsRichText, 0.102.1: `preflow richtext:blank-starts`): every rich text of every
 *   stored block, hidden ones included (they can be shown again), nested lists and every stored
 *   area at any depth, with its path in the field ("<uid>.<field>", "<uid>.<field>.<uid>.<field>",
 *   "areas.<area>.<uid>.<field>") and the locale of a translatable one.
 *
 * The same walk serves an areas field (AreasFieldValue) and a page's "_areas" through the methods
 * marked @internal.
 *
 * @since 0.93.0
 */
final class BlocksFieldValue implements FieldValue, CleansOnWrite, MergesInput, ListsReferences, ListsVisibleReferences, DescribesShapes, HoldsSearchText, ListsRichText
{
    /** The block field types whose own text is words (rich text without its tags); code is none. */
    private const array TEXT_KINDS = ['string' => false, 'text' => false, 'richtext' => true];

    public const array SHAPES = [
        'blocks' => 'A list of blocks: each an object with "_uid", "_block" (a key of "blocks") and its fields, each in its own shape (a translatable one a map of locale => value); [] when none. A block with "_hidden": true is hidden by its editor: kept, but not on the page; "_hidden": false shows it again.',
    ];

    private ?StoredCleaning $cleaning = null;

    /**
     * @param \Closure(): BlockRegistry $blocks asked on use: the registry is built on the first
     *        read or write, not when the value is registered
     * @param FieldKinds $kinds the kinds whose values a block's fields use (the DataManager's)
     * @param (\Closure(): ValidatorFactory)|null $validators words merge()'s refusals (0.94; the app's
     *        factory, asked on use); null: one without a translator of its own
     * @param (\Closure(string): string)|null $labels a block's label as merge()'s refusals name it
     *        (0.95: a key-shaped one translated in the request's language); null: as declared
     */
    public function __construct(
        private readonly \Closure $blocks,
        private readonly FieldKinds $kinds,
        private readonly ?\Closure $validators = null,
        private readonly ?\Closure $labels = null,
    ) {}

    public function toStored(mixed $input, TypeFieldDefinition $field): mixed
    {
        $list = self::decoded($input);
        if (!is_array($list)) {
            return $input;
        }

        return array_map(fn (mixed $block): mixed => is_array($block) ? $this->storedBlock($block) : $block, $list);
    }

    /**
     * The given list stored (toStored()), with each block field declared hidden refused when given
     * and kept from the stored block of the same uid and key when left out, wherever in the stored
     * value that block was (0.95: a move to another parent keeps it), at any depth. A uid given to
     * two blocks anywhere in the list is refused (0.95, as LayoutInput refuses one in areas).
     *
     * @throws ValidationException a hidden field given ("<field>.<uid>.<leaf>"), a uid given twice
     *         ("<field>.<i>._uid", nested "<field>.<i>.<child>.<j>._uid")
     */
    public function merge(mixed $stored, mixed $input, TypeFieldDefinition $field): mixed
    {
        $list = self::decoded($input);
        if (!is_array($list)) {
            return $this->toStored($input, $field);
        }
        $registry = ($this->blocks)();
        $refused = HiddenBlockFields::inList($registry, $list, $field->name . '.', $this->labels);
        $refused += self::doubledUids($registry, $list, $field->name);
        if ($refused !== []) {
            $rules = [];
            foreach ($refused as $key => $message) {
                $rules[$key] = [new MessageRule($message)];
            }
            $validators = $this->validators !== null ? ($this->validators)() : new ValidatorFactory(new RuleFactory());

            throw new ValidationException($validators->make($rules, [])->validate());
        }
        $before = self::decoded($stored);
        $byUid = HiddenBlockFields::byUid($registry, [is_array($before) ? array_values(array_filter($before, 'is_array')) : []]);

        return $this->toStored(HiddenBlockFields::keepList($registry, $list, $byUid), $field);
    }

    /**
     * The refusals of a uid given to more than one block of a written list, nested lists and the
     * areas of a block's areas field included, keyed as LayoutInput keys them; a block without a
     * uid is a new one. A uid's format is not checked here (a blocks field takes any string as a
     * uid, as it did before 0.95); only LayoutInput, for areas, refuses one that is not 16 hex digits.
     *
     * @param array<mixed> $list
     * @param string       $at   the list's key ("sections")
     * @return array<string, Message>
     */
    private static function doubledUids(BlockRegistry $registry, array $list, string $at): array
    {
        $refused = [];
        $taken = [];
        // map(), not each(): the blocks nested in a refused one are not checked (as before 0.96).
        BlockWalk::map($registry, $list, static function (array $block, ?BlockDefinition $definition, string $here, \Closure $children) use (&$taken, &$refused): array {
            $uid = $block['_uid'] ?? null;
            if (is_string($uid) && $uid !== '') {
                if (isset($taken[$uid])) {
                    $refused[$here . '._uid'] = new Message('validation.layout.uid_twice', ['uid' => $uid]);

                    return $block;
                }
                $taken[$uid] = true;
            }

            return $children($block);
        }, $at);

        return $refused;
    }

    /** @return list<array<string, mixed>> the blocks; none is [], and so is anything stored that is no list */
    public function toOutput(mixed $stored, TypeFieldDefinition $field): array
    {
        $list = self::decoded($stored);
        if (!is_array($list)) {
            return [];
        }

        return array_map($this->outputBlock(...), array_values(array_filter($list, 'is_array')));
    }

    public function shape(TypeFieldDefinition $field): string
    {
        return 'blocks';
    }

    public function shapes(): array
    {
        return self::SHAPES;
    }

    public function clean(mixed $value, TypeFieldDefinition $field): mixed
    {
        // A translatable field's map (StoredCleaning hands it decoded): each locale's list.
        if ($field->translatable && $field->type === BlockLists::BLOCKS && is_array($value) && $value !== [] && !array_is_list($value)) {
            foreach ($value as $locale => $one) {
                $value[$locale] = $this->cleanLists($one, $field);
            }

            return $value;
        }

        return $this->cleanLists($value, $field);
    }

    public function references(mixed $stored, TypeFieldDefinition $field): array
    {
        return $this->walkReferences($stored, $field, visible: false);
    }

    /**
     * references() without what a block field its show_when hides holds (it reads null), at any
     * depth (nested blocks, columns): what the read side shows.
     */
    public function visibleReferences(mixed $stored, TypeFieldDefinition $field): array
    {
        return $this->walkReferences($stored, $field, visible: true);
    }

    /** @return array<string, list<string>> */
    private function walkReferences(mixed $stored, TypeFieldDefinition $field, bool $visible): array
    {
        $found = [];
        foreach (BlockLists::of($field, $stored) as $list) {
            foreach ($list as $block) {
                if ($visible && BlockLists::isHidden($block)) {
                    continue; // hidden by its editor (0.101): not on the page; references() still counts it
                }
                $this->blockReferences($block, $found, $visible);
            }
        }

        return self::unique($found);
    }

    /**
     * The words of every block the value holds (see the class): a blocks field's list (JSON text
     * included). An areas field's value gives its words through AreasFieldValue (the shown areas).
     *
     * @return list<string>
     */
    public function searchText(mixed $stored, TypeFieldDefinition $field): array
    {
        if ($field->type === BlockLists::AREAS) {
            $value = $this->kinds->valueOf($field);

            return $value instanceof HoldsSearchText && $value !== $this ? $value->searchText($stored, $field) : [];
        }

        return $this->listsText(BlockLists::of($field, $stored));
    }

    /** @return list<array{path: string, locale: ?string, html: string}> */
    public function richTexts(mixed $stored, TypeFieldDefinition $field): array
    {
        $found = [];
        foreach (BlockLists::of($field, $stored) as $path => $list) {
            foreach ($list as $index => $block) {
                $this->blockRichTexts($block, ($path === '' ? '' : $path . '.') . BlockLists::uidOf($block, $index), $found);
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $block
     * @param list<array{path: string, locale: ?string, html: string}> $found
     */
    private function blockRichTexts(array $block, string $at, array &$found): void
    {
        $definition = ($this->blocks)()->get(is_string($block['_block'] ?? null) ? $block['_block'] : '');
        if ($definition === null) {
            return;
        }
        foreach ($definition->fields as $name => $field) {
            if (!array_key_exists($name, $block) || $block[$name] === null) {
                continue;
            }
            $here = $at . '.' . $name;
            if (BlockLists::holds($field)) {
                foreach ($this->richTexts($block[$name], $field) as $piece) {
                    $found[] = ['path' => $here . '.' . $piece['path'], 'locale' => $piece['locale'], 'html' => $piece['html']];
                }
                continue;
            }
            $value = $this->kinds->valueOf($field);
            if (!$value instanceof ListsRichText) {
                continue;
            }
            $locales = $field->translatable && is_array($block[$name]) && $block[$name] !== [] && !array_is_list($block[$name])
                ? $block[$name] : ['' => $block[$name]];
            foreach ($locales as $locale => $one) {
                foreach ($value->richTexts($one, $field) as $piece) {
                    $found[] = [
                        'path' => $here . ($piece['path'] !== '' ? '.' . $piece['path'] : ''),
                        'locale' => $piece['locale'] ?? (is_string($locale) && $locale !== '' ? $locale : null),
                        'html' => $piece['html'],
                    ];
                }
            }
        }
    }

    /**
     * The words of the blocks of these lists (the shown areas of an areas value, a page's placed
     * areas), as searchText() gives them.
     *
     * @param array<array-key, list<array<string, mixed>>> $lists
     * @return list<string>
     * @internal
     */
    public function listsText(array $lists): array
    {
        $pieces = [];
        foreach ($lists as $list) {
            foreach ($list as $block) {
                if (BlockLists::isHidden($block)) {
                    continue; // hidden by its editor (0.101): its words, and those of the blocks in it, are not on the page
                }
                $this->blockWords($block, $pieces);
            }
        }

        return $pieces;
    }

    /**
     * @param array<string, mixed> $block
     * @param list<string> $pieces
     */
    private function blockWords(array $block, array &$pieces): void
    {
        $registry = ($this->blocks)();
        $key = is_string($block['_block'] ?? null) ? $block['_block'] : '';
        $definition = $registry->get($key);
        if ($definition === null) {
            return;
        }
        $hidden = array_flip($registry->hiddenFieldsOf($key, $block));
        foreach ($definition->fields as $name => $field) {
            if (!array_key_exists($name, $block) || isset($hidden[$name]) || !self::searched($field)) {
                continue;
            }
            if (BlockLists::holds($field)) {
                array_push($pieces, ...$this->searchText($block[$name], $field));
                continue;
            }
            $value = $this->kinds->valueOf($field);
            $values = $field->translatable && is_array($block[$name]) && $block[$name] !== [] && !array_is_list($block[$name])
                ? array_values($block[$name]) : [$block[$name]];
            foreach ($values as $one) {
                if (isset(self::TEXT_KINDS[$field->type])) {
                    if (is_string($one)) {
                        $pieces[] = self::TEXT_KINDS[$field->type] ? self::withoutTags($one) : $one;
                    }
                } elseif ($value instanceof HoldsSearchText && $one !== null) {
                    array_push($pieces, ...$value->searchText($one, $field));
                }
            }
        }
    }

    /**
     * Whether a block field may give words: not when its config says "searchable": false, and a
     * field declared hidden only when it says "searchable": true. A "searchable" that is no
     * boolean is refused when the registry is built (BlockRegistry).
     */
    private static function searched(TypeFieldDefinition $field): bool
    {
        $searchable = $field->config['searchable'] ?? $field->searchable;
        if ($searchable === false) {
            return false;
        }

        return $searchable === true || !HiddenBlockFields::declared($field);
    }

    /**
     * Rich text as words: every tag a space, entities decoded. It relies on rich text being
     * cleaned on write (StoredCleaning: no script or style elements), else their text would count.
     */
    private static function withoutTags(string $html): string
    {
        $text = (string) preg_replace('/<[^>]*>/', ' ', $html);

        return str_replace("\u{00A0}", ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The value of a field holding blocks (a blocks field, an areas field: BlockLists) with every
     * block cleaned: the value as given when nothing changed; JSON text stays JSON text.
     *
     * @internal
     */
    public function cleanLists(mixed $value, TypeFieldDefinition $field): mixed
    {
        $decoded = self::decoded($value);
        if (!is_array($decoded)) {
            return $value;
        }
        $cleaned = BlockLists::map($field, $decoded, $this->cleanList(...));
        if ($cleaned === BlockLists::map($field, $decoded, static fn (array $list): array => $list)) {
            return $value;
        }

        return is_string($value) ? json_encode($cleaned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : $cleaned;
    }

    /**
     * A page's "_areas" (area name => list of blocks, or its JSON text) with every block cleaned,
     * every stored area included: the value as given when nothing changed; JSON text stays JSON text.
     *
     * @internal
     */
    public function cleanAreaMap(mixed $areas): mixed
    {
        $decoded = self::decoded($areas);
        if (!is_array($decoded) || $decoded === []) {
            return $areas;
        }
        $field = new TypeFieldDefinition('_areas', BlockLists::AREAS);
        $value = ['layout' => null, 'areas' => $decoded];
        $cleaned = BlockLists::map($field, $value, fn (array $list): array => array_map($this->cleanBlock(...), $list));
        if ($cleaned === BlockLists::map($field, $value, static fn (array $list): array => $list)) {
            return $areas;
        }
        $map = $cleaned['areas'];

        return is_string($areas) ? json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : $map;
    }

    /**
     * The rich text of a page's areas ("_areas": {area: [blocks…]}, JSON text on SQL included), as
     * richTexts() gives a blocks field's, each piece's path starting with its area
     * ("main.<uid>.body"): what blocks register for `preflow richtext:check` (0.102.2).
     *
     * @return list<array{path: string, locale: ?string, html: string}>
     * @internal
     */
    public function areaMapRichTexts(mixed $areas): array
    {
        $decoded = self::decoded($areas);
        if (!is_array($decoded) || $decoded === []) {
            return [];
        }
        $pieces = $this->richTexts(['layout' => null, 'areas' => $decoded], new TypeFieldDefinition('_areas', BlockLists::AREAS));

        return array_map(static fn (array $piece): array => ['path' => str_starts_with($piece['path'], 'areas.') ? substr($piece['path'], 6) : $piece['path']] + $piece, $pieces);
    }

    /**
     * A block as an API reads it: visibleBlock() (fields its show_when hides null), each declared
     * field through its value's toOutput(), a field declared hidden left out (0.94); a block no
     * class declares as given.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     * @internal
     */
    public function outputBlock(array $block): array
    {
        $registry = ($this->blocks)();
        $key = is_string($block['_block'] ?? null) ? $block['_block'] : '';
        $definition = $registry->get($key);
        if ($definition === null) {
            return $block;
        }
        $hidden = array_flip($registry->hiddenFieldsOf($key, $block));
        $block = $registry->visibleBlock($block);
        foreach ($definition->fields as $name => $field) {
            if (HiddenBlockFields::declared($field)) {
                unset($block[$name]);
                continue;
            }
            if (!array_key_exists($name, $block) || isset($hidden[$name])) {
                continue;
            }
            $value = $this->kinds->valueOf($field);
            $block[$name] = self::perLocale($block[$name], $field, static fn (mixed $one): mixed => $value->toOutput($one, $field));
        }

        return $block;
    }

    /**
     * A block cleaned on write: its declared fields that clean on write (StoredCleaning::fields());
     * a block no class declares as given.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     * @internal
     */
    public function cleanBlock(array $block): array
    {
        $block = self::withHiddenFlag($block);
        $definition = ($this->blocks)()->get(is_string($block['_block'] ?? null) ? $block['_block'] : '');

        return $definition === null ? $block : $this->cleaning()->fields($block, $definition->fields);
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, list<string>> $found
     */
    private function blockReferences(array $block, array &$found, bool $visible = false): void
    {
        $registry = ($this->blocks)();
        $key = is_string($block['_block'] ?? null) ? $block['_block'] : '';
        $definition = $registry->get($key);
        if ($definition === null) {
            return;
        }
        $hidden = $visible ? array_flip($registry->hiddenFieldsOf($key, $block)) : [];
        foreach ($definition->fields as $name => $field) {
            if (!array_key_exists($name, $block) || isset($hidden[$name]) || ($visible && HiddenBlockFields::declared($field))) {
                continue;
            }
            $value = $this->kinds->valueOf($field);
            if (!$value instanceof ListsReferences) {
                continue;
            }
            $values = $field->translatable && is_array($block[$name]) && $block[$name] !== [] && !array_is_list($block[$name]) && !BlockLists::holds($field)
                ? array_values($block[$name]) : [$block[$name]];
            foreach ($values as $one) {
                $references = $visible && $value instanceof ListsVisibleReferences ? $value->visibleReferences($one, $field) : $value->references($one, $field);
                foreach ($references as $type => $ids) {
                    $found[$type] ??= [];
                    array_push($found[$type], ...$ids);
                }
            }
        }
    }

    /**
     * A list of blocks as toStored() stores it: each block's fields through their toStored().
     *
     * @param list<array<string, mixed>> $list
     * @return list<array<string, mixed>>
     * @internal
     */
    public function storedList(array $list): array
    {
        return array_map($this->storedBlock(...), $list);
    }

    /**
     * @param list<array<string, mixed>> $list
     * @return list<array<string, mixed>>
     */
    private function cleanList(array $list): array
    {
        return array_map($this->cleanBlock(...), $list);
    }

    /**
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function storedBlock(array $block): array
    {
        $block = self::withHiddenFlag($block);
        $definition = ($this->blocks)()->get(is_string($block['_block'] ?? null) ? $block['_block'] : '');
        if ($definition === null) {
            return $block;
        }
        foreach ($definition->fields as $name => $field) {
            if (array_key_exists($name, $block)) {
                $value = $this->kinds->valueOf($field);
                $block[$name] = self::perLocale($block[$name], $field, static fn (mixed $one): mixed => $value->toStored($one, $field));
            }
        }

        return $block;
    }

    /**
     * The block with its "_hidden" (BlockLists::HIDDEN, since 0.101) kept only when true: a block
     * shown again stores nothing.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private static function withHiddenFlag(array $block): array
    {
        if (array_key_exists(BlockLists::HIDDEN, $block) && !BlockLists::isHidden($block)) {
            unset($block[BlockLists::HIDDEN]);
        }

        return $block;
    }

    /** $step on the value, or on each locale of a translatable field's map. */
    private static function perLocale(mixed $value, TypeFieldDefinition $field, \Closure $step): mixed
    {
        if ($field->translatable && is_array($value) && $value !== [] && !array_is_list($value) && !BlockLists::holds($field)) {
            return array_map($step, $value);
        }

        return $step($value);
    }

    /**
     * Each target type's ids once, in the order found.
     *
     * @param array<string, list<string>> $found
     * @return array<string, list<string>>
     */
    private static function unique(array $found): array
    {
        $out = [];
        foreach ($found as $type => $ids) {
            if ($ids !== []) {
                $out[$type] = array_values(array_unique($ids));
            }
        }

        return $out;
    }

    /** JSON text (a SQL driver's) decoded; anything else as given; text that is no JSON as given. */
    private static function decoded(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if (trim($value) === '') {
            return '';
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : $value;
    }

    private function cleaning(): StoredCleaning
    {
        return $this->cleaning ??= new StoredCleaning($this->kinds);
    }
}
