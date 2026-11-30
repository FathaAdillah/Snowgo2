<?php

namespace App\Support\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PreventApiCaching
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->is('api/v1', 'api/v1/*', 'sanctum/csrf-cookie')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
