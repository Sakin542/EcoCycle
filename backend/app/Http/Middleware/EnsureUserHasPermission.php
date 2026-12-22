<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware: `permission:users.view,users.manage` passes only if the
 * user has ALL listed permissions. Super Admins always pass.
 */
class EnsureUserHasPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        foreach ($permissions as $permission) {
            if (! $user->hasPermission($permission)) {
                throw new AuthorizationException;
            }
        }

        return $next($request);
    }
}
