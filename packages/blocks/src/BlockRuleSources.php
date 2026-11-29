<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Data\TypeFieldDefinition;
use Preflow\Validation\ValidationRule;

/**
 * Rules a package adds for the fields of blocks, given to the block value checks
 * (BlockValueChecks::extraRules()) when they are first built, on the first validated write, so a
 * request that writes nothing builds no registry and no checks for them. A source gets a block's
 * field and its block and gives the field's rules ([] for any other field); it is asked on every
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
    /** @var list<\Closure(TypeFieldDefinition, BlockDefinition): list<string|ValidationRule>> */
    private array $sources = [];

    /** @param \Closure(TypeFieldDefinition $field, BlockDefinition $block): list<string|ValidationRule> $source */
    public function add(\Closure $source): void
    {
        $this->sources[] = $source;
    }

    /** @return list<\Closure(TypeFieldDefinition, BlockDefinition): list<string|ValidationRule>> */
    public function all(): array
    {
        return $this->sources;
    }
}
