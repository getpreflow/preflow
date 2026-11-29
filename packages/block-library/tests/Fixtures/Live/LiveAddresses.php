<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests\Fixtures\Live;

use Preflow\Data\DynamicRecord;
use Preflow\Data\RecordTitle;
use Preflow\Fields\RecordAddresses;
use Preflow\Fields\RecordTitles;
use Preflow\Fields\RecordsAsWritten;
use Preflow\Publishing\LiveContent;

/**
 * A site's own RecordAddresses without Folio, with RecordTitles: a post lives at /posts/<id> in the
 * languages its title is written in (none in another; a record of any other type has no page), read through publishing's LiveContent, so a
 * visitor's page finds only published posts and a preview finds the working copies. Its title
 * falls back along the languages (RecordTitle::of()), as Folio's does. asWritten() (RecordsAsWritten)
 * gives the same answers from the working copies (LiveContent::findWorkingCopy()), as Folio's does:
 * what the card rule judges a write by.
 */
final class LiveAddresses implements RecordAddresses, RecordTitles, RecordsAsWritten
{
    public function __construct(private readonly LiveContent $live, private readonly bool $asWritten = false) {}

    public function asWritten(): RecordAddresses
    {
        return new self($this->live, true);
    }

    public function addressOf(string $type, string $id, string $locale): ?string
    {
        // Only posts have pages.
        if ($type !== 'post') {
            return null;
        }
        $title = $this->find($type, $id)?->get('title');

        return is_array($title) && trim((string) ($title[$locale] ?? '')) !== '' ? '/posts/' . $id : null;
    }

    public function titleOf(string $type, string $id, string $locale): ?string
    {
        $record = $this->find($type, $id);

        return $record !== null ? RecordTitle::of($record, $locale) : null;
    }

    private function find(string $type, string $id): ?DynamicRecord
    {
        return $this->asWritten ? $this->live->findWorkingCopy($type, $id) : $this->live->find($type, $id);
    }
}
