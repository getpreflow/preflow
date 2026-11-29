<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Fixtures\ModelSchema;

use Preflow\Data\Attributes\Entity;
use Preflow\Data\Attributes\Field;
use Preflow\Data\Attributes\Id;
use Preflow\Data\Model;

/** A class-backed type whose structured values are searched (#[Entity(searchValues: true)]). */
#[Entity(table: 'searched_jobs', type: 'searched_job', searchValues: true)]
final class SearchedJob extends Model
{
    #[Id] public string $uuid = '';
    #[Field] public string $title = '';
}
