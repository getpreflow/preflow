<?php

declare(strict_types=1);

namespace Preflow\Fields;

/**
 * Optional for a RecordAddresses (next to AssetAddresses): the title of a record a link points at,
 * as the current render reads the record, for a block that shows a linked record's title when its
 * editor gave none (preflow/block-library's cards). Folio's RecordAddresses implements it through
 * publishing's LiveContent and RecordTitle::of(), so a visitor's page gets the published title and
 * a preview the working copy's. Without it a linked record's title is not known: a card then needs
 * a title of its own.
 *
 * @since 0.95.0
 */
interface RecordTitles
{
    /**
     * The record's title in $locale (Preflow\Data\RecordTitle::of()); null when the record is not
     * there for this render (deleted, unpublished on the site, of an unknown type) or has no title
     * text: its type has no title field (RecordTitle::field()), or the field is empty in $locale.
     * Never the record's id, which RecordTitle::of() falls back to: a caller shows no title then.
     */
    public function titleOf(string $type, string $id, string $locale): ?string;
}
