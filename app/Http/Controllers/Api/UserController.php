<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit;
use App\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct(private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $users = User::query()->with('role:id,name,slug')
            ->where('branch_id', $request->user()->branch_id)
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%'.$request->string('search').'%')
                ->orWhere('username', 'like', '%'.$request->string('search').'%')))
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->orderByDesc('active')->orderBy('name')
            ->paginate($this->perPage($request));

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9._-]+$/i', Rule::unique('users', 'username')],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
        ], ['username.regex' => 'El usuario solo puede tener letras, números, punto, guion y guion bajo (sin espacios).']);

        $temporary = $this->temporaryPassword();
        $user = User::query()->create([
            'branch_id' => $request->user()->branch_id,
            'role_id' => $data['role_id'],
            'name' => trim($data['name']),
            'username' => mb_strtolower($data['username']),
            'password' => $temporary,
            'must_change_password' => true,
        ]);
        $this->audit->log($request->user(), 'user.created', 'user', $user->id, null, ['username' => $user->username, 'role_id' => $user->role_id]);

        return response()->json([
            'user' => $user->load('role:id,name,slug'),
            'temporary_password' => $temporary,
            'message' => "Entrégale a {$user->name} su usuario y esta contraseña temporal. La cambiará al entrar por primera vez.",
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->sameBranch($request, $user);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'role_id' => ['sometimes', 'integer', 'exists:roles,id'],
            'active' => ['sometimes', 'boolean'],
        ]);
        if ($user->id === $request->user()->id && (($data['active'] ?? true) === false || (isset($data['role_id']) && $data['role_id'] !== $user->role_id))) {
            throw new BusinessRuleException('No puedes desactivarte ni cambiar tu propio puesto. Pide a otro administrador que lo haga.', 'self_change', 422);
        }
        $old = $user->only(['name', 'role_id', 'active']);
        $user->update($data);
        if (($data['active'] ?? true) === false) {
            $user->tokens()->delete();
            $user->devices()->update(['active' => false]);
        }
        $this->audit->log($request->user(), 'user.updated', 'user', $user->id, $old, $data);

        return response()->json($user->load('role:id,name,slug'));
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->sameBranch($request, $user);
        $temporary = $this->temporaryPassword();
        $user->forceFill(['password' => $temporary, 'must_change_password' => true])->save();
        $user->tokens()->delete();
        $this->audit->log($request->user(), 'user.password_reset', 'user', $user->id);

        return response()->json([
            'temporary_password' => $temporary,
            'message' => "Entrégale a {$user->name} esta contraseña temporal. Se cerró su sesión en todos sus dispositivos.",
        ]);
    }

    public function roles(): JsonResponse
    {
        $roles = Role::query()->with('permissions:id,slug')->withCount('users')->orderBy('id')->get()
            ->map(fn (Role $r) => [
                'id' => $r->id, 'slug' => $r->slug, 'name' => $r->name, 'description' => $r->description,
                'home_module' => $r->home_module, 'is_system' => $r->is_system, 'users_count' => $r->users_count,
                'permissions' => $r->permissions->pluck('slug'),
                'notification_events' => DB::table('role_notification_events')->where('role_id', $r->id)->pluck('event'),
            ]);

        return response()->json([
            'roles' => $roles,
            'permissions' => Permission::query()->orderBy('module')->orderBy('id')->get(['slug', 'module', 'name']),
            'notification_events' => collect(Notifier::EVENTS)->map(fn ($label, $event) => ['event' => $event, 'label' => $label])->values(),
        ]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $data = $this->validateRole($request, null);
        $role = DB::transaction(function () use ($data): Role {
            $role = Role::query()->create([
                'slug' => Str::slug($data['name']).'-'.Str::lower(Str::random(4)),
                'name' => $data['name'], 'description' => $data['description'] ?? null,
                'home_module' => $data['home_module'] ?? 'pos',
            ]);
            $this->syncRole($role, $data);

            return $role;
        });
        $this->audit->log($request->user(), 'role.created', 'role', $role->id, null, $data);

        return response()->json($role, 201);
    }

    public function updateRole(Request $request, Role $role): JsonResponse
    {
        $data = $this->validateRole($request, $role);
        if ($role->slug === 'administrador' && isset($data['permissions']) && ! in_array('users.manage', $data['permissions'], true)) {
            throw new BusinessRuleException('El puesto Administrador debe conservar "Usuarios y permisos" para que nadie se quede sin acceso.', 'admin_lockout', 422, [], 'permissions');
        }
        $old = ['permissions' => $role->permissions()->pluck('slug')];
        DB::transaction(function () use ($role, $data): void {
            $role->update(array_intersect_key($data, array_flip(['name', 'description', 'home_module'])));
            $this->syncRole($role, $data);
        });
        $this->audit->log($request->user(), 'role.updated', 'role', $role->id, $old, $data);

        return response()->json(['message' => 'Puesto actualizado.']);
    }

    private function validateRole(Request $request, ?Role $role): array
    {
        return $request->validate([
            'name' => [$role ? 'sometimes' : 'required', 'string', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'home_module' => ['sometimes', 'in:dashboard,pos,orders,kitchen,delivery,cash,inventory'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'exists:permissions,slug'],
            'notification_events' => ['sometimes', 'array'],
            'notification_events.*' => ['string', Rule::in(array_keys(Notifier::EVENTS))],
        ]);
    }

    private function syncRole(Role $role, array $data): void
    {
        if (isset($data['permissions'])) {
            $role->permissions()->sync(Permission::query()->whereIn('slug', $data['permissions'])->pluck('id'));
        }
        if (isset($data['notification_events'])) {
            DB::table('role_notification_events')->where('role_id', $role->id)->delete();
            DB::table('role_notification_events')->insert(array_map(fn ($e) => ['role_id' => $role->id, 'event' => $e], array_values(array_unique($data['notification_events']))));
        }
    }

    private function sameBranch(Request $request, User $user): void
    {
        abort_if($user->branch_id !== $request->user()->branch_id, 404);
    }

    private function temporaryPassword(): string
    {
        // Fácil de dictar: sin letras ambiguas (0/O, 1/l).
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < 8; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return substr($password, 0, 4).'-'.substr($password, 4);
    }
}
