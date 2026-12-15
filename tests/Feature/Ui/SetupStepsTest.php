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

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): el líder ahora
     * ve 2 de las 11 pantallas numeradas (Plantillas de entregables y
     * Entregables) — la numeración se recalcula para que, viéndolas solas,
     * le queden consecutivas desde 1 (nunca "10" y "11", que es lo que
     * verían Coordinación/Administrador para esas mismas 2 pantallas).
     */
    public function test_leader_sees_only_the_deliverables_badges_renumbered_from_one(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);

        $html = $this->actingAs($leader)->get('/dashboard')->getContent();

        $this->assertSame([1, 2], $this->extractBadgeSequence($html));

        $templatesPos = strpos($html, 'Plantillas de entregables');
        $deliverablesPos = strpos($html, 'Entregables', $templatesPos + 1);
        $this->assertNotFalse($templatesPos);
        $this->assertNotFalse($deliverablesPos);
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

    /**
     * Ajuste del 15 de diciembre: el menú debe leerse 1, 2, 3... de arriba
     * hacia abajo. Esto exige que SetupSteps::orderedRoutes() en sí misma
     * sea 1..N sin huecos ni repetidos (si esto falla, ningún orden visual
     * del menú podría ser ascendente).
     */
    public function test_the_order_sequence_is_ascending_from_one_without_gaps_or_duplicates(): void
    {
        $orders = array_values(\App\Services\SetupSteps::orderedRoutes());
        sort($orders);

        $this->assertSame(range(1, count($orders)), $orders);
    }

    /**
     * Coordinación ve menos secciones que Administrador (no ve Auditoría ni
     * Identidad institucional, que no están numeradas de todos modos), pero
     * las 11 pantallas numeradas son las mismas para ambos roles — por eso
     * la numeración visible para Coordinación también debe ser 1..11
     * consecutiva, en el mismo orden relativo que para Administrador.
     */
    public function test_coordination_sees_the_same_consecutive_numbering_as_administrator(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $coordination = $this->userWithRole(RoleName::Coordination);

        $adminOrder = $this->extractBadgeSequence($this->actingAs($admin)->get('/dashboard')->getContent());
        $coordinationOrder = $this->extractBadgeSequence($this->actingAs($coordination)->get('/dashboard')->getContent());

        $this->assertSame(range(1, 11), $adminOrder);
        $this->assertSame(range(1, 11), $coordinationOrder);
    }

    /**
     * No basta con que exista una insignia "Paso N" por pantalla: deben
     * aparecer en ESE orden al recorrer el menú de arriba hacia abajo.
     */
    public function test_the_menu_renders_the_numbered_items_in_ascending_numeric_order(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $html = $this->actingAs($admin)->get('/dashboard')->getContent();

        $this->assertSame(range(1, 11), $this->extractBadgeSequence($html));
    }

    /**
     * @return list<int>
     */
    private function extractBadgeSequence(string $html): array
    {
        preg_match_all('/aria-label="Paso (\d+)"/', $html, $matches);

        // El layout repite el mismo menú en el sidebar de escritorio y en
        // el drawer móvil: la secuencia completa es 1..11 dos veces.
        $all = array_map('intval', $matches[1]);
        $half = intdiv(count($all), 2);

        return array_slice($all, 0, $half);
    }
}
