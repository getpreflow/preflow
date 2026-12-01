<?php

declare(strict_types=1);

namespace Preflow\Core\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sees the final response of each request the app receives from outside: the one the client
 * gets, whoever answered it (a route, a middleware such as the page cache, GEO or llms.txt, or the
 * error page of a 404). Internal renders (a page cache rebuild, the SEO audit, GEO's export, a
 * preview, a check) and requests the app asks for in-process are not observed.
 *
 * An observer only looks: it cannot change the response. One that throws is logged as a warning
 * and the response goes out as it was. Do slow work later (Application::afterResponse()).
 *
 * @since 0.98.0
 */
interface ResponseObserver
{
    public function observe(ServerRequestInterface $request, ResponseInterface $response): void;
}
