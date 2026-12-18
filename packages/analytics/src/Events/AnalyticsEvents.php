<?php

declare(strict_types=1);

namespace Preflow\Analytics\Events;

use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\RenderFrame;

/**
 * Records an event from the app's own code, for the request being answered:
 *
 *     $events->record('signup', ['plan' => 'pro']);
 *
 * Inject it anywhere (a controller, a component, a form handler). It is always bound, so code
 * that records works the same whether analytics is on or off; off, record() does nothing.
 *
 * An event belongs to the request it was recorded in: the same visitor (the day's hash) and,
 * when that request is a counted page view, that page view. It is held in memory until the
 * response is out, then stored with the request's own class (Counting\Recorder), on any method
 * and any answer, so a form post counts. Unlike page views, events are recorded on non-public
 * paths and under the API prefixes: forms usually post to the component endpoint (/--component),
 * and a members area or an API handler records what happened there too. Nothing is stored on a
 * path of exclude_paths or the page script's own prefix, or for staff the counting leaves out
 * (Counting\LeftOut: analytics.view, or anyone signed in with exclude_signed_in).
 *
 * Only a request from outside counts: record() outside every request (a command), in a render the
 * app makes of itself (a page cache rebuild, a preview, GEO) or in a nested render drops the
 * event. The held events belong to the request's frame: AnalyticsObserver takes them at the end
 * of every request, and events still held from a request that never reached it (one that
 * failed past its error page) are never handed to the next one.
 *
 * An event EventRules refuses is dropped; the first one in a process logs one warning with the
 * reason (never the name or a value), and it never throws into the response. Never put personal
 * data (an email, a name, an id) in a property: events are counted, not traced back to anyone.
 *
 * @since 0.107.0
 */
final class AnalyticsEvents
{
    /** The most events one request holds; the rest are dropped (with the one warning). */
    public const int MAX_PER_REQUEST = 50;

    /** @var list<array{name: string, properties: array<string, string>}> */
    private array $pending = [];

    /** @var \WeakReference<RenderFrame>|null the frame of the request the held events belong to */
    private ?\WeakReference $frame = null;

    private bool $warned = false;

    /** @param \Closure(string): void|null $warn logs a warning; null while analytics is off */
    public function __construct(
        private readonly bool $enabled,
        private readonly ?\Closure $warn = null,
    ) {
    }

    /**
     * The parameters take any value on purpose: under the caller's strict_types a native string or
     * array type would throw a TypeError into the response for a wrong one (null, a number, a
     * string for the properties). EventRules refuses those like any other invalid event, so the
     * call is dropped with the one warning.
     *
     * @param mixed $name a string: 1 to 64 of a-z, 0-9, _ . -
     * @param mixed $properties an array of property name => string value (EventRules)
     */
    public function record(mixed $name, mixed $properties = []): void
    {
        if (!$this->enabled) {
            return;
        }
        $frame = self::requestFrame();
        if ($frame === null) {
            return;
        }
        $reason = EventRules::check($name, $properties);
        // check() refuses a wrong type already; the type tests only tell static analysis so.
        if ($reason !== null || !is_string($name) || !is_array($properties)) {
            $this->warnOnce('Analytics dropped an event: ' . ($reason ?? 'the name or the properties have the wrong type') . '.');

            return;
        }
        if ($this->frame?->get() !== $frame) {
            $this->pending = [];
            $this->frame = \WeakReference::create($frame);
        }
        if (count($this->pending) >= self::MAX_PER_REQUEST) {
            $this->warnOnce('Analytics dropped an event: at most ' . self::MAX_PER_REQUEST . ' events per request.');

            return;
        }
        $this->pending[] = ['name' => $name, 'properties' => $properties];
    }

    /**
     * The events the current request recorded, forgotten here, so none can reach the next
     * request. AnalyticsObserver calls it at the end of every request.
     *
     * @internal
     * @return list<array{name: string, properties: array<string, string>}>
     */
    public function take(): array
    {
        $frame = self::requestFrame();
        $pending = $frame !== null && $this->frame?->get() === $frame ? $this->pending : [];
        $this->pending = [];
        $this->frame = null;

        return $pending;
    }

    /** The frame of the request from outside being answered (the observers see only those), else null. */
    private static function requestFrame(): ?RenderFrame
    {
        $context = Contexts::peek();
        if ($context === null || $context->request === null || Contexts::depth() !== 1 || $context->purpose->isInternal()) {
            return null;
        }

        return Contexts::frame();
    }

    private function warnOnce(string $message): void
    {
        if ($this->warned || $this->warn === null) {
            return;
        }
        $this->warned = true;
        ($this->warn)($message . ' Further invalid events are dropped without a warning.');
    }
}
