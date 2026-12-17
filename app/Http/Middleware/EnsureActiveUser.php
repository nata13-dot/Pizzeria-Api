<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessRuleException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloquea a usuarios desactivados aunque conserven un token, y a quien debe
 * cambiar su contraseña antes de usar el sistema.
 */
class EnsureActiveUser
{
    private const ALLOWED_BEFORE_PASSWORD_CHANGE = ['api/v2/me', 'api/v2/me/password', 'api/v2/auth/logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->active) {
            $user->currentAccessToken()?->delete();
            throw new BusinessRuleException('Tu usuario está desactivado. Pide ayuda a un administrador.', 'user_inactive', 401);
        }
        if ($user && $user->must_change_password && ! in_array($request->path(), self::ALLOWED_BEFORE_PASSWORD_CHANGE, true)) {
            throw new BusinessRuleException('Antes de continuar, cambia tu contraseña.', 'password_change_required', 403);
        }

        return $next($request);
    }
}
