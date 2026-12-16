<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** «Mi perfil»: cada persona cambia sus propios datos (nombre, cédula, teléfono, correo, contraseña). */
class MiPerfilTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $uno;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $this->uno = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73']);
        $dos = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->user = User::factory()->create(['company_id' => $this->uno->id, 'active' => true, 'name' => 'Gerente',
            'email' => 'gerente@test.co', 'password' => 'ClaveActual123']);
        CompanyUser::firstOrCreate(['company_id' => $dos->id, 'user_id' => $this->user->id], ['active' => true]);
    }

    private function datos(array $cambios = []): array
    {
        return ['name' => 'Gerente', 'identification' => '111', 'phone' => '300', 'email' => 'gerente@test.co', ...$cambios];
    }

    private function enSesion(): static
    {
        return $this->actingAs($this->user)->withSession([CurrentCompany::SESSION_KEY => $this->uno->id]);
    }

    public function test_mi_perfil_muestra_mis_datos(): void
    {
        $this->enSesion()->get('/mi-perfil')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Profile/Edit')->where('profile.email', 'gerente@test.co')->where('profile.name', 'Gerente'));
    }

    public function test_mi_perfil_cambia_datos_sin_contrasena(): void
    {
        $hash = $this->user->password;

        $this->enSesion()->put('/mi-perfil', $this->datos(['name' => 'José', 'email' => 'GERENTE@test.co ']))
            ->assertRedirect('/mi-perfil')->assertSessionHas('success', 'Tus datos quedaron guardados.');

        $this->user->refresh();
        $this->assertSame('José', $this->user->name);
        $this->assertSame('gerente@test.co', $this->user->email);
        $this->assertSame('111', $this->user->identification);
        $this->assertSame('300', $this->user->phone);
        $this->assertSame($hash, $this->user->password);
    }

    public function test_mi_perfil_cambia_correo_solo_con_la_contrasena_actual(): void
    {
        // Con la sesión abierta en un equipo ajeno, nadie debe poder quedarse con la cuenta cambiando el correo.
        $this->enSesion()->put('/mi-perfil', $this->datos(['email' => 'intruso@test.co']))
            ->assertSessionHasErrors(['current_password' => 'Escribe tu contraseña actual para cambiar tu correo o tu contraseña.']);
        $this->enSesion()->put('/mi-perfil', $this->datos(['email' => 'intruso@test.co', 'current_password' => 'NoEsLaClave1']))
            ->assertSessionHasErrors(['current_password' => 'La contraseña actual no es correcta.']);
        $this->assertSame('gerente@test.co', $this->user->fresh()->email);

        $this->enSesion()->put('/mi-perfil', $this->datos(['email' => 'jose@test.co', 'current_password' => 'ClaveActual123']))
            ->assertRedirect('/mi-perfil')->assertSessionHasNoErrors();
        $this->assertSame('jose@test.co', $this->user->fresh()->email);
    }

    public function test_mi_perfil_cambia_contrasena_con_la_actual(): void
    {
        $this->enSesion()->put('/mi-perfil', $this->datos([
            'current_password' => 'ClaveActual123', 'password' => 'ClaveNueva456', 'password_confirmation' => 'ClaveNueva456',
        ]))->assertRedirect('/mi-perfil')->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('ClaveNueva456', $this->user->fresh()->password));
    }

    public function test_mi_perfil_rechaza_contrasena_actual_incorrecta(): void
    {
        $hash = $this->user->password;

        $this->enSesion()->put('/mi-perfil', $this->datos([
            'name' => 'Otro', 'current_password' => 'NoEsLaClave1', 'password' => 'ClaveNueva456', 'password_confirmation' => 'ClaveNueva456',
        ]))->assertSessionHasErrors(['current_password' => 'La contraseña actual no es correcta.']);

        $this->enSesion()->put('/mi-perfil', $this->datos([
            'password' => 'ClaveNueva456', 'password_confirmation' => 'ClaveNueva456',
        ]))->assertSessionHasErrors('current_password');

        $this->user->refresh();
        $this->assertSame($hash, $this->user->password);
        $this->assertSame('Gerente', $this->user->name);
    }

    public function test_mi_perfil_no_toma_correo_de_otro(): void
    {
        User::factory()->create(['company_id' => $this->uno->id, 'email' => 'otro@test.co']);

        $this->enSesion()->put('/mi-perfil', $this->datos(['email' => 'otro@test.co']))->assertSessionHasErrors('email');

        $this->assertSame('gerente@test.co', $this->user->fresh()->email);
    }
}
