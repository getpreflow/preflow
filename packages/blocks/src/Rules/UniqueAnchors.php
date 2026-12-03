<?php

declare(strict_types=1);

namespace Preflow\Blocks\Rules;

use Preflow\Blocks\BlockLists;
use Preflow\Blocks\BlockRegistry;
use Preflow\Blocks\Layouts\AreaLayoutSets;
use Preflow\Blocks\Layouts\PageLayouts;
use Preflow\Blocks\Menu\Anchors;
use Preflow\Blocks\Menu\MenuSection;
use Preflow\Data\Locales;
use Preflow\Data\TypeDefinition;
use Preflow\Validation\Message;

/**
 * No two sections of one blocks list share an anchor: of two MenuSection blocks with the same
 * anchor (Anchors::effective(): the stored anchor, else the title's slug) in one list, the later
 * one is refused, keyed at its anchor field ("<field>.<uid>.<anchor field>", nested
 * "<field>.<uid>.<child>.<cuid>.<anchor field>", page areas "_areas.<area>.<uid>.<anchor field>"),
 * so an editor sees it beside the block and an API client knows which one.
 * Message: validation.blocks.anchor_taken (":anchor").
 *
 * Each list is compared on its own (a nested list is not compared with its parent's), in every
 * content locale, each block read as blocks() reads it there. A section without title and anchor
 * has no anchor to compare. BlocksServiceProvider runs it on every validated write of a typed
 * record (a RecordRules check, beside the block count), with or without Folio.
 *
 * @since 0.100.0
 */
final class UniqueAnchors
{
    private ?bool $hasSections = null;

    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly ?AreaLayoutSets $sets = null,
        private readonly ?PageLayouts $layouts = null,
    ) {}

    /**
     * The refusals in a record's block lists: every blocks and areas field and, for a type with
     * page layouts, the areas its layout shows. A field the caller gives no rules ([]) is not checked.
     *
     * @param array<string, mixed>       $values the record's values
     * @param array<string, list<mixed>> $given  the rules the caller gave per field
     * @return array<string, Message>
     */
    public function problems(TypeDefinition $def, array $values, array $given = []): array
    {
        if (!$this->hasSections()) {
            return [];
        }
        $problems = [];
        foreach ($def->fields as $name => $field) {
            if (($given[$name] ?? null) === []) {
                continue;
            }
            foreach (BlockLists::of($field, $values[$name] ?? null, $this->sets) as $path => $list) {
                $problems += $this->inList($list, $def->locales, $name . '.' . ($path === '' ? '' : $path . '.'));
            }
        }
        if ($this->layouts?->forType($def->key) !== null && ($given[PageLayouts::AREAS] ?? null) !== []) {
            foreach ($this->layouts->resolveValues($def, $values)?->placement->placed() ?? [] as $area => $list) {
                $problems += $this->inList($list, $def->locales, PageLayouts::AREAS . '.' . $area . '.');
            }
        }

        return $problems;
    }

    /**
     * The refusals in one list and the lists nested in its blocks, keyed "<prefix><uid>.<anchor field>".
     *
     * @param array<mixed> $list
     * @return array<string, Message>
     */
    public function inList(array $list, Locales $locales, string $prefix = ''): array
    {
        $blocks = array_values(array_filter($list, 'is_array'));
        $problems = [];
        foreach ($locales->available as $locale) {
            $seen = [];
            foreach ($blocks as $index => $block) {
                $class = $this->blocks->get(is_string($block['_block'] ?? null) ? $block['_block'] : '')?->class;
                if ($class === null || !is_subclass_of($class, MenuSection::class)) {
                    continue;
                }
                $anchor = Anchors::effective($this->blocks->localizedBlock($block, $locales, $locale), $class, $locale);
                if ($anchor === '') {
                    continue;
                }
                if (isset($seen[$anchor])) {
                    $problems[$prefix . BlockLists::uidOf($block, $index) . '.' . $class::anchorField()] ??= new Message('validation.blocks.anchor_taken', ['anchor' => $anchor]);
                } else {
                    $seen[$anchor] = true;
                }
            }
        }
        foreach ($blocks as $index => $block) {
            $definition = $this->blocks->get(is_string($block['_block'] ?? null) ? $block['_block'] : '');
            foreach ($definition === null ? [] : $definition->fields as $name => $field) {
                if (!BlockLists::holds($field)) {
                    continue;
                }
                foreach (BlockLists::of($field, $block[$name] ?? null, $this->sets) as $path => $children) {
                    $problems += $this->inList($children, $locales, $prefix . BlockLists::uidOf($block, $index) . '.' . $name . '.' . ($path === '' ? '' : $path . '.'));
                }
            }
        }

        return $problems;
    }

    /** Whether any registered block is a MenuSection: without one, a write reads no list. */
    private function hasSections(): bool
    {
        if ($this->hasSections === null) {
            $this->hasSections = false;
            foreach ($this->blocks->all() as $definition) {
                if (is_subclass_of($definition->class, MenuSection::class)) {
                    $this->hasSections = true;
                    break;
                }
            }
        }

        return $this->hasSections;
    }
}
