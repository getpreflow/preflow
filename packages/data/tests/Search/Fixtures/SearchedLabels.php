<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Search\Fixtures;

use Preflow\Data\Attributes\Entity;
use Preflow\Data\Attributes\Field;
use Preflow\Data\Attributes\Id;
use Preflow\Data\Model;

/** A class-backed type whose three label fields give the search text. */
#[Entity(table: 'searched_labels', type: 'searched_labels', searchValues: true)]
final class SearchedLabels extends Model
{
    #[Id] public string $uuid = '';
    #[Field] public string $title = '';
    /** @var array<string, mixed> */
    #[Field(type: 'label')] public array $a = [];
    /** @var array<string, mixed> */
    #[Field(type: 'label')] public array $b = [];
    /** @var array<string, mixed> */
    #[Field(type: 'label')] public array $c = [];
}
