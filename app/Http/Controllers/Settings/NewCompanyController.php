<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\Companies\CompanyBootstrapper;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** «Crear empresa» del selector: datos mínimos; el resto se completa en Configuración > Empresa. */
class NewCompanyController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Settings/NewCompany', [
            'departments' => Department::orderBy('name')->get(['code', 'name']),
        ]);
    }

    public function store(Request $request, CompanyBootstrapper $bootstrapper): RedirectResponse
    {
        $data = $request->validate([
            'person_type' => ['required', Rule::in(['juridica', 'natural'])],
            'nit' => ['required', 'regex:/^\d{5,15}$/'],
            'name' => ['required', 'string', 'max:255'],
            'municipality_code' => ['required', 'digits:5', 'exists:municipalities,code'],
            'vat_responsible' => ['required', 'boolean'],
            'email' => ['required', 'email', 'max:255'],
        ], [
            'nit.regex' => 'Escribe el NIT o la cédula solo con números, sin el dígito de verificación.',
        ], [
            'person_type' => 'tipo de persona', 'nit' => 'NIT', 'name' => 'nombre o razón social',
            'municipality_code' => 'municipio', 'vat_responsible' => 'responsable de IVA', 'email' => 'correo electrónico',
        ]);

        $user = $request->user();
        $company = $bootstrapper->create($data, $user);
        CurrentCompany::activate($user, $company->id);

        return redirect('/configuracion/empresa', 303)->with('success', 'Empresa creada. Completa sus datos.');
    }
}
