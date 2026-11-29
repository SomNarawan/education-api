<?php

namespace App\Http\Middleware;

use App\Constants\HttpStatus;
use App\Helpers\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the request through when the role the user is acting as is one of the
 * given roles, e.g. `role:admin` or `role:admin,student`.
 *
 * Checks current_role, not every role the user holds: someone with both admin
 * and teacher who switched to teacher in the web app gets teacher access only.
 * AuthenticateJwt resolves current_role (X-Current-Role header or the token)
 * and guarantees it is one of the user's roles.
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $claims = $request->attributes->get('jwt_claims', []);
        $currentRole = $claims['current_role'] ?? null;

        if (! is_string($currentRole) || ! in_array($currentRole, $allowedRoles, true)) {
            return ApiResponse::error(
                $allowedRoles === ['admin']
                    ? __('errors.auth.admin_only')
                    : __('errors.auth.role_forbidden'),
                HttpStatus::FORBIDDEN['code']
            );
        }

        return $next($request);
    }
}
