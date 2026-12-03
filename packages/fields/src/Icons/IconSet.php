<?php

declare(strict_types=1);

namespace Preflow\Fields\Icons;

/**
 * A set of icons an "icon" field picks from: names and the inline SVG of each. FolderIconSet reads
 * a folder of SVG files; a site may write its own class (named in config/icons.php instead of a
 * folder). svg() is put into the page as it is, so a class of your own returns SVG it trusts, marked
 * decorative (aria-hidden="true" focusable="false"), as FolderIconSet does.
 *
 * @since 0.100.0
 */
interface IconSet
{
    /**
     * The icon names, sorted as an editor should see them.
     *
     * @return list<string>
     */
    public function names(): array;

    /** The icon's inline SVG; '' for a name the set lacks. */
    public function svg(string $name): string;
}
