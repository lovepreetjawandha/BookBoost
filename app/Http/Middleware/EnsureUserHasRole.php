<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces that the authenticated user holds one of the required roles.
 */
class EnsureUserHasRole
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::errorResponse('Unauthenticated.', 401);
        }

        if ($roles !== [] && ! in_array($user->role, $roles, true)) {
            return ApiResponse::errorResponse('Forbidden.', 403);
        }

        return $next($request);
    }
}
