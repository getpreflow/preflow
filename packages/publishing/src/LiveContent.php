<?php

declare(strict_types=1);

namespace Preflow\Publishing;

use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\ReadMode;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\QueryBuilder;
use Preflow\Data\TypeDefinition;

/**
 * Reads records for rendering (Folio's relations, matrix placements, folio_url and
 * singletons; PublishedModels). Since 0.81 it reads what the current render context's read
 * mode says (Contexts::current()->reads): published snapshots of publishing types for public
 * renders, so drafts never reach the site; working copies where a render asks for them (an
 * admin route, its live preview, a share preview: RenderContext::workingCopies()). The mode
 * belongs to the render's frame, so it ends with that render and never reaches another one.
 * A read as of a date (RenderContext::asOf()) throws UnsupportedReadMode.
 *
 * Outside every render (a script, a unit test; ruling R1) it reads published snapshots.
 *
 * findWorkingCopy() is the one read that ignores the render: the record as editors write it, for
 * a check that judges a write (every write edits the working copy, so every write path reads the
 * same).
 */
final class LiveContent
{
    public function __construct(
        private readonly DataManager $dm,
        private readonly PublishingTypes $types,
    ) {}

    /** Whether reads of publishing types see working copies now (the current render's read mode). */
    public function showsWorkingCopies(): bool
    {
        return $this->mode()?->readsWorkingCopies() ?? false;
    }

    /**
     * The data manager these reads go through: for memos that replay their reads on a hit
     * (DataManager::captureReads()).
     */
    public function data(): DataManager
    {
        return $this->dm;
    }

    /**
     * The record of $type $id the current render reads (its snapshot or its working copy). In a
     * preview with a stand-in for them (RenderContext::standingIn(), since 0.103.0) it is the
     * stand-in, in published reads as in working-copy reads (DataManager::standIn()).
     */
    public function find(string $type, string $id): ?DynamicRecord
    {
        if ($this->readsWorkingCopies($type)) {
            return $this->dm->findType($type, $id);
        }

        return $this->dm->standIn($type, $id) ?? $this->dm->findIn(ShadowTypes::published($this->definition($type)), $id);
    }

    /**
     * The record as editors write it, whatever the current render reads: the working copy of a
     * publishing type (also while it is unpublished), the record of any other type. For a check
     * that judges a write (Folio's RecordAddresses::asWritten(), the card rule), so Folio's form,
     * REST, a script, a seed and an import agree; never for what a page shows.
     *
     * A preview's stand-in (RenderContext::standingIn()) is not what was written, so it is never
     * read here (since 0.103.0).
     *
     * @since 0.96.0
     */
    public function findWorkingCopy(string $type, string $id): ?DynamicRecord
    {
        return $this->dm->findIn($this->definition($type), $id);
    }

    /** A query over the same records find() reads (snapshots or working copies). */
    public function query(string $type): QueryBuilder
    {
        return $this->readsWorkingCopies($type)
            ? $this->dm->queryType($type)
            : $this->dm->queryIn(ShadowTypes::published($this->definition($type)));
    }

    public function definition(string $type): TypeDefinition
    {
        $registry = $this->dm->getTypeRegistry() ?? throw new \LogicException('Publishing needs a TypeRegistry.');

        return $registry->get($type);
    }

    /**
     * Whether reads of $type see its working copies: where the render's read mode says so (an
     * admin route, a preview), and always for a type that has no published copies
     * (PublishingTypes says it does not publish).
     *
     * @throws UnsupportedReadMode in a render as of a date (RenderContext::asOf())
     */
    public function readsWorkingCopies(string $type): bool
    {
        $mode = $this->mode();
        if ($mode?->at !== null) {
            throw UnsupportedReadMode::asOf();
        }

        return ($mode?->readsWorkingCopies() ?? false) || !$this->types->publishes($type);
    }

    /** The current render's read mode; null outside every render (ruling R1). */
    private function mode(): ?ReadMode
    {
        return Contexts::peek()?->reads;
    }
}
