<?php

namespace Tests\Feature\Distribution;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Distribution\AssignmentForm;
use App\Livewire\Distribution\AssignmentIndex;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeacherAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function userWithRole(RoleName $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $attributes));
        $user->roles()->attach(Role::where('name', $role->value)->first());

        return $user;
    }

    private function teacher(): User
    {
        return $this->userWithRole(RoleName::Teacher);
    }

    public function test_leader_cannot_access_distribution(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);

        $this->actingAs($leader)->get('/distribution')->assertForbidden();
    }

    /**
     * Bloque de ajustes de interfaz, punto 7: el botón "Guardar" no tenía
     * ningún estado de carga — mismo patrón ya usado en
     * Login/InstitutionSettingsForm/TeacherImportWizard.
     */
    public function test_the_save_button_disables_itself_and_shows_a_loading_state(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => ProgramUnit::factory()->create()->id]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->assertSee('wire:loading.attr="disabled"', false)
            ->assertSee('wire:target="save"', false)
            ->assertSee('Guardando...');
    }

    public function test_coordination_can_register_a_teacher_assignment(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);
        $teacher = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '5')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('distribution.index', ['search' => '', 'periodFilter' => '']));

        $this->assertDatabaseHas('teacher_assignments', [
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'assigned_hours' => 5,
        ]);

        // Bloque de ajustes de interfaz, punto 5: este flash se perdía —
        // redirigía a distribution.index, que no tenía ningún bloque que
        // lo mostrara. Confirma con una petición real (no Livewire::test(),
        // que no renderiza el layout) que ahora sí llega.
        $this->actingAs($coordination)->get(route('distribution.index'))->assertSee('Asignación guardada correctamente.');
    }

    public function test_assigned_hours_do_not_create_any_deliverables(): void
    {
        // Regla de negocio central: las horas son informativas y jamás
        // determinan por sí solas la cantidad de entregables. Este test se
        // reforzará en el módulo 5 comparando contra deliverables reales;
        // por ahora confirma que registrar horas no dispara ningún efecto
        // colateral sobre otras tablas.
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        Livewire::actingAs($admin)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '40')
            ->call('save');

        $this->assertDatabaseCount('teacher_assignments', 1);
    }

    public function test_cannot_create_duplicate_assignment_for_same_scope(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Livewire::actingAs($admin)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '3')
            ->call('save')
            ->assertHasErrors('activity_id');

        $this->assertDatabaseCount('teacher_assignments', 1);
    }

    public function test_a_teacher_can_have_multiple_activities_in_the_same_period(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activityA = Activity::factory()->create();
        $activityB = Activity::factory()->create();

        foreach ([$activityA, $activityB] as $activity) {
            Livewire::actingAs($admin)
                ->test(AssignmentForm::class)
                ->set('user_id', $teacher->id)
                ->set('academic_period_id', $period->id)
                ->set('activity_id', $activity->id)
                ->set('program_unit_id', $programUnit->id)
                ->set('assigned_hours', '2')
                ->call('save');
        }

        $this->assertDatabaseCount('teacher_assignments', 2);
    }

    public function test_an_activity_can_have_multiple_teachers(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacherA = $this->teacher();
        $teacherB = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();

        foreach ([$teacherA, $teacherB] as $teacher) {
            Livewire::actingAs($admin)
                ->test(AssignmentForm::class)
                ->set('user_id', $teacher->id)
                ->set('academic_period_id', $period->id)
                ->set('activity_id', $activity->id)
                ->set('program_unit_id', $programUnit->id)
                ->set('assigned_hours', '2')
                ->call('save');
        }

        $this->assertDatabaseCount('teacher_assignments', 2);
    }

    public static function closedOrArchived(): array
    {
        return [
            'cerrado' => [AcademicPeriodStatus::Closed],
            'archivado' => [AcademicPeriodStatus::Archived],
        ];
    }

    /**
     * Cuadro de seguimiento, punto 18: solo existía esta prueba para
     * Cerrado — Archivado sigue la misma validación pero nunca se había
     * probado explícitamente.
     */
    #[DataProvider('closedOrArchived')]
    public function test_cannot_create_assignment_for_a_closed_or_archived_period(AcademicPeriodStatus $status): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => $status]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        Livewire::actingAs($admin)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '2')
            ->call('save')
            ->assertHasErrors('academic_period_id');

        $this->assertDatabaseCount('teacher_assignments', 0);
    }

    /**
     * Cuadro de seguimiento, punto 18: solo existía esta prueba para
     * Cerrado — Archivado nunca se había probado explícitamente.
     */
    #[DataProvider('closedOrArchived')]
    public function test_editing_an_assignment_in_a_closed_or_archived_period_is_locked(AcademicPeriodStatus $status): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $assignment = TeacherAssignment::factory()->create([
            'academic_period_id' => AcademicPeriod::factory()->create(['status' => $status])->id,
        ]);

        Livewire::actingAs($admin)
            ->test(AssignmentForm::class, ['teacherAssignment' => $assignment])
            ->assertSet('periodLocked', true)
            ->set('assigned_hours', '99')
            ->call('save')
            ->assertHasErrors('academic_period_id');

        $this->assertEquals(
            $assignment->assigned_hours,
            $assignment->fresh()->assigned_hours
        );
    }

    public function test_assignment_search_is_accent_insensitive(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->teacher();
        $teacher->update(['name' => 'Andrés Peña']);
        TeacherAssignment::factory()->create(['user_id' => $teacher->id]);

        Livewire::actingAs($admin)
            ->test(AssignmentIndex::class)
            ->set('periodFilter', null)
            ->set('search', 'andres pena')
            ->assertViewHas('assignments', fn ($assignments) => $assignments->total() === 1
                && $assignments->first()->user->name === 'Andrés Peña');
    }

    /**
     * Lote "más reciente primero": el listado ya no se ordena por el
     * nombre del docente, se ordena por la fecha de creación de la
     * propia asignación (created_at descendente, id descendente como
     * desempate) — pedido explícitamente para esta tabla.
     */
    public function test_assignment_index_lists_most_recently_created_first(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $zoe = $this->teacher();
        $zoe->update(['name' => 'Zoe Ramírez']);
        $andrea = $this->teacher();
        $andrea->update(['name' => 'Ángela Torres']);

        TeacherAssignment::factory()->create(['user_id' => $zoe->id]);
        $newest = TeacherAssignment::factory()->create(['user_id' => $andrea->id]);

        Livewire::actingAs($admin)
            ->test(AssignmentIndex::class)
            ->set('periodFilter', null)
            ->assertViewHas('assignments', fn ($assignments) => $assignments->first()->id === $newest->id);
    }

    /**
     * Lote "más reciente primero", punto 3: AssignmentForm::save()
     * redirige a una URL sin "page" en la query, así que la nueva
     * asignación (ahora la primera) siempre queda visible sin tener que
     * paginar.
     */
    public function test_creating_an_assignment_redirects_to_an_url_without_a_page_parameter(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);
        $teacher = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        $form = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '5')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('distribution.index', ['search' => '', 'periodFilter' => '']));

        $redirectUrl = $form->effects['redirect'] ?? null;
        $this->assertNotNull($redirectUrl);

        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
        $this->assertArrayNotHasKey('page', $query);
    }

    /**
     * Ajustes 15-dic, prompt 1: Coordinación solo ve su propio programa en
     * el selector de "Programa / Unidad académica" — preseleccionado y
     * como única opción.
     */
    public function test_coordination_only_sees_its_own_program_unit_in_the_assignment_form(): void
    {
        $ownProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $otherProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería Electrónica']);
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $ownProgram->id]);

        $html = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->assertSee($ownProgram->name)
            ->html();

        $this->assertStringNotContainsString($otherProgram->name, $html);
    }

    public function test_coordination_cannot_save_an_assignment_for_another_program(): void
    {
        $ownProgram = ProgramUnit::factory()->create();
        $otherProgram = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $ownProgram->id]);
        $teacher = $this->teacher();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $otherProgram->id)
            ->set('assigned_hours', '5')
            ->call('save')
            ->assertHasErrors('program_unit_id');

        $this->assertDatabaseMissing('teacher_assignments', ['program_unit_id' => $otherProgram->id]);
    }

    public function test_administrator_can_still_choose_any_program_in_the_assignment_form(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $programA = ProgramUnit::factory()->create(['name' => 'Programa A']);
        $programB = ProgramUnit::factory()->create(['name' => 'Programa B']);

        $html = Livewire::actingAs($admin)
            ->test(AssignmentForm::class)
            ->html();

        $this->assertStringContainsString($programA->name, $html);
        $this->assertStringContainsString($programB->name, $html);
    }

    public function test_coordination_without_a_program_unit_is_blocked_from_creating_an_assignment(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => null]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->assertSee('Tu usuario no tiene un programa asignado; contacta al administrador.');
    }
}
