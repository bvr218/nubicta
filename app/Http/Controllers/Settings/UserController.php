<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Services\Users\UserMerger;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\IdentityGuard;
use App\Support\Multiempresa\Teams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configuración > Usuarios: miembros de la empresa activa. Rol, vendedor, activo y código Siigo son de la
 * membresía (por empresa); los datos de la persona son globales y los protege IdentityGuard.
 */
class UserController extends Controller
{
    private const IDENTITY = ['name', 'identification', 'email', 'phone'];

    private const SELF_MESSAGE = 'Tus datos los cambias desde Mi perfil.';

    private const INACTIVE_MESSAGE = 'Esta persona no tiene acceso a esta empresa. Actívala para poder editarla.';

    public const LAST_ADMIN = 'La empresa debe tener al menos un Administrador activo.';

    public const FOREIGN_ACCOUNT = 'Esta cuenta ya existe y la creó otra empresa. Solo agrégala si estás seguro de que es de esa persona.';

    public const ABSORBED_EMAIL = 'Ese correo es de una cuenta que se unificó con otra; usa el correo actual de la persona.';

    public const REACTIVATE_FIRST = 'Primero reactiva a esta persona y guarda; después podrás cambiar sus datos.';

    private const PROTECTED_PASSWORD = 'No puedes cambiar la contraseña de esta cuenta.';

    private const ATTRIBUTES = ['name' => 'nombre', 'email' => 'correo electrónico', 'password' => 'contraseña', 'roles' => 'perfil',
        'identification' => 'identificación', 'phone' => 'teléfono', 'siigo_id' => 'código Siigo'];

