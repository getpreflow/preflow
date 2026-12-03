<?php

declare(strict_types=1);

namespace Preflow\Publishing;

use Preflow\Validation\Message;

/**
 * A StaysPublished that answers for a whole list at once: an admin's list offers "Unpublish" per
 * row, and asking why() for each row would cost a lookup per row. Optional: implement it beside
 * StaysPublished; Publisher::unpublishRefusals() uses it when it is there.
 *
 * @since 0.102.0
 */
interface StaysPublishedInBulk
{
    /**
     * @param list<string> $ids
     * @return array<string, Message> the records among $ids that stay published, by id, with the reason
     */
    public function whyAll(string $type, array $ids): array;
}
