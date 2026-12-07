<?php

declare(strict_types=1);

namespace Preflow\Fields\Icons;

/**
 * An icon set that can tell an icon's label in a language ("Herz" for `heart` in German). Optional:
 * a set that does not implement it has names only, and the editor shows the names. FolderIconSet
 * reads the labels from `labels.json` in its folder.
 *
 * @since 0.103.0
 */
interface LabelsIcons
{
    /**
     * The icon's label in the language (`de`, `de-CH`); null when the set has none for it. A set
     * may fall back from a region to its language (`de-CH` to `de`), as FolderIconSet does.
     */
    public function label(string $name, string $locale): ?string;
}
