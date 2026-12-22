<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware. Commas mean ALL, pipes mean ANY:
 *   permission:users.view,users.manage        needs both
 *   permission:pickups.create|pickups.manage  needs either
 * Super Admins always pass.
 */
class EnsureUserHasPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        foreach ($permissions as $anyOf) {
            $options = explode('|', $anyOf);

            if (! collect($options)->contains(fn (string $p) => $user->hasPermission($p))) {
                throw new AuthorizationException;
            }
        }

        return $next($request);
    }
}
