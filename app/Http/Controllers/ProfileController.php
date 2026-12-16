<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** «Mi perfil»: los datos de la persona (los mismos en todas sus empresas) los cambia ella misma. */
class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'profile' => $request->user()->only('name', 'identification', 'phone', 'email'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        // Correo y contraseña son la llave de la cuenta: cambiarlos pide la contraseña actual (sesión abierta en otro equipo).
        $emailChanges = mb_strtolower(trim((string) $request->input('email'))) !== mb_strtolower(trim((string) $user->email));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'identification' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'current_password' => ['nullable', Rule::requiredIf(fn () => $emailChanges || filled($request->input('password'))), 'current_password'],
            'password' => ['nullable', 'confirmed', Password::min(8)->letters()->numbers()],
        ], [
            'current_password.required' => 'Escribe tu contraseña actual para cambiar tu correo o tu contraseña.',
            'current_password.current_password' => 'La contraseña actual no es correcta.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
        ], ['name' => 'nombre', 'identification' => 'identificación', 'phone' => 'teléfono', 'email' => 'correo electrónico',
            'password' => 'contraseña nueva', 'current_password' => 'contraseña actual']);

        $user->fill([...collect($data)->only('name', 'identification', 'phone')->all(), 'email' => mb_strtolower(trim($data['email']))]);
        if (! empty($data['password'])) {
            $user->password = $data['password'];
        }
        $user->save();

        return redirect('/mi-perfil')->with('success', 'Tus datos quedaron guardados.');
    }
}
