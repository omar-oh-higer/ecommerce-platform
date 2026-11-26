<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requirement 5: says which app replica answered, e.g. "X-Served-By: core-api-2".
 *
 * The 3 replicas run the same code; the only difference is the container's host name
 * (set in docker-compose.yml). nginx also writes this header into its access log, so the
 * distribution can be seen both in the responses and in `docker compose logs nginx`.
 */
class AddServedByHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Served-By', gethostname() ?: 'unknown');

        return $response;
    }
}
