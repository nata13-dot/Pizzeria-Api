<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Uso: ->middleware('permission:orders.cancel') o 'permission:a,b' (basta uno). */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        if (! $user || ! collect($permissions)->contains(fn (string $p): bool => $user->hasPermission($p))) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
