<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Data\TypeFamily;
use Preflow\Data\TypeFieldDefinition;

final readonly class BlockDefinition
{
    /**
     * @param class-string                       $class
     * @param array<string, TypeFieldDefinition> $fields
     * @param TypeFamily|null                    $family #[Block(family: …)]; null: none (@since 0.75)
     * @param bool                               $nested #[Block(nested: true)]: offered only inside a block that lists it (@since 0.95)
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $group,
        public ?string $icon,
        public ?string $description,
        public string $class,
        public bool $isComponent,
        public array $fields,
        public ?TypeFamily $family = null,
        public bool $nested = false,
    ) {}
}
