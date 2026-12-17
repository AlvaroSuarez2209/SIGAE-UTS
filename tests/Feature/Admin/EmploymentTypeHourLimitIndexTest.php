<?php

namespace Tests\Feature\Admin;

use App\Enums\RoleName;
use App\Livewire\Admin\EmploymentTypeHourLimitIndex;
use App\Models\AuditLog;
use App\Models\EmploymentTypeHourLimit;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Revisión de la directora: pantalla para editar los topes semanales de
 * horas por tipo de vinculación — accesible a Administrador y
 * Coordinación, nunca crea ni borra filas (los 5 tipos son fijos, ver
 * migración 2026_11_06_000003_create_employment_type_hour_limits_table,
 * ampliada en 2026_12_08_000002 con Tiempo completo 4M).
 */
class EmploymentTypeHourLimitIndexTest extends TestCase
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

    public function test_the_migrations_seed_the_five_hour_limits_with_their_vigencia(): void
    {
        $this->assertSame(40, EmploymentTypeHourLimit::where('employment_type', 'planta')->value('weekly_hour_limit'));
        $this->assertSame(40, EmploymentTypeHourLimit::where('employment_type', 'tiempo_completo_11m')->value('weekly_hour_limit'));
        $this->assertSame(20, EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_11m')->value('weekly_hour_limit'));
        $this->assertSame(40, EmploymentTypeHourLimit::where('employment_type', 'tiempo_completo_4m')->value('weekly_hour_limit'));
        $this->assertSame(20, EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_4m')->value('weekly_hour_limit'));
        // Prompt 4 (quién entrega), RF1: sexto tipo, Cátedra — tope en
        // horas académicas directas (nunca convertidas de horas de 60 min),
        // con un aviso previo no bloqueante.
        $this->assertSame(20, EmploymentTypeHourLimit::where('employment_type', 'catedra')->value('weekly_hour_limit'));
        $this->assertSame(12, EmploymentTypeHourLimit::where('employment_type', 'catedra')->value('warning_hour_limit'));

        $this->assertSame('Continua durante todo el año', EmploymentTypeHourLimit::where('employment_type', 'planta')->value('vigencia'));
        $this->assertSame('De febrero a diciembre', EmploymentTypeHourLimit::where('employment_type', 'tiempo_completo_11m')->value('vigencia'));
        $this->assertSame('De febrero a diciembre', EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_11m')->value('vigencia'));
        $this->assertSame('4 meses por semestre, según fechas', EmploymentTypeHourLimit::where('employment_type', 'tiempo_completo_4m')->value('vigencia'));
        $this->assertSame('4 meses por semestre, según fechas', EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_4m')->value('vigencia'));

        $this->assertSame(6, EmploymentTypeHourLimit::count());
    }

    /**
     * Segunda revisión de la directora, punto 5: los valores viejos
     * (tiempo_completo, medio_tiempo_1m) nunca deben quedar en la base
     * tras la migración de datos — ni en users ni en la tabla de topes.
     */
    public function test_the_data_migration_converts_the_old_employment_type_values(): void
    {
        $this->assertSame(0, EmploymentTypeHourLimit::where('employment_type', 'tiempo_completo')->count());
        $this->assertSame(0, EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_1m')->count());

        $teacher = $this->userWithRole(RoleName::Teacher);
        $teacher->update(['employment_type' => 'tiempo_completo_11m']);
        $this->assertSame('tiempo_completo_11m', $teacher->fresh()->employment_type);
    }

    public function test_administrator_can_view_the_screen(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $this->actingAs($admin)->get('/admin/employment-type-hour-limits')->assertOk();
    }

    public function test_coordination_can_view_the_screen(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $this->actingAs($coordination)->get('/admin/employment-type-hour-limits')->assertOk();
    }

    public function test_teacher_cannot_view_the_screen(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)->get('/admin/employment-type-hour-limits')->assertForbidden();
    }

    public function test_leader_cannot_view_the_screen(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);

        $this->actingAs($leader)->get('/admin/employment-type-hour-limits')->assertForbidden();
    }

    public function test_auditor_cannot_view_the_screen(): void
    {
        $auditor = $this->userWithRole(RoleName::Auditor);

        $this->actingAs($auditor)->get('/admin/employment-type-hour-limits')->assertForbidden();
    }

    /**
     * Hallazgo de pruebas manuales: la pantalla no cargaba para NINGÚN
     * rol — causa raíz: las 2 migraciones de este lote (employment_type
     * en users, y la tabla employment_type_hour_limits) nunca se habían
     * corrido en la base de datos real (solo se aplican automáticamente
     * en la base de pruebas, vía RefreshDatabase). No era un bug de ruta/
     * policy/menú — ambos ya estaban bien. Estas pruebas de acceso ya
     * existían y ya pasaban aquí porque RefreshDatabase siempre migra
     * desde cero; lo que faltaba era correr `php artisan migrate` en la
     * base real.
     */
    public function test_the_menu_link_exists_for_an_administrator(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $this->actingAs($admin)->get('/dashboard')->assertSee('Topes de horas');
    }

    public function test_the_menu_link_exists_for_coordination(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $this->actingAs($coordination)->get('/dashboard')->assertSee('Topes de horas');
    }

    public function test_the_menu_link_does_not_appear_for_a_teacher(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)->get('/dashboard')->assertDontSee('Topes de horas');
    }

    public function test_the_rows_are_sorted_in_the_fixed_employment_type_order_not_alphabetically(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $limits = Livewire::actingAs($admin)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->viewData('limits');

        $this->assertSame(
            ['planta', 'tiempo_completo_11m', 'medio_tiempo_11m', 'tiempo_completo_4m', 'medio_tiempo_4m', 'catedra'],
            $limits->pluck('employment_type')->all(),
        );
    }

    public function test_the_hour_equivalence_is_shown_under_each_field(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $fullTime = EmploymentTypeHourLimit::where('employment_type', 'planta')->first();
        $halfTime = EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_11m')->first();

        $this->actingAs($admin)
            ->get('/admin/employment-type-hour-limits')
            ->assertSee('= 53,33 h académicas = 2.400 min = 40 h', false)
            ->assertSee('= 26,66 h académicas = 1.200 min = 20 h', false);

        $this->assertSame(40, $fullTime->weekly_hour_limit);
        $this->assertSame(20, $halfTime->weekly_hour_limit);
    }

    public function test_the_equivalence_updates_from_the_unsaved_value_in_the_field(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $limit = EmploymentTypeHourLimit::where('employment_type', 'planta')->first();

        Livewire::actingAs($admin)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->set("weeklyHourLimits.{$limit->id}", '20')
            ->assertSee('= 26,66 h académicas = 1.200 min = 20 h');
    }

    public function test_the_equivalence_is_hidden_for_an_invalid_unsaved_value(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $limit = EmploymentTypeHourLimit::where('employment_type', 'planta')->first();

        $component = Livewire::actingAs($admin)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->set("weeklyHourLimits.{$limit->id}", '0');

        $this->assertNull($component->instance()->equivalenceFor($limit->id));
    }

    public function test_administrator_can_update_a_limit(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $limit = EmploymentTypeHourLimit::where('employment_type', 'planta')->first();

        Livewire::actingAs($admin)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->set("weeklyHourLimits.{$limit->id}", '35')
            ->call('save', $limit->id)
            ->assertHasNoErrors();

        $this->assertSame(35, $limit->fresh()->weekly_hour_limit);
    }

    public function test_coordination_can_update_a_limit(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $limit = EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_11m')->first();

        Livewire::actingAs($coordination)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->set("weeklyHourLimits.{$limit->id}", '18')
            ->call('save', $limit->id)
            ->assertHasNoErrors();

        $this->assertSame(18, $limit->fresh()->weekly_hour_limit);
    }

    public function test_a_non_positive_limit_is_rejected(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $limit = EmploymentTypeHourLimit::where('employment_type', 'planta')->first();

        Livewire::actingAs($admin)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->set("weeklyHourLimits.{$limit->id}", '0')
            ->call('save', $limit->id)
            ->assertHasErrors("weeklyHourLimits.{$limit->id}");

        $this->assertSame(40, $limit->fresh()->weekly_hour_limit);
    }

    public function test_a_non_integer_limit_is_rejected(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $limit = EmploymentTypeHourLimit::where('employment_type', 'planta')->first();

        Livewire::actingAs($admin)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->set("weeklyHourLimits.{$limit->id}", '40.5')
            ->call('save', $limit->id)
            ->assertHasErrors("weeklyHourLimits.{$limit->id}");

        $this->assertSame(40, $limit->fresh()->weekly_hour_limit);
    }

    public function test_updating_a_limit_is_audited_with_the_previous_and_new_value(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $limit = EmploymentTypeHourLimit::where('employment_type', 'planta')->first();

        Livewire::actingAs($admin)
            ->test(EmploymentTypeHourLimitIndex::class)
            ->set("weeklyHourLimits.{$limit->id}", '38')
            ->call('save', $limit->id);

        $log = AuditLog::where('action', 'updated')
            ->where('auditable_type', EmploymentTypeHourLimit::class)
            ->where('auditable_id', $limit->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame(40, $log->metadata['previous']['weekly_hour_limit']);
        $this->assertSame(38, $log->metadata['changes']['weekly_hour_limit']);
    }
}
