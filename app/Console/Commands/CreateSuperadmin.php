<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Users\UserMerger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateSuperadmin extends Command
{
    protected $signature = 'superadmins:crear';

    protected $description = 'Promueve una cuenta existente o crea un usuario superadmin';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->ask('Correo electrónico del superadmin')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || UserMerger::isAbsorbedEmail($email)) {
            $this->error('Escribe un correo válido que no pertenezca a una cuenta unificada.');

            return self::FAILURE;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user) {
            if (! $user->isSuperadmin()) {
                $user->forceFill(['is_superadmin' => true])->save();
            }

            $this->info("{$user->email} tiene acceso superadmin. Su contraseña no fue modificada.");

            return self::SUCCESS;
        }

        $name = trim((string) $this->ask('Nombre completo'));
        if ($name === '') {
            $this->error('El nombre es obligatorio para crear una cuenta nueva.');

            return self::FAILURE;
        }

        $password = Str::password(24, symbols: false);
        $user = DB::transaction(function () use ($name, $email, $password) {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => $password, 'active' => true]);
            $user->forceFill(['is_superadmin' => true])->save();

            return $user;
        });

        $this->info("Usuario superadmin creado: {$user->email}");
        $this->warn("Contraseña temporal (guárdala ahora): {$password}");

        return self::SUCCESS;
    }
}
