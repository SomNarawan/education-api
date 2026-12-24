<?php

namespace App\Http\Middleware;

use App\Helpers\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDwApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $configuredKey = config('dw_api.api_key');
        $providedKey = $request->header('X-API-KEY');

        if (! $configuredKey || ! $providedKey || ! hash_equals((string) $configuredKey, (string) $providedKey)) {
            return ApiResponse::error(
                __('errors.auth.dw_api_key_invalid'),
                Response::HTTP_UNAUTHORIZED
            );
        }

        return $next($request);
    }
}
