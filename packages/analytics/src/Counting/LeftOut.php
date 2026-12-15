<?php

declare(strict_types=1);

namespace Preflow\Analytics\Counting;

use Preflow\Analytics\AnalyticsConfig;
use Preflow\Auth\Access\Access;
use Preflow\Auth\AuthManager;

/**
 * Who is never counted: someone signed in who holds analytics.view (in any guard they are signed
 * in with), or anyone signed in when exclude_signed_in is on. Without preflow/auth nobody is
 * signed in, so nobody is left out. It reads the current render's viewer and never starts a
 * session. The Recorder asks it after the response, the page script while the page renders.
 *
 * @since 0.106.0
 */
final readonly class LeftOut
{
    public function __construct(
        private AnalyticsConfig $config,
        private ?AuthManager $auth = null,
        private ?Access $access = null,
    ) {
    }

    /** Whether the current viewer is left out. */
    public function current(): bool
    {
        if ($this->auth === null || $this->auth->users() === []) {
            return false;
        }

        return $this->config->excludeSignedIn || ($this->access?->canAny('analytics.view') ?? false);
    }
}
