<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardShortcutsTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_has_tax_shortcuts(): void
    {
        $this->actingAs(User::factory()->create())->get('/')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Dashboard')->where('shortcuts', fn ($s) => collect($s)->pluck('url')
                ->intersect(['/contabilidad/reserva-impuestos', '/contabilidad/cumplimiento', '/contabilidad/flujo-caja'])->count() === 3));
    }
}
