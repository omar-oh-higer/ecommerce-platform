<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\AddServedByHeader;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Live channels (requirement 4). Registers POST /api/v1/broadcasting/auth: with the "api"
    // middleware group it gets the same rate limit, security headers and JSON errors as the rest
    // of the API, and auth:api means only a valid JWT gets that far.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'prefix' => 'api/v1',
        'middleware' => ['api', 'auth:api'],
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(append: [
            SecurityHeaders::class,
        ]);

        // Requirement 5: on EVERY response (also errors, 429s and the broadcasting auth route),
        // which replica answered. Global so nothing that stops a request early can skip it.
        $middleware->append(AddServedByHeader::class);

        // General rate limit for every API route (defined in AppServiceProvider).
        $middleware->throttleApi();

        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // One error format for the whole API.
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiExceptionRenderer::render($e);
            }
        });
    })->create();
