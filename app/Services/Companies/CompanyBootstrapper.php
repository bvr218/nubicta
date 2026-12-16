<?php

namespace App\Services\Companies;

use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\DianSetting;
use App\Models\User;
use App\Services\Accounting\PucLoader;
use App\Services\Accounting\TaxCatalog;
use App\Support\ColombianNit;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deja una empresa lista para trabajar: PUC, impuestos, bodega, formas de pago, DIAN en simulado y perfiles.
 * Lo usan «Crear empresa» (con el creador como Administrador) y la instalación inicial (DatabaseSeeder).
 */
class CompanyBootstrapper
{
    public function __construct(private readonly PucLoader $puc, private readonly TaxCatalog $taxes) {}

    /**
     * Crea la empresa con los datos mínimos; lo demás se completa después en Configuración > Empresa.
     *
     * @param  array{person_type: string, nit: string, name: string, municipality_code: string, vat_responsible: bool, email: string}  $data
     *
     * @throws ValidationException si ya existe una empresa con ese NIT.
     */
    public function create(array $data, User $owner): Company
    {
        $nit = ColombianNit::normalize((string) $data['nit']);
        $natural = $data['person_type'] === 'natural';
        $vat = (bool) $data['vat_responsible'];
        $municipality = (string) $data['municipality_code'];

        return DB::transaction(function () use ($data, $owner, $nit, $natural, $vat, $municipality) {
            if (Company::query()->where('nit', $nit)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['nit' => 'Ya existe una empresa con ese NIT.']);
            }
            // Quien hoy es Administrador en todas las empresas lo sigue siendo: sin esto perdería los respaldos.
            $globalAdmins = $this->adminsEverywhere();

            $company = Company::create([
                'person_type' => $natural ? 'natural' : 'juridica',
                'identification_type' => $natural ? '13' : '31',
                'nit' => $nit,
                'dv' => ColombianNit::verificationDigit($nit),
                'business_name' => trim((string) $data['name']),
                'trade_name' => trim((string) $data['name']),
                'municipality_code' => $municipality,
                'department_code' => substr($municipality, 0, 2),
                'tax_regime' => $vat ? '48' : '49',
                'tributes' => [$vat ? '01' : 'ZZ'],
                'email' => $data['email'],
                // Persona natural: el nombre queda completo en «Nombre»; los apellidos se separan en Configuración > Empresa.
                'first_name' => $natural ? trim((string) $data['name']) : null,
            ]);

            $this->puc->load($company->id);
            $this->taxes->install($company->id);
            $this->installOperation($company->id);
            $this->dian($company->id);

            Teams::copyTemplateRoles($company->id);
            foreach ([$owner, ...$globalAdmins] as $admin) {
                CompanyUser::updateOrCreate(['company_id' => $company->id, 'user_id' => $admin->id], ['active' => true]);
                Teams::forUserIn($admin, $company->id, fn (User $u) => $u->assignRole('Administrador'));
            }

            return $company;
        });
    }

    /**
     * Valores por defecto de una empresa que ya existe, sin pisar lo que tenga: el PUC si no tiene cuentas,
     * bodega y formas de pago. Devuelve cuántas cuentas cargó (null si ya tenía PUC).
     */
    public function installDefaults(int $companyId): ?int
    {
        $loaded = null;
        if (! Account::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            $loaded = $this->puc->load($companyId);
        }
        $this->installOperation($companyId);

        return $loaded;
    }

    /**
     * Usuarios que son Administrador con membresía activa en todas las empresas que existen ahora.
     *
     * @return list<User>
     */
    private function adminsEverywhere(): array
    {
        $companies = Company::query()->count();
        if ($companies === 0) {
            return [];
        }
        $candidates = User::query()
            ->whereIn('id', CompanyUser::query()->where('active', true)->select('user_id')
                ->groupBy('user_id')->havingRaw('count(distinct company_id) = ?', [$companies]))
            ->get();

        return $candidates->filter(fn (User $u) => Teams::isAdminEverywhere($u))->values()->all();
    }

    /** Bodega y formas de pago mínimas para poder guardar el primer documento. */
    private function installOperation(int $companyId): void
    {
        $now = now();
        if (! DB::table('warehouses')->where('company_id', $companyId)->exists()) {
            DB::table('warehouses')->insert([
                'company_id' => $companyId, 'name' => 'Principal', 'is_default' => true, 'active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        if (DB::table('payment_methods')->where('company_id', $companyId)->exists()) {
            return;
        }
        $accounts = DB::table('accounts')->where('company_id', $companyId)->pluck('id', 'code');
        $rows = [
            ['Efectivo', 'CarteraProveedor', '10', '11050501', false, ['FV', 'FC', 'RC']],
            ['Banco', 'CarteraProveedor', '47', '11100501', false, ['FV', 'FC', 'RC']],
            ['Crédito a clientes', 'Cartera', 'ZZZ', '13050501', true, ['FV']],
            ['Crédito de proveedores', 'Cartera', 'ZZZ', '22050501', true, ['FC']],
        ];
        foreach ($rows as [$name, $type, $means, $code, $due, $docs]) {
            if (! isset($accounts[$code])) {
                continue;
            }
            DB::table('payment_methods')->insert([
                'company_id' => $companyId, 'name' => $name, 'type' => $type, 'means_code' => $means,
                'account_id' => $accounts[$code], 'due_date' => $due, 'document_types' => json_encode($docs),
                'active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** Una empresa nueva no transmite a la DIAN hasta que se habilite en Facturación electrónica. */
    private function dian(int $companyId): void
    {
        CurrentCompany::using($companyId, fn () => DianSetting::current()
            ->update(['simulated' => true, 'environment' => 'habilitacion']));
    }
}
