<?php

declare(strict_types=1);

namespace Preflow\Publishing;

use Preflow\Validation\Message;

/**
 * The StaysPublished without an admin of its own: every record may be unpublished.
 *
 * @since 0.102.0
 */
final class NoStaysPublished implements StaysPublished
{
    public function why(string $type, string $id): ?Message
    {
        return null;
    }
}
