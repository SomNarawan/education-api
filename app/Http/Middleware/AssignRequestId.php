<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives each API request a short id, written to every log line of the request
 * and returned in the X-Request-Id header and in 5xx error bodies, so a user
 * can quote it and a developer can find the matching log entry.
 */
class AssignRequestId
{
    public const ATTRIBUTE = 'request_id';

    public const HEADER = 'X-Request-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = Str::lower(Str::random(12));

        $request->attributes->set(self::ATTRIBUTE, $requestId);
        Log::shareContext([self::ATTRIBUTE => $requestId]);

        $response = $next($request);
        $response->headers->set(self::HEADER, $requestId);

        return $response;
    }
}
