<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Cambia la empresa activa de la sesión (selector del menú del usuario). */
class ActiveCompanyController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['company_id' => ['required', 'integer']]);
        $companyId = (int) $data['company_id'];

        // Sin membresía activa lanza AuthorizationException (403).
        CurrentCompany::activate($request->user(), $companyId);

        return redirect('/', 303)->with('success', 'Ahora estás en '.Company::findOrFail($companyId)->business_name.'.');
    }
}
