<?php

use App\Support\Http\ApiExceptionRenderer;
use App\Support\Http\AssignRequestId;
use App\Support\Http\PreventApiCaching;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->prepend(PreventApiCaching::class);
        $middleware->statefulApi();
        $middleware->redirectGuestsTo(fn () => null); // API guests get 401, including clients sending Accept: */*.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $e): ?bool {
            if (! app()->isProduction()) {
                return null;
            }

            // Exception messages and traces can include database bindings or provider responses.
            Log::error('Unhandled application exception.', ['exception_type' => $e::class]);

            return false;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (Throwable $e, Request $request) {
            return $request->is('api/*') ? (new ApiExceptionRenderer)($e) : null;
        });
    })->create();
