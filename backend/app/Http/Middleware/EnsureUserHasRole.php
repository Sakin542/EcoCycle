<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware: `role:admin,super_admin` passes if the user has ANY of
 * the listed roles. Prefer `permission:` for features; use roles for coarse areas.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        if (! $user->hasRole(...$roles)) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
