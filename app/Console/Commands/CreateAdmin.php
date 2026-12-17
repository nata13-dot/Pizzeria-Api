<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/** Crea el primer administrador. La contraseña se escribe en la terminal y nunca queda en el código. */
class CreateAdmin extends Command
{
    protected $signature = 'pizzeria:crear-admin {--name=} {--username=}';

    protected $description = 'Crea un usuario administrador (pide la contraseña de forma oculta)';

    public function handle(): int
    {
        $branch = Branch::query()->orderBy('id')->first();
        $role = Role::query()->where('slug', 'administrador')->first();
        if (! $branch || ! $role) {
            $this->error('Faltan los datos iniciales. Ejecuta primero: php artisan migrate');

            return self::FAILURE;
        }

        $name = $this->option('name') ?: text('Nombre de la persona', required: true);
        $username = mb_strtolower($this->option('username') ?: text('Usuario para entrar', required: true));
        $secret = (string) (getenv('PIZZERIA_ADMIN_PASSWORD') ?: password('Contraseña (mínimo 10 caracteres, con letras y números)', required: true));

        $validator = Validator::make(compact('username') + ['password' => $secret], [
            'username' => ['required', 'regex:/^[a-z0-9._-]{3,50}$/', 'unique:users,username'],
            'password' => ['required', Password::min(10)->letters()->numbers()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        User::query()->create([
            'branch_id' => $branch->id, 'role_id' => $role->id, 'name' => $name, 'username' => $username,
            'password' => $secret, 'must_change_password' => false,
        ]);
        $this->info("Administrador «{$username}» creado.");

        return self::SUCCESS;
    }
}
