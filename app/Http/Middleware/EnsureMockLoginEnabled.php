<?php

namespace App\Http\Middleware;

use App\Constants\HttpStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hides the mock login endpoints (404) unless config/mock_login.php turns
 * them on. `mock_login` needs either switch; `mock_login:staff` needs the
 * staff switch, because the student switch is meant for the public student
 * site and must not let anyone sign in as staff.
 *
 * Checked per request rather than by registering the routes conditionally,
 * so a cached route list still follows the current configuration.
 */
class EnsureMockLoginEnabled
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $enabled = $scope === 'staff'
            ? config('mock_login.enabled')
            : config('mock_login.enabled') || config('mock_login.student_enabled');

        abort_unless($enabled, HttpStatus::NOT_FOUND['code']);

        return $next($request);
    }
}
