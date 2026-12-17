<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Algunas acciones necesitan a alguien con permiso (cortesía, vender sin
 * insumo). Si el usuario actual no lo tiene, un administrador puede escribir
 * su usuario y contraseña en el mismo dispositivo para autorizarla.
 */
class Approval
{
    /**
     * @param  array{username?: string, password?: string}|null  $credentials
     * @return int Id del usuario que autoriza.
     */
    public function require(User $actor, string $permission, ?array $credentials, string $actionLabel): int
    {
        if ($actor->hasPermission($permission)) {
            return $actor->id;
        }

        $username = trim((string) ($credentials['username'] ?? ''));
        $password = (string) ($credentials['password'] ?? '');
        if ($username === '' || $password === '') {
            throw new BusinessRuleException(
                "Para {$actionLabel} se necesita la autorización de un administrador.",
                'approval_required', 403, ['permission' => $permission],
            );
        }

        $key = 'approval:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new BusinessRuleException('Demasiados intentos de autorización. Espera un minuto.', 'too_many_attempts', 429);
        }

        $approver = User::query()->where('username', $username)->where('branch_id', $actor->branch_id)->where('active', true)->first();
        if (! $approver || ! Hash::check($password, $approver->password)) {
            RateLimiter::hit($key, 60);
            throw new BusinessRuleException('El usuario o la contraseña de quien autoriza no son correctos.', 'approval_invalid', 403);
        }
        if (! $approver->hasPermission($permission)) {
            throw new BusinessRuleException("{$approver->name} no tiene permiso para {$actionLabel}.", 'approval_forbidden', 403);
        }
        RateLimiter::clear($key);

        return $approver->id;
    }
}
