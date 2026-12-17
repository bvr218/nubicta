<?php

namespace App\Http\Middleware;

use App\Support\CurrentCompany;
use App\Support\Navigation;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => fn () => $user ? [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'initials' => $user->initials(),
                    'is_admin' => $user->isSuperadmin() || $user->hasRole('Administrador'),
                ],
                // Empresa activa (la página la devuelve en la cabecera X-Empresa) y empresas a las que puede cambiar.
                'company' => ($active = CurrentCompany::get()) ? [
                    'id' => $active->id,
                    'name' => $active->business_name,
                    'nit' => $active->fullNit(),
                ] : null,
                'companies' => ($user->isSuperadmin()
                    ? Company::query()->orderBy('business_name')->get()
                    : $user->companies()->wherePivot('active', true)->orderBy('business_name')->get())
                    ->map(fn ($c) => ['id' => $c->id, 'name' => $c->business_name, 'nit' => $c->fullNit()])->values(),
                'create_company_url' => $user->isSuperadmin() && Route::has('empresas.crear')
                    ? route('empresas.crear', absolute: false) : null,
                'permissions' => $user->isSuperadmin() || $user->hasRole('Administrador')
                    ? ['*']
                    : $user->getAllPermissions()->pluck('name')->values(),
            ] : null,
            'company' => fn () => $user && ($company = CurrentCompany::get()) ? [
                'id' => $company->id,
                'name' => $company->business_name,
                'brand' => $company->show_trade_name && filled($company->trade_name) ? $company->trade_name : null,
                'nit' => $company->fullNit(),
                'email' => $company->email,
                'logo' => $company->logo_path ? '/storage/'.$company->logo_path : null,
            ] : null,
            'nav' => fn () => $user ? [
                'sidebar' => Navigation::sidebar($user),
                'create' => Navigation::createMenu($user),
                'config' => Navigation::configMenu($user),
            ] : null,
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'api_token' => $request->session()->get('api_token'),
                'account_tree_focus_id' => $request->session()->get('account_tree_focus_id'),
                'permission_denied' => $request->session()->get('permission_denied'),
            ],
        ];
    }
}
