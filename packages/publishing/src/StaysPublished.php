<?php

declare(strict_types=1);

namespace Preflow\Publishing;

use Preflow\Validation\Message;

/**
 * Records that must stay on the site: an admin's settings (nothing to take offline there), the page
 * a type serves as its home (without it the site has no start page). The Publisher asks before it
 * unpublishes (Publisher::unpublishRefusal(), Publisher::unpublish()), so the refusal holds on
 * every path: an admin, an API, app code.
 *
 * The default (NoStaysPublished) keeps nothing; Folio binds its own (its singletons and the home
 * record of a type's frontend route).
 *
 * @since 0.102.0
 */
interface StaysPublished
{
    /** Why the record must stay published, for the person who asked; null: it may be unpublished. */
    public function why(string $type, string $id): ?Message;
}
