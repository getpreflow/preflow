<?php

declare(strict_types=1);

namespace Preflow\Blocks\Menu;

/**
 * A block that is a section of a one-page site, with an entry in its menu: the block class says
 * which of its stored fields hold the section's title, its anchor (the "#kontakt" of the link) and
 * its menu label. Static, so stored blocks are read without building or rendering them.
 *
 * BlockMenu lists the sections of a blocks field whose menu label is not blank; Anchors gives a
 * section's anchor (the stored one, else its title's slug); Rules\UniqueAnchors refuses two
 * sections of one list with the same anchor on every write.
 *
 * @since 0.100.0
 */
interface MenuSection
{
    /** The name of the field holding the section's title (its anchor when none is stored). */
    public static function titleField(): string;

    /** The name of the field holding the section's anchor; blank: the title's slug. */
    public static function anchorField(): string;

    /** The name of the field holding the section's menu label; blank: no menu entry. */
    public static function menuLabelField(): string;
}