    public function index(Request $request): Response
    {
        $companyId = $this->companyId();
        $users = User::query()
            ->inCompany($companyId, false)
            ->with(['memberships' => fn ($m) => $m->where('company_id', $companyId)])
            ->when($request->input('q'), fn ($q, $term) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%$term%")
                ->orWhere('email', 'like', "%$term%")
                ->orWhere('identification', 'like', "%$term%")))
            ->when($request->input('perfil'), fn ($q, $role) => $q->whereHas('roles', fn ($r) => $r->where('name', 'like', "%$role%")))
            ->with('roles:id,name')
            ->orderBy('name')
            ->paginate($request->integer('per_page', 20))
            ->withQueryString()
            ->through(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'identification' => $u->identification,
                'roles' => $u->roles->pluck('name'),
                'is_seller' => (bool) $u->memberships->first()?->is_seller,
                'active' => (bool) $u->memberships->first()?->active,
                'last_login_at' => $u->last_login_at?->format('d/m/Y H:i'),
            ]);

        return Inertia::render('Settings/Users/Index', [
            'users' => $users,
            'filters' => $request->only('q', 'perfil'),
        ]);
    }

    public function create(Request $request): Response
    {
        $roles = $this->roleNames();

        return Inertia::render('Settings/Users/Form', [
            'user' => null,
            'accountant' => $request->boolean('contador'),
            'roles' => $roles,
        ]);
    }

    /** «Agregar usuario»: ¿ya existe alguien con ese correo en nubicta? Así el formulario no pide sus datos. */
    public function lookup(Request $request): JsonResponse
    {
        $existing = $this->findByEmail((string) $request->query('email', ''));
        // El nombre completo solo si ya trabajan juntos en alguna empresa; si no, enmascarado («G*** R***»).
        $shares = $existing !== null && ($request->user()->isSuperadmin()
            || array_intersect($existing->activeCompanyIds(), $request->user()->activeCompanyIds()) !== []);

        return response()->json([
            'exists' => $existing !== null,
            'name' => $existing === null ? null : ($shares ? $existing->name : self::maskName((string) $existing->name)),
            'member' => $existing !== null && $existing->belongsToCompany($this->companyId()),
            'warning' => $existing !== null && $this->isForeignAccount($request->user(), $existing) ? self::FOREIGN_ACCOUNT : null,
        ]);
    }

    private static function maskName(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(fn (string $w) => mb_strtoupper(mb_substr($w, 0, 1)).'***', $words)) ?: '***';
    }

    /**
     * Correo que ya existe: se le da acceso a esta empresa (sin tocar su nombre ni su contraseña).
     * Correo nuevo: se crea la persona y su membresía.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email', 'max:255', $this->notAbsorbed()]], [], self::ATTRIBUTES);
        $companyId = $this->companyId();
        $existing = $this->findByEmail($request->input('email'));

        if ($existing) {
            $data = $request->validate($this->membershipRules($companyId), [], self::ATTRIBUTES);
            if ($existing->belongsToCompany($companyId)) {
                throw ValidationException::withMessages(['email' => 'Esta persona ya tiene acceso a esta empresa.']);
            }
            // Cuenta que no comparte ninguna empresa con quien agrega: se pide confirmar que es de esa persona.
            if ($this->isForeignAccount($request->user(), $existing) && ! $request->boolean('confirm_existing')) {
                throw ValidationException::withMessages(['confirm_existing' => self::FOREIGN_ACCOUNT]);
            }
            DB::transaction(function () use ($existing, $companyId, $data) {
                $this->saveMembership($existing, $companyId, [...$data, 'active' => true]);
                $existing->forceFill(['active' => true])->save();
            });

            return redirect('/configuracion/usuarios')->with('success', "{$existing->name} ya usaba nubicta: ahora también tiene acceso a esta empresa.");
        }

        $data = $request->validate([...$this->identityRules(), ...$this->membershipRules($companyId)], [], self::ATTRIBUTES);
        DB::transaction(function () use ($data, $companyId) {
            $user = User::create([...Arr::only($data, [...self::IDENTITY, 'password']),
                'email' => mb_strtolower(trim($data['email'])), 'company_id' => $companyId, 'active' => true]);
            $this->saveMembership($user, $companyId, [...$data, 'active' => true]);
        });

        return redirect('/configuracion/usuarios')->with('success', 'Usuario creado correctamente.');
    }

    public function edit(Request $request, User $user): Response
    {
        $membership = $this->membership($user);
        [$canEdit, $message] = $this->identityAccess($request->user(), $user, $membership);

        return Inertia::render('Settings/Users/Form', [
            'user' => [...$user->only('id', 'name', 'identification', 'email', 'phone'),
                'is_seller' => (bool) $membership->is_seller, 'active' => (bool) $membership->active, 'siigo_id' => $membership->siigo_id,
                'roles' => Teams::using($membership->company_id, fn () => $user->getRoleNames()),
                'can_edit_identity' => $canEdit, 'is_me' => $user->is($request->user())],
            'identityMessage' => $message,
            'roles' => $this->roleNames(),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $membership = $this->membership($user);
        $data = $request->validate([...$this->identityRules($user), ...$this->membershipRules($membership->company_id)], [], self::ATTRIBUTES);
        $me = $user->is($request->user());
        if ($me) {
            $data['active'] = true;
        }
        if (! empty($data['password']) && $user->isSuperadmin() && ! $request->user()->isSuperadmin()) {
            throw ValidationException::withMessages(['password' => self::PROTECTED_PASSWORD]);
        }

        // Membresía inactiva: lo único que se puede hacer es reactivarla.
        if (! $membership->active && ! ($data['active'] ?? false)) {
            throw ValidationException::withMessages(['active' => self::INACTIVE_MESSAGE]);
        }

        $changed = $this->identityChanges($user, $data);
        if ($changed !== []) {
            [$canEdit, $message] = $this->identityAccess($request->user(), $user, $membership);
            if (! $canEdit) {
                throw ValidationException::withMessages(array_fill_keys($changed, $message));
            }
        }

        $this->ensureAdminRemains($user, $membership, (bool) ($data['active'] ?? $membership->active), $data['roles'], 'roles');

        DB::transaction(function () use ($user, $membership, $data, $changed) {
            $this->saveMembership($user, $membership->company_id, [...$data, 'active' => $data['active'] ?? $membership->active]);
            $user->fill(Arr::only($data, $changed));
            // users.active (puede iniciar sesión) sigue a si le queda alguna membresía activa.
            $user->active = $user->isSuperadmin() || $user->memberships()->where('active', true)->exists();
            $user->save();
        });

        return redirect('/configuracion/usuarios')->with('success', 'Usuario actualizado correctamente.');
    }

    /** «Quitar de la empresa»: desactiva la membresía y quita sus perfiles de esta empresa. Nunca borra a la persona. */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $membership = $this->membership($user);
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'No puedes quitarte a ti mismo de la empresa.']);
        }
        $this->ensureAdminRemains($user, $membership, false, [], 'user');

        DB::transaction(function () use ($user, $membership) {
            $this->saveMembership($user, $membership->company_id, ['active' => false]);
            $user->forceFill(['active' => $user->isSuperadmin() || $user->memberships()->where('active', true)->exists()])->save();
        });

        return redirect('/configuracion/usuarios')->with('success', 'Se quitó el acceso a esta empresa.');
    }

    /**
     * Guarda la membresía en $companyId y los perfiles de esa empresa. Membresía inactiva = sin perfiles allí.
     *
     * @param  array{active?: bool, is_seller?: bool, siigo_id?: ?string, roles?: array<string>}  $data
     */
    private function saveMembership(User $user, int $companyId, array $data): void
    {
        $membership = CompanyUser::firstOrNew(['company_id' => $companyId, 'user_id' => $user->id]);
        $membership->fill(['active' => (bool) ($data['active'] ?? $membership->active ?? true)]);
        if (array_key_exists('is_seller', $data)) {
            $membership->is_seller = (bool) $data['is_seller'];
        }
        if (array_key_exists('siigo_id', $data)) {
            $membership->siigo_id = $data['siigo_id'];
        }
        $membership->save();

        $roles = $membership->active ? ($data['roles'] ?? null) : [];
        if ($roles !== null) {
            Teams::using($companyId, fn () => $user->syncRoles($roles));
        }
    }

    /**
     * Nunca deja la empresa sin Administrador: si $user hoy es Administrador activo y tras el cambio no lo será,
     * debe quedar otro miembro activo con ese perfil en la empresa. Se revisa antes de escribir nada.
     *
     * @param  array<string>  $roles  perfiles que tendrá en la empresa
     */
    private function ensureAdminRemains(User $user, CompanyUser $membership, bool $active, array $roles, string $errorKey): void
    {
        if ($user->isSuperadmin()) {
            return;
        }

        $companyId = (int) $membership->company_id;
        $staysAdmin = $active && in_array('Administrador', $roles, true);
        if ($staysAdmin || ! $membership->active || ! Role::query()->where('name', 'Administrador')->exists()) {
            return;
        }

        $remains = Teams::using($companyId, function () use ($user, $companyId) {
            $user->unsetRelation('roles');
            if (! $user->hasRole('Administrador')) {
                return true;
            }

            return User::query()->role('Administrador')->inCompany($companyId)->whereKeyNot($user->getKey())->exists();
        });
        $user->unsetRelation('roles');

        if (! $remains) {
            throw ValidationException::withMessages([$errorKey => self::LAST_ADMIN]);
        }
    }

    /** La cuenta no tiene membresía activa en ninguna empresa donde $editor sea Administrador: la creó otra empresa. */
    private function isForeignAccount(User $editor, User $existing): bool
    {
        if ($editor->isSuperadmin()) {
            return false;
        }

        foreach (array_intersect($existing->activeCompanyIds(), $editor->activeCompanyIds()) as $companyId) {
            $isAdmin = Teams::using($companyId, function () use ($editor) {
                $editor->unsetRelation('roles');

                return $editor->hasRole('Administrador');
            });
            $editor->unsetRelation('roles');
            if ($isAdmin) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: bool, 1: ?string} si puede editar los datos de la persona y, si no, por qué. */
    private function identityAccess(User $editor, User $target, CompanyUser $membership): array
    {
        if ($editor->is($target)) {
            return [false, self::SELF_MESSAGE];
        }
        if (! $membership->active) {
            return [false, self::REACTIVATE_FIRST];
        }

        return IdentityGuard::canEditIdentity($editor, $target) ? [true, null] : [false, IdentityGuard::MESSAGE];
    }

    /** @return array<string> campos de identidad que la petición cambia (la contraseña cuenta si viene). */
    private function identityChanges(User $user, array $data): array
    {
        $changed = array_values(array_filter(self::IDENTITY, function (string $field) use ($user, $data) {
            if (! array_key_exists($field, $data)) {
                return false;
            }
            $new = trim((string) $data[$field]);
            $old = trim((string) $user->{$field});

            return $field === 'email' ? mb_strtolower($new) !== mb_strtolower($old) : $new !== $old;
        }));
        if (! empty($data['password'])) {
            $changed[] = 'password';
        }

        return $changed;
    }

    private function identityRules(?User $user = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'identification' => ['nullable', 'string', 'max:20'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user?->id), $this->notAbsorbed($user)],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => [$user ? 'nullable' : 'required', Password::min(8)->letters()->numbers()],
        ];
    }

    /** Los correos `fusionado+…` son de cuentas absorbidas: no se buscan, no se crean ni se ponen (salvo el que ya tiene). */
    private function notAbsorbed(?User $user = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($user) {
            $email = mb_strtolower(trim((string) $value));
            if (UserMerger::isAbsorbedEmail($email) && $email !== mb_strtolower((string) $user?->email)) {
                $fail(self::ABSORBED_EMAIL);
            }
        };
    }

    private function membershipRules(int $companyId): array
    {
        return [
            'is_seller' => ['boolean'],
            'active' => ['boolean'],
            'siigo_id' => ['nullable', 'string', 'max:50'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::in(Teams::assignableRoleNames($companyId))],
        ];
    }

    /**
     * Perfiles que se pueden asignar en la empresa activa: sus roles y las plantillas aún sin copia.
     * Al guardar, una plantilla se cambia por la copia de la empresa (HasCompanyRoles), nunca se asigna ella misma.
     */
    private function roleNames(): array
    {
        return Teams::assignableRoleNames($this->companyId());
    }

    private function findByEmail(string $email): ?User
    {
        $email = mb_strtolower(trim($email));

        // Una cuenta absorbida en una unificación no existe para nadie: revivirla le devolvería su clave vieja.
        if ($email === '' || UserMerger::isAbsorbedEmail($email)) {
            return null;
        }

        return User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    /** Membresía del usuario en la empresa activa (activa o no); si nunca fue miembro, no existe para esta empresa. */
    private function membership(User $user): CompanyUser
    {
        return $user->membershipIn($this->companyId()) ?? abort(404);
    }

    private function companyId(): int
    {
        return (int) CurrentCompany::id();
    }
}
