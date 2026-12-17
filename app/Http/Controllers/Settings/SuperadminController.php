<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Users\UserMerger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SuperadminController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Settings/Superadmins/Index', [
            'superadmins' => User::query()->where('is_superadmin', true)->orderBy('name')
                ->get(['id', 'name', 'email']),
            'initialPassword' => session('superadmin_password'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        if (UserMerger::isAbsorbedEmail($email)) {
            throw ValidationException::withMessages(['email' => 'Ese correo pertenece a una cuenta unificada.']);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user) {
            $user->forceFill(['is_superadmin' => true])->save();

            return back()->with('success', 'Se habilitó el acceso superadmin. La contraseña existente no cambió.');
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'El nombre es obligatorio para crear una cuenta nueva.']);
        }

        $password = Str::password(24, symbols: false);
        DB::transaction(function () use ($name, $email, $password) {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => $password, 'active' => true]);
            $user->forceFill(['is_superadmin' => true])->save();
        });

        return back()->with('success', 'Se creó la cuenta superadmin.')
            ->with('superadmin_password', $password);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isSuperadmin(), 404);
        DB::transaction(function () use ($request, $user) {
            if ($user->is($request->user())) {
                throw ValidationException::withMessages(['user' => 'No puedes quitarte a ti mismo el acceso superadmin.']);
            }
            if (User::query()->where('is_superadmin', true)->lockForUpdate()->count() <= 1) {
                throw ValidationException::withMessages(['user' => 'Debe quedar al menos un usuario superadmin.']);
            }

            $user->forceFill(['is_superadmin' => false])->save();
        });

        return back()->with('success', 'Se quitó el acceso superadmin. La cuenta y sus membresías se conservaron.');
    }
}
