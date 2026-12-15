<?php

declare(strict_types=1);

namespace Preflow\Analytics\Http;

use Preflow\Analytics\AnalyticsReader;
use Preflow\Auth\Access\Access;
use Preflow\Core\Exceptions\ForbiddenHttpException;
use Preflow\Core\Exceptions\HttpException;
use Preflow\Core\Exceptions\UnauthorizedHttpException;
use Preflow\Core\Http\Json;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Answers the analytics routes (AnalyticsRoutes) with Json::data() of what AnalyticsReader
 * answers. The query takes from and to (Y-m-d; by default the last 30 days ending today), and
 * pages also class, family, limit and offset, entry-pages and exit-pages limit and offset,
 * devices dimension (device, browser or os) and limit, bots and not-found also limit; suspected answers the period only. The lists carry
 * the period in meta; pages and not-found also say that visitors are counted per day.
 *
 * Who asks must hold analytics.view: nobody signed in gets 401, someone signed in without it 403.
 * A bad query gets 422 with the reason. API requests pass the site's token auth first when it
 * has one; this only asks Access.
 *
 * @since 0.98.0
 */
final class AnalyticsController
{
    public function __construct(
        private readonly AnalyticsReader $reader,
        private readonly Access $access,
    ) {
    }

    public function summary(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to): array => [$this->reader->summary($from, $to), []]);
    }

    /** summary with both periods' days, from one read (AnalyticsReader::overview()). @since 0.99.3 */
    public function overview(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to): array => [$this->reader->overview($from, $to), []]);
    }

    public function timeline(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to): array => [$this->reader->timeline($from, $to), self::period($from, $to)]);
    }

    public function pages(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to, array $query): array => [
            $this->reader->topPages(
                $from,
                $to,
                self::string($query, 'class') ?? 'visitor',
                self::string($query, 'family'),
                self::int($query, 'limit') ?? 10,
                self::int($query, 'offset') ?? 0,
            ),
            self::period($from, $to) + self::perDay(),
        ]);
    }

    /** @since 0.99.0 */
    public function entryPages(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to, array $query): array => [
            $this->reader->entryPages($from, $to, self::int($query, 'limit') ?? 10, self::int($query, 'offset') ?? 0),
            self::period($from, $to),
        ]);
    }

    /** @since 0.99.0 */
    public function exitPages(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to, array $query): array => [
            $this->reader->exitPages($from, $to, self::int($query, 'limit') ?? 10, self::int($query, 'offset') ?? 0),
            self::period($from, $to),
        ]);
    }

    /** @since 0.99.0 */
    public function devices(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to, array $query): array => [
            $this->reader->devices($from, $to, self::string($query, 'dimension') ?? 'device', self::int($query, 'limit') ?? 10),
            self::period($from, $to) + self::perDay(),
        ]);
    }

    public function ai(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to): array => [$this->reader->aiAgents($from, $to), self::period($from, $to)]);
    }

    public function bots(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to, array $query): array => [
            $this->reader->bots($from, $to, self::int($query, 'limit') ?? 20),
            self::period($from, $to),
        ]);
    }

    public function notFound(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to, array $query): array => [
            $this->reader->notFound($from, $to, self::int($query, 'limit') ?? 20),
            self::period($from, $to) + self::perDay(),
        ]);
    }

    /** Why suspected page views were suspected, per signal group (AnalyticsReader::suspectedReasons()). @since 0.106.0 */
    public function suspected(ServerRequestInterface $request): ResponseInterface
    {
        return $this->answer($request, fn (string $from, string $to): array => [$this->reader->suspectedReasons($from, $to), self::period($from, $to)]);
    }

    /**
     * Checks who asks, reads the range and answers $read's data and meta.
     *
     * @param \Closure(string, string, array<mixed>): array{0: mixed, 1: array<string, mixed>} $read
     */
    private function answer(ServerRequestInterface $request, \Closure $read): ResponseInterface
    {
        if ($this->access->user() === null) {
            throw new UnauthorizedHttpException();
        }
        if (!$this->access->can('analytics.view')) {
            throw new ForbiddenHttpException('Reading the analytics needs the permission analytics.view.');
        }
        $query = $request->getQueryParams();
        try {
            [$from, $to] = $this->reader->range(self::string($query, 'from'), self::string($query, 'to'));
            [$data, $meta] = $read($from, $to, $query);
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }

        return Json::data($data, $meta);
    }

    /** @return array{period: array{from: string, to: string}} */
    private static function period(string $from, string $to): array
    {
        return ['period' => ['from' => $from, 'to' => $to]];
    }

    /** @return array{visitors_counted_per_day: true, note: string} */
    private static function perDay(): array
    {
        return ['visitors_counted_per_day' => true, 'note' => AnalyticsReader::NOTE];
    }

    /** @param array<mixed> $query */
    private static function string(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException(in_array($name, ['from', 'to'], true) ? sprintf('"%s" must be a date (Y-m-d).', $name) : sprintf('%s must be a single value.', $name));
        }

        return $value;
    }

    /** @param array<mixed> $query */
    private static function int(array $query, string $name): ?int
    {
        $value = self::string($query, $name);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^-?\d{1,9}$/', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s must be a whole number.', $name));
        }

        return (int) $value;
    }
}
