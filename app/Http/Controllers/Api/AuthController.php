<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $user = User::query()->where('username', mb_strtolower(trim($data['username'])))->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw new BusinessRuleException('El usuario o la contraseña no son correctos.', 'invalid_credentials', 401, [], 'password');
        }
        if (! $user->active) {
            throw new BusinessRuleException('Tu usuario está desactivado. Pide ayuda a un administrador.', 'user_inactive', 403);
        }

        $token = $user->createToken(mb_substr($data['device_name'] ?? 'Dispositivo', 0, 120));
        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json(['token' => $token->plainTextToken, 'expires_at' => $token->accessToken->expires_at] + $this->profile($user));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request->user()));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ], [
            'password.min' => 'La contraseña nueva debe tener al menos 8 caracteres.',
            'password.different' => 'La contraseña nueva debe ser distinta a la actual.',
        ]);
        if (! Hash::check($data['current_password'], $user->password)) {
            throw new BusinessRuleException('La contraseña actual no es correcta.', 'invalid_password', 422, [], 'current_password');
        }

        $user->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();
        // Cerrar las demás sesiones abiertas con la contraseña anterior.
        $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();

        return response()->json(['message' => 'Contraseña actualizada.'] + $this->profile($user));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'font_scale' => ['sometimes', 'nullable', 'numeric', 'between:0.85,1.5'],
            'receipt_font_size' => ['sometimes', 'in:small,medium,large'],
            'sounds' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $user->preferences = array_merge((array) $user->preferences, $data);
        $user->save();

        return response()->json($this->profile($user));
    }

    /** @return array<string, mixed> */
    private function profile(User $user): array
    {
        $user->loadMissing('role', 'branch');
        $settings = app(Settings::class)->for($user->branch_id);

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'must_change_password' => $user->must_change_password,
                'preferences' => (object) ($user->preferences ?? []),
                'role' => ['id' => $user->role->id, 'slug' => $user->role->slug, 'name' => $user->role->name, 'home_module' => $user->role->home_module],
            ],
            'permissions' => $user->permissionSlugs(),
            'branch' => ['id' => $user->branch->id, 'name' => $user->branch->name, 'timezone' => $user->branch->timezone],
            'features' => ['loyalty' => (bool) $settings->loyalty_enabled],
        ];
    }
}
