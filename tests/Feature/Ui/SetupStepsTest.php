<?php

namespace Tests\Feature\Ui;

use App\Enums\RoleName;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Component;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ajustes del 15 de diciembre, prompt 2: insignia de orden en el menú
 * lateral (App\Services\SetupSteps) y aviso "Paso N de la configuración
 * inicial" bajo el título de cada pantalla numerada cuando le falta un
 * dato previo.
 */
class SetupStepsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function userWithRole(RoleName $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('name', $role->value)->first());

        return $user;
    }

    public function test_administrator_sees_the_setup_order_badge_on_every_numbered_screen(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $html = $this->actingAs($admin)->get('/dashboard')->getContent();

        foreach (range(1, 11) as $order) {
            $this->assertStringContainsString("aria-label=\"Paso {$order}\"", $html);
        }

        // Exactamente 11 pantallas están numeradas (ver la tabla en
        // App\Services\SetupSteps): ni una insignia de más ni de menos.
        // ×2 porque el layout repite el mismo menú en el sidebar de
        // escritorio y en el drawer móvil.
        $this->assertSame(22, substr_count($html, 'aria-label="Paso '));
    }

    public function test_daily_use_and_unlisted_screens_never_show_a_badge(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $html = $this->actingAs($admin)->get('/dashboard')->getContent();

        // Vista jerárquica (solo lectura), Topes de horas, Auditoría e
        // Identidad institucional quedan fuera a propósito — no están en
        // App\Services\SetupSteps, así que su enlace nunca debe llevar
        // insignia junto a su texto.
        foreach (['Vista jerárquica', 'Topes de horas', 'Auditoría', 'Identidad institucional'] as $label) {
            $this->assertStringContainsString($label, $html);
        }

        // Mismas 11 pantallas numeradas que la prueba anterior, ×2 por el
        // sidebar de escritorio y el drawer móvil — ninguna de las 4
        // pantallas de arriba suma a esa cuenta.
        $this->assertSame(22, substr_count($html, 'aria-label="Paso '));
    }

    public function test_teacher_never_sees_a_setup_order_badge(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $html = $this->actingAs($teacher)->get('/dashboard')->getContent();

        $this->assertStringNotContainsString('aria-label="Paso', $html);
    }

    public function test_leader_never_sees_a_setup_order_badge(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);

        $html = $this->actingAs($leader)->get('/dashboard')->getContent();

        $this->assertStringNotContainsString('aria-label="Paso', $html);
    }

    public function test_the_notice_appears_when_the_prerequisite_is_missing_and_disappears_once_it_exists(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $withoutComponents = $this->actingAs($admin)->get(route('catalogs.subcomponents'))->getContent();
        $this->assertStringContainsString('Paso 3 de la configuración inicial', $withoutComponents);
        $this->assertStringContainsString('Primero necesitas registrar Componentes.', $withoutComponents);
        $this->assertStringContainsString(route('catalogs.components'), $withoutComponents);

        Component::factory()->create();

        $withComponents = $this->actingAs($admin)->get(route('catalogs.subcomponents'))->getContent();
        $this->assertStringNotContainsString('Paso 3 de la configuración inicial', $withComponents);
    }

    public function test_a_screen_with_no_requirements_never_shows_the_notice(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $html = $this->actingAs($admin)->get(route('catalogs.components'))->getContent();

        $this->assertStringNotContainsString('de la configuración inicial', $html);
    }

    /**
     * Asignaciones (orden 8) encadena 4 requisitos: se debe señalar siempre
     * el primero que falte, en el mismo orden en que se necesitan (ver
     * App\Services\SetupSteps::definitions()), no una lista completa.
     */
    public function test_the_assignments_notice_points_to_the_first_missing_prerequisite_in_order(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $withNothing = $this->actingAs($admin)->get(route('distribution.index'))->getContent();
        $this->assertStringContainsString('Primero necesitas registrar Periodos.', $withNothing);

        AcademicPeriod::factory()->create();

        $withPeriod = $this->actingAs($admin)->get(route('distribution.index'))->getContent();
        $this->assertStringContainsString('Primero necesitas registrar Actividades.', $withPeriod);

        Activity::factory()->create();

        $withActivity = $this->actingAs($admin)->get(route('distribution.index'))->getContent();
        $this->assertStringContainsString('Primero necesitas registrar Programas.', $withActivity);

        ProgramUnit::factory()->create();

        $withProgram = $this->actingAs($admin)->get(route('distribution.index'))->getContent();
        $this->assertStringContainsString('Usuarios (con rol Docente)', $withProgram);

        $this->userWithRole(RoleName::Teacher);

        $withTeacher = $this->actingAs($admin)->get(route('distribution.index'))->getContent();
        $this->assertStringNotContainsString('de la configuración inicial', $withTeacher);
    }

    public function test_the_deliverables_notice_only_checks_the_academic_period(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $withoutPeriod = $this->actingAs($admin)->get(route('deliverables.index'))->getContent();
        $this->assertStringContainsString('Primero necesitas registrar Periodos.', $withoutPeriod);

        AcademicPeriod::factory()->create();

        $withPeriod = $this->actingAs($admin)->get(route('deliverables.index'))->getContent();
        $this->assertStringNotContainsString('de la configuración inicial', $withPeriod);
    }
}
