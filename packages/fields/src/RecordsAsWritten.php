<?php

declare(strict_types=1);

namespace Preflow\Fields;

/**
 * Optional for a RecordAddresses (next to RecordTitles and AssetAddresses): the same answers read
 * from the records as editors write them (a publishing type's working copies), whatever the current
 * render reads. For a check that judges a write by a linked record (preflow/block-library's card
 * rule), so every write path (Folio's form, REST, RecordInput in a script, a seed, an import) gets
 * one verdict for one value. The page keeps asking the RecordAddresses itself, as it reads.
 *
 * Folio's RecordAddresses implements it. Without it a write check asks the RecordAddresses as it is.
 *
 * @since 0.96.0
 */
interface RecordsAsWritten
{
    /**
     * A RecordAddresses (with RecordTitles, when this one has them) that reads the records as
     * written: a record that has an address and a title in its working copy has them there, also
     * while it is unpublished.
     */
    public function asWritten(): RecordAddresses;
}
