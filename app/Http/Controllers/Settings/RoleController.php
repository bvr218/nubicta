<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\PermissionRegistrar;

/**
 * Perfiles de la empresa activa: solo sus roles (team_id = empresa). Las plantillas (team_id null) nunca se
 * editan aquí: el listado muestra las que la empresa aún no tiene copiadas y «Personalizar» crea su copia
 * (Teams::copyRole) para editarla. Roles de otra empresa o plantillas dan 404 al editar.
 */
class RoleController extends Controller
{
    public function index(): Response
    {
        $companyId = $this->companyId();
        $pivot = config('permission.table_names.model_has_roles');

        $roles = Role::query()->where($this->teamKey(), $companyId)
            ->withCount([
                // Usuarios con el perfil en esta empresa y membresía activa en ella.
                'users' => fn ($q) => $q->where("$pivot.{$this->teamKey()}", $companyId)->inCompany($companyId),
                'permissions',
            ])
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn (Role $r) => [...$r->only('id', 'name', 'users_count', 'permissions_count'), 'template' => false]);

        $copied = Role::query()->where($this->teamKey(), $companyId)->whereNotNull(Teams::TEMPLATE)->select(Teams::TEMPLATE);
        $templates = Role::query()->whereNull($this->teamKey())->whereNotIn('id', $copied)
            ->whereNotIn('name', $roles->pluck('name'))
            ->withCount('permissions')->orderBy('name')->get(['id', 'name'])
            ->map(fn (Role $r) => [...$r->only('id', 'name', 'permissions_count'), 'users_count' => 0, 'template' => true]);

        return Inertia::render('Settings/Roles/Index', [
            'roles' => $roles->concat($templates)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
        ]);
    }

    /** «Personalizar» una plantilla: la empresa recibe su copia (o la que ya tenía) y la edita. */
    public function customize(int $template): RedirectResponse
    {
        $companyId = $this->companyId();
        $template = Role::query()->whereNull($this->teamKey())->findOrFail($template);
        $copyId = Teams::copyRole($template->id, $companyId);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect("/configuracion/perfiles/$copyId/editar");
    }

    public function create(): Response
    {
        $this->companyId();

        return Inertia::render('Settings/Roles/Form', ['role' => null, 'matrix' => $this->matrix()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = $this->companyId();
        $data = $this->validated($request, $companyId);
        $role = Role::create(['name' => $data['name'], 'guard_name' => 'web', $this->teamKey() => $companyId]);
        $role->syncPermissions($data['permissions'] ?? []);

        return redirect('/configuracion/perfiles')->with('success', 'Perfil creado correctamente.');
    }

    public function edit(int $role): Response
    {
        $role = $this->companyRole($role);

        return Inertia::render('Settings/Roles/Form', [
            'role' => ['id' => $role->id, 'name' => $role->name, 'permissions' => $role->permissions->pluck('name')],
            'matrix' => $this->matrix(),
        ]);
    }

    public function update(Request $request, int $role): RedirectResponse
    {
        $role = $this->companyRole($role);
        abort_if($role->name === 'Administrador', 403, 'El perfil Administrador no se puede modificar.');
        $data = $this->validated($request, $role->{$this->teamKey()}, $role);
        $role->update(['name' => $data['name']]);
        $role->syncPermissions($data['permissions'] ?? []);

        return redirect('/configuracion/perfiles')->with('success', 'Perfil actualizado correctamente.');
    }

    private function companyId(): int
    {
        return CurrentCompany::id() ?? abort(403, 'No hay una empresa activa.');
    }

    /** Rol de la empresa activa; el de otra empresa o una plantilla no existe para ella. */
    private function companyRole(int $id): Role
    {
        return Role::query()->where($this->teamKey(), $this->companyId())->findOrFail($id);
    }

    private function teamKey(): string
    {
        return app(PermissionRegistrar::class)->teamsKey;
    }

    private function validated(Request $request, int $companyId, ?Role $role = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100',
                Rule::unique('roles', 'name')->where($this->teamKey(), $companyId)->where('guard_name', 'web')->ignore($role?->id)],
            'permissions' => ['array'],
            'permissions.*' => ['exists:permissions,name'],
        ], [], ['name' => 'nombre del perfil']);
    }

    /** @return list<array{key:string,label:string,actions:list<array{name:string,label:string}>}> */
    private function matrix(): array
    {
        $labels = config('erp.action_labels');

        return collect(config('erp.permissions'))->map(fn ($m, $key) => [
            'key' => $key,
            'label' => $m['label'],
            'actions' => array_map(fn ($a) => ['name' => "$key.$a", 'label' => $labels[$a] ?? $a], $m['actions']),
        ])->values()->all();
    }
}
