<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Data\Locales;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Validation\ValidationRule;

/**
 * Rules a package adds for the fields of blocks. The block value checks hold this object and ask
 * every source on each check (after their extraRules()), so a source added at any time, in a
 * provider's register() or boot(), applies, and adding one builds nothing: without Folio a request
 * that writes nothing builds neither the block registry nor the checks (Folio builds the checks
 * at boot for its own field rules). A source gets a block's field, its block and the locales the
 * block values are checked in (the record type's, TypeDefinition::$locales: a rule judges in their
 * default language) and gives the field's rules ([] for any other field); it is asked on every
 * check, so it may resolve its services then.
 *
 * BlocksServiceProvider binds one instance in register(), or keeps one a provider listed before
 * it bound; a provider adds its source in register() or boot() (preflow/block-library: the card's
 * rule).
 *
 * @since 0.96.0
 */
final class BlockRuleSources
{
    /** @var list<\Closure(TypeFieldDefinition, BlockDefinition, Locales): list<string|ValidationRule>> */
    private array $sources = [];

    /** @param \Closure(TypeFieldDefinition $field, BlockDefinition $block, Locales $locales): list<string|ValidationRule> $source */
    public function add(\Closure $source): void
    {
        $this->sources[] = $source;
    }

    /** @return list<\Closure(TypeFieldDefinition, BlockDefinition, Locales): list<string|ValidationRule>> */
    public function all(): array
    {
        return $this->sources;
    }
}
