<?php

namespace Tests\Feature\Leaderships;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Leaderships\LeadershipForm;
use App\Livewire\Leaderships\LeadershipIndex;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Notifications\Leadership\LeadershipAssignedNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeadershipTest extends TestCase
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

    public function test_teacher_cannot_manage_leaderships(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)->get('/leaderships')->assertForbidden();
    }

    /**
     * Bloque de ajustes de interfaz, punto 7: el botón "Guardar" no tenía
     * ningún estado de carga — mismo patrón ya usado en
     * Login/InstitutionSettingsForm/TeacherImportWizard.
     */
    public function test_the_save_button_disables_itself_and_shows_a_loading_state(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->assertSee('wire:loading.attr="disabled"', false)
            ->assertSee('wire:target="save"', false)
            ->assertSee('Guardando...');
    }

    /**
     * Cuadro de seguimiento, punto 23: ningún campo tenía <label for> ni
     * aria-describedby/aria-invalid. Confirma el cableado mínimo sobre un
     * campo de muestra (el resto del formulario sigue el mismo patrón).
     */
    public function test_the_leader_field_has_an_accessible_label_and_error_wiring(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $html = Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->call('save')
            ->assertHasErrors('user_id')
            ->html();

        $this->assertStringContainsString('for="user_id"', $html);
        $this->assertStringContainsString('id="user_id"', $html);
        $this->assertStringContainsString('aria-describedby="user_id-error"', $html);
        $this->assertStringContainsString('role="alert"', $html);
    }

    public function test_administrator_can_assign_a_leadership_over_a_whole_program_unit(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('activity_id', null)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('leaderships.index', ['search' => '', 'periodFilter' => '']));

        $this->assertDatabaseHas('leaderships', [
            'user_id' => $leader->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
        ]);

        // Bloque de ajustes de interfaz, punto 5: este flash se perdía —
        // redirigía a leaderships.index, que no tenía ningún bloque que lo
        // mostrara. Confirma con una petición real (no Livewire::test(),
        // que no renderiza el layout) que ahora sí llega.
        $this->actingAs($admin)->get(route('leaderships.index'))->assertSee('Liderazgo guardado correctamente.');
    }

    /**
     * Antes, asignar un liderazgo no avisaba nada al líder — se enteraba
     * solo si entraba a la aplicación y veía que ya tenía algo en su
     * panel o en su bandeja de revisión.
     */
    public function test_assigning_a_leadership_notifies_the_new_leader(): void
    {
        Notification::fake();

        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('activity_id', null)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        Notification::assertSentTo($leader, LeadershipAssignedNotification::class);
    }

    /**
     * Editar un liderazgo ya existente (ej. solo extender su fecha de
     * fin) no debe volver a notificar — la notificación es solo para la
     * asignación nueva, nunca para cada ajuste posterior.
     */
    public function test_editing_an_existing_leadership_does_not_renotify(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        $leadership = Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Notification::fake();

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class, ['leadership' => $leadership])
            ->set('ends_at', now()->addMonth()->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        Notification::assertNotSentTo($leader, LeadershipAssignedNotification::class);
    }

    public function test_leadership_assigned_notification_is_queued(): void
    {
        $this->assertTrue(is_subclass_of(LeadershipAssignedNotification::class, ShouldQueue::class));
    }

    /**
     * Ajustes 15-dic, prompt 4: mismo usuario + mismo ámbito (programa +
     * actividad-o-todo-el-programa + periodo) con vigencias que se
     * traslapan — no se crea nada, error claro en user_id.
     */
    public function test_cannot_designate_a_duplicate_overlapping_leadership(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('activity_id', null)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasErrors('user_id');

        $this->assertDatabaseCount('leaderships', 1);
    }

    /**
     * Mismo usuario y mismo ámbito, pero SIN traslape real (el anterior ya
     * terminó antes de que empiece el nuevo) — debe poder crearse.
     */
    public function test_designating_a_non_overlapping_leadership_for_the_same_user_and_scope_succeeds(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subMonth(),
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('activity_id', null)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('leaderships', 2);
    }

    /**
     * Editar un liderazgo ya existente (ej. extender su fecha de fin) no
     * debe chocar consigo mismo en la comparación de duplicados.
     */
    public function test_editing_a_leaderships_own_dates_does_not_trigger_the_duplicate_check_against_itself(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        $leadership = Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class, ['leadership' => $leadership])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('leaderships', 1);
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
    public function test_cannot_create_leadership_for_a_closed_or_archived_period(AcademicPeriodStatus $status): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => $status]);
        $programUnit = ProgramUnit::factory()->create();

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasErrors('academic_period_id');

        $this->assertDatabaseCount('leaderships', 0);
    }

    /**
     * Cuadro de seguimiento, punto 18: ninguna prueba cubría editar un
     * liderazgo ya existente de un periodo Cerrado/Archivado — $periodLocked
     * ya lo bloquea (LeadershipForm::mount()/save()), sin cobertura.
     */
    #[DataProvider('closedOrArchived')]
    public function test_editing_a_leadership_in_a_closed_or_archived_period_is_locked(AcademicPeriodStatus $status): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leadership = Leadership::factory()->create([
            'academic_period_id' => AcademicPeriod::factory()->create(['status' => $status])->id,
            'ends_at' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class, ['leadership' => $leadership])
            ->assertSet('periodLocked', true)
            ->set('ends_at', now()->toDateString())
            ->call('save')
            ->assertHasErrors('academic_period_id');

        $this->assertNull($leadership->fresh()->ends_at);
    }

    public function test_ending_a_leadership_sets_end_date_without_deleting_it(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leadership = Leadership::factory()->create(['ends_at' => null]);

        Livewire::actingAs($admin)
            ->test(LeadershipIndex::class)
            ->call('endNow', $leadership);

        $leadership->refresh();
        $this->assertNotNull($leadership->ends_at);
        $this->assertDatabaseCount('leaderships', 1);
    }

    public function test_leader_with_whole_program_scope_can_lead_any_activity_in_it(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $assignment = TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ]);

        $this->assertTrue($leader->canLeadAssignment($assignment));
    }

    public function test_leader_with_narrow_activity_scope_cannot_lead_a_different_activity(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $scopedActivity = Activity::factory()->create();
        $otherActivity = Activity::factory()->create();

        $assignment = TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => $otherActivity->id,
        ]);

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => $scopedActivity->id,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ]);

        $this->assertFalse($leader->canLeadAssignment($assignment));
    }

    public function test_leader_cannot_see_assignments_outside_their_program_unit(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create();
        $ownProgramUnit = ProgramUnit::factory()->create();
        $otherProgramUnit = ProgramUnit::factory()->create();

        $assignment = TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'program_unit_id' => $otherProgramUnit->id,
        ]);

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $ownProgramUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ]);

        $this->assertFalse($leader->canLeadAssignment($assignment));
    }

    public function test_expired_leadership_no_longer_grants_access(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        $assignment = TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subMonth(),
        ]);

        $this->assertFalse($leader->canLeadAssignment($assignment));
    }

    public function test_leadership_search_is_accent_insensitive(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $leader->update(['name' => 'Andrés Peña']);
        Leadership::factory()->create(['user_id' => $leader->id]);

        Livewire::actingAs($admin)
            ->test(LeadershipIndex::class)
            ->set('periodFilter', null)
            ->set('search', 'andres pena')
            ->assertViewHas('leaderships', fn ($leaderships) => $leaderships->total() === 1
                && $leaderships->first()->user->name === 'Andrés Peña');
    }

    /**
     * Lote "más reciente primero": el listado ya no se ordena por el
     * nombre del líder ni por starts_at, se ordena por la fecha de
     * creación del propio liderazgo (created_at descendente, id
     * descendente como desempate) — pedido explícitamente para esta
     * tabla.
     */
    public function test_leadership_index_lists_most_recently_created_first(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $zoe = $this->userWithRole(RoleName::Leader);
        $zoe->update(['name' => 'Zoe Ramírez']);
        $angela = $this->userWithRole(RoleName::Leader);
        $angela->update(['name' => 'Ángela Torres']);

        Leadership::factory()->create(['user_id' => $zoe->id]);
        $newest = Leadership::factory()->create(['user_id' => $angela->id]);

        Livewire::actingAs($admin)
            ->test(LeadershipIndex::class)
            ->set('periodFilter', null)
            ->assertViewHas('leaderships', fn ($leaderships) => $leaderships->first()->id === $newest->id);
    }

    /**
     * Lote "más reciente primero", punto 3: LeadershipForm::save()
     * redirige a una URL sin "page" en la query, así que el nuevo
     * liderazgo (ahora el primero) siempre queda visible sin tener que
     * paginar.
     */
    public function test_creating_a_leadership_redirects_to_an_url_without_a_page_parameter(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        $form = Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('activity_id', null)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('leaderships.index', ['search' => '', 'periodFilter' => '']));

        $redirectUrl = $form->effects['redirect'] ?? null;
        $this->assertNotNull($redirectUrl);

        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
        $this->assertArrayNotHasKey('page', $query);
    }

    /**
     * Ajustes 15-dic, prompt 1: Coordinación solo ve su propio programa en
     * el selector — preseleccionado y como única opción.
     */
    public function test_coordination_only_sees_its_own_program_unit_in_the_form(): void
    {
        $ownProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $otherProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería Electrónica']);
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $ownProgram->id]);

        $html = Livewire::actingAs($coordination)
            ->test(LeadershipForm::class)
            ->assertSee($ownProgram->name)
            ->html();

        $this->assertStringNotContainsString($otherProgram->name, $html);
    }

    public function test_coordination_cannot_save_a_leadership_for_another_program(): void
    {
        $ownProgram = ProgramUnit::factory()->create();
        $otherProgram = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $ownProgram->id]);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        Livewire::actingAs($coordination)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $otherProgram->id)
            ->set('activity_id', null)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasErrors('program_unit_id');

        $this->assertDatabaseMissing('leaderships', ['program_unit_id' => $otherProgram->id]);
    }

    public function test_administrator_can_still_choose_any_program_in_the_leadership_form(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $programA = ProgramUnit::factory()->create(['name' => 'Programa A']);
        $programB = ProgramUnit::factory()->create(['name' => 'Programa B']);

        $html = Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->html();

        $this->assertStringContainsString($programA->name, $html);
        $this->assertStringContainsString($programB->name, $html);
    }

    public function test_coordination_without_a_program_unit_is_blocked_from_creating_a_leadership(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => null]);

        Livewire::actingAs($coordination)
            ->test(LeadershipForm::class)
            ->assertSee('Tu usuario no tiene un programa asignado; contacta al administrador.');
    }

    public function test_coordination_cannot_edit_a_leadership_from_another_program(): void
    {
        $ownProgram = ProgramUnit::factory()->create();
        $otherProgram = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $ownProgram->id]);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        $leadership = Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $otherProgram->id,
            'activity_id' => null,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        $this->actingAs($coordination)->get("/leaderships/{$leadership->id}/edit")->assertForbidden();
    }
}
