<?php

declare(strict_types=1);

namespace Preflow\Folio\Content;

use Preflow\Data\DynamicRecord;
use Preflow\Data\RecordTitle;
use Preflow\Data\TypeRegistry;
use Preflow\Fields\AssetAddresses;
use Preflow\Fields\RecordAddresses;
use Preflow\Fields\RecordTitles;
use Preflow\Fields\RecordsAsWritten;
use Preflow\Media\MediaLibrary;
use Preflow\Publishing\LiveContent;

/**
 * preflow/fields' RecordAddresses on a Folio site (0.91): a record's address is its public URL in
 * the locale (FrontendResolver::urlFor()), read through LiveContent, so a visitor's page finds only
 * published records (an unpublished or deleted one has no address, its link no href) and a preview
 * finds the working copy. A record's title (RecordTitles, since 0.95) is read the same way:
 * RecordTitle::of() of the published copy on the site, of the working copy in a preview, none for
 * an unpublished or deleted record, a type without a title field or a record without title text in
 * the locale (never its id). A file's address is the media library's URL of the asset.
 *
 * asWritten() (RecordsAsWritten, 0.96) gives the same answers from the working copies, whatever the
 * render reads (LiveContent::findWorkingCopy()): what the card rule judges a write by, so Folio's
 * form, REST, a script, a seed and an import agree.
 *
 * FolioServiceProvider binds it unless the site bound its own RecordAddresses.
 */
final class FolioLinkAddresses implements RecordAddresses, RecordTitles, AssetAddresses, \Preflow\Fields\AssetImages, RecordsAsWritten
{
    /**
     * @param (\Closure(): ?MediaLibrary)|null $media the media library, when it has storage
     * @param bool $asWritten since 0.96: read the working copies, whatever the render reads (asWritten())
     */
    public function __construct(
        private readonly FrontendResolver $frontend,
        private readonly LiveContent $live,
        private readonly TypeRegistry $types,
        private readonly ?\Closure $media = null,
        private readonly bool $asWritten = false,
    ) {}

    public function asWritten(): RecordAddresses
    {
        return $this->asWritten ? $this : new self($this->frontend, $this->live, $this->types, $this->media, true);
    }

    public function addressOf(string $type, string $id, string $locale): ?string
    {
        if (!$this->types->has($type) || $this->frontend->routeFor($type) === null) {
            return null;
        }
        $record = $this->find($type, $id);

        return $record !== null ? $this->frontend->urlFor($record, $locale) : null;
    }

    public function titleOf(string $type, string $id, string $locale): ?string
    {
        if (!$this->types->has($type)) {
            return null;
        }
        $record = $this->find($type, $id);
        $field = $record !== null ? RecordTitle::field($record->getType()) : null;
        if ($record === null || $field === null) {
            return null;
        }
        // No title text in the locale (RecordTitle::of() would name the record by its id): none.
        $value = $record->localized($locale)->get($field);
        if (!(is_string($value) && trim($value) !== '') && !is_int($value) && !is_float($value)) {
            return null;
        }

        return RecordTitle::of($record, $locale);
    }

    /** The record as the render reads it, or as written (asWritten()). */
    private function find(string $type, string $id): ?DynamicRecord
    {
        return $this->asWritten ? $this->live->findWorkingCopy($type, $id) : $this->live->find($type, $id);
    }

    public function assetAddressOf(string $id): ?string
    {
        $library = $this->media !== null ? ($this->media)() : null;
        $asset = $library?->find($id);

        return $asset !== null ? $library->url($asset) : null;
    }

    /** An embed's poster check: an image of the library; null without library storage (shape only then). */
    public function isImage(string $id): ?bool
    {
        $library = $this->media !== null ? ($this->media)() : null;
        if ($library === null) {
            return null;
        }
        $asset = $library->find($id);

        return $asset !== null && $asset->kind() === 'image';
    }
}
