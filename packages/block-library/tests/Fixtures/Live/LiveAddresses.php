<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests\Fixtures\Live;

use Preflow\Data\RecordTitle;
use Preflow\Fields\RecordAddresses;
use Preflow\Fields\RecordTitles;
use Preflow\Publishing\LiveContent;

/**
 * A site's own RecordAddresses without Folio, with RecordTitles: a post lives at /posts/<id>, read
 * through publishing's LiveContent, so a visitor's page finds only published posts and a preview
 * finds the working copies.
 */
final class LiveAddresses implements RecordAddresses, RecordTitles
{
    public function __construct(private readonly LiveContent $live) {}

    public function addressOf(string $type, string $id, string $locale): ?string
    {
        return $this->live->find($type, $id) !== null ? '/posts/' . $id : null;
    }

    public function titleOf(string $type, string $id, string $locale): ?string
    {
        $record = $this->live->find($type, $id);

        return $record !== null ? RecordTitle::of($record, $locale) : null;
    }
}
