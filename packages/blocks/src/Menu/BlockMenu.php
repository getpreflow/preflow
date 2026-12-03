<?php

declare(strict_types=1);

namespace Preflow\Blocks\Menu;

use Preflow\Blocks\BlockLists;
use Preflow\Blocks\BlockLocale;
use Preflow\Blocks\BlockRegistry;
use Preflow\Core\Context\Contexts;

/**
 * A one-page site's menu, read from the stored blocks of a blocks field: one MenuEntry for each
 * top-level block whose class is a MenuSection and whose menu label is not blank, in the order of
 * the list. Nested blocks, other blocks and blocks no class declares are left out, and so (since
 * 0.101) is a section its editor hid ("_hidden": true, BlockLists::isHidden()): it is not on the page.
 *
 * Values are read in a locale as blocks() reads them (BlockRegistry::localizedBlock()): the one
 * given, else the BlockLocale's for the current render (outside every render a caller gives one). The
 * template function blocks_menu(items) gives the entries as {anchor, label, uid} (items a list or
 * its JSON text, as blocks() takes them); an API
 * controller asks this service for the same list.
 *
 * @since 0.100.0
 */
final class BlockMenu
{
    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly BlockLocale $locale,
    ) {}

    /**
     * @param array<mixed> $blocks a blocks field's list (entries that are no arrays are no blocks)
     * @param string|null $locale null: the locale blocks() renders in now
     * @return list<MenuEntry>
     * @throws \Preflow\Core\Context\NoRenderContext without a locale, outside every render
     */
    public function entries(array $blocks, ?string $locale = null): array
    {
        $locales = $this->locale->locales();
        $locale ??= $this->locale->localeOf(Contexts::current());

        $entries = [];
        foreach (array_values(array_filter($blocks, 'is_array')) as $index => $block) {
            $class = $this->blocks->get(is_string($block['_block'] ?? null) ? $block['_block'] : '')?->class;
            if ($class === null || !is_subclass_of($class, MenuSection::class) || BlockLists::isHidden($block)) {
                continue;
            }
            $read = $this->blocks->localizedBlock($block, $locales, $locale);
            $label = $read[$class::menuLabelField()] ?? null;
            $label = is_string($label) ? trim($label) : '';
            if ($label === '') {
                continue;
            }
            $entries[] = new MenuEntry(Anchors::effective($read, $class, $locale), $label, BlockLists::uidOf($block, $index));
        }

        return $entries;
    }
}
