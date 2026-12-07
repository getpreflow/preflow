<?php

declare(strict_types=1);

namespace Preflow\Core\Context;

/**
 * The records a preview reads instead of the stored ones (RenderContext::standingIn()): for a
 * type and an id, the record to give back. Folio's site settings preview puts the settings form's
 * unsaved values here, so the home page renders as if they were saved.
 *
 * Core only carries them; it does not know what a record is. The data layer reads them where it
 * finds one record by type and id (DataManager::findType(), LiveContent::find()) and refuses a
 * stand-in that is not a record of that type. Lists and queries read the stored rows.
 *
 * Only a preview context carries stand-ins (RenderContext refuses them under any other purpose),
 * and they end with that context. Never the public default, so the page cache neither stores
 * nor serves such a render. Each set has a memo key of its own: a memo filled in a normal render
 * never answers a read with stand-ins, and the other way round. serialize() refuses them, so a
 * serialized context leaves them out (listed under omittedFacets) and no record goes into a log.
 *
 * @since 0.103.0
 */
final readonly class StandIns implements Facet
{
    /**
     * @param array<string, array<string, object>> $records type => id => record
     */
    private function __construct(
        private array $records,
        private string $token,
    ) {}

    /** One stand-in: $record for $type $id. */
    public static function of(string $type, string $id, object $record): self
    {
        return new self([$type => [$id => $record]], bin2hex(random_bytes(8)));
    }

    /** These stand-ins and $record for $type $id (replacing one for the same type and id). */
    public function and(string $type, string $id, object $record): self
    {
        $records = $this->records;
        $records[$type][$id] = $record;

        return new self($records, bin2hex(random_bytes(8)));
    }

    /** The stand-in for $type $id, or null. */
    public function for(string $type, string $id): ?object
    {
        return $this->records[$type][$id] ?? null;
    }

    public function isPublicDefault(): bool
    {
        return false;
    }

    /** 'stand-ins:{type}/{id},…#{a token of this set}', type and id URL-encoded. */
    public function memoKey(): string
    {
        $keys = [];
        foreach ($this->records as $type => $ids) {
            foreach ($ids as $id => $_) {
                $keys[] = rawurlencode((string) $type) . '/' . rawurlencode((string) $id);
            }
        }

        return 'stand-ins:' . implode(',', $keys) . '#' . $this->token;
    }

    /**
     * @return never stand-ins hold records, which are never serialized with a context
     *
     * @throws \LogicException always
     */
    public function __serialize(): array
    {
        throw new \LogicException('Stand-ins are not serialized: they hold records and end with their preview.');
    }

    /** @return array{standIns: string} the types and ids, never the records */
    public function __debugInfo(): array
    {
        return ['standIns' => $this->memoKey()];
    }
}
