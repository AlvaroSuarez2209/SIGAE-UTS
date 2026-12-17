<?php

namespace Tests\Feature\Deliverables;

use App\Enums\AcademicPeriodStatus;
use App\Enums\DeliverableEmploymentRuleType;
use App\Enums\DeliverableStatus;
use App\Enums\EmploymentType;
use App\Enums\EvidenceType;
use App\Enums\PeriodicityType;
use App\Enums\RoleName;
use App\Livewire\Deliverables\DeliverableForm;
use App\Livewire\Deliverables\TemplateForm;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\CrossCuttingCommitment;
use App\Models\Deliverable;
use App\Models\DeliverableReferenceFile;
use App\Models\DeliverableTemplate;
use App\Models\Evidence;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Notifications\Evidence\EvidenceAssignedNotification;
use App\Services\CatalogDependencyChecker;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeliverableTest extends TestCase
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

    private function teacher(array $attributes = []): User
    {
        return $this->userWithRole(RoleName::Teacher, array_merge(['employment_type' => 'planta'], $attributes));
    }

    private function baseFormState(): array
    {
        return [
            'name' => 'Entregable de prueba',
            'periodicity_type' => 'single',
            'opens_at' => now()->toDateTimeString(),
            'due_at' => now()->addWeek()->toDateTimeString(),
            'allowed_evidence_types' => [EvidenceType::File->value],
        ];
    }

    public function test_teacher_cannot_manage_deliverables(): void
    {
        $teacher = $this->teacher();

        $this->actingAs($teacher)->get('/deliverables')->assertForbidden();
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): el líder ya
     * puede ENTRAR a la pantalla (ve todas las plantillas, aunque no sean
     * suyas), pero sin un liderazgo vigente no puede crear ninguna — ver
     * DeliverableTemplatePolicy::create() y LeaderDeliverableScopeTest para
     * la cobertura completa del ámbito del líder.
     */
    public function test_leader_without_vigente_leadership_can_view_templates_but_not_create(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);

        $this->actingAs($leader)->get('/deliverable-templates')->assertOk();
        $this->actingAs($leader)->get('/deliverable-templates/create')->assertForbidden();
    }

    public function test_can_create_a_deliverable_scoped_to_an_activity(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('deliverables', [
            'name' => 'Entregable de prueba',
            'activity_id' => $activity->id,
            'cross_cutting_commitment_id' => null,
        ]);
    }

    /**
     * Antes, publicar un entregable no avisaba nada al docente — se
     * enteraba solo si entraba a "Mis entregables" por su cuenta.
     */
    public function test_publishing_a_deliverable_notifies_each_new_recipient(): void
    {
        Notification::fake();

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $assignment = TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $teacher = $assignment->user;

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasNoErrors();

        Notification::assertSentTo($teacher, EvidenceAssignedNotification::class);
    }

    /**
     * Re-guardar un entregable ya publicado (ej. Coordinación solo
     * corrige la fecha límite) no debe volver a notificar a nadie que ya
     * era destinatario — `ensureEvidencesForRecipients()` usa
     * `firstOrCreate()`, así que su Evidence ya existe y no es "nueva".
     */
    public function test_resaving_a_published_deliverable_does_not_renotify_existing_recipients(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $assignment = TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $teacher = $assignment->user;

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->first();

        Notification::fake();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->set('due_at', now()->addWeeks(2)->toDateTimeString())
            ->call('save')
            ->assertHasNoErrors();

        Notification::assertNotSentTo($teacher, EvidenceAssignedNotification::class);
    }

    /**
     * Agregar a alguien nuevo como destinatario de un entregable ya
     * publicado sí debe notificarlo a él — pero no a quienes ya eran
     * destinatarios desde antes.
     */
    public function test_adding_a_new_recipient_to_a_published_deliverable_notifies_only_the_new_one(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $firstAssignment = TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $firstTeacher = $firstAssignment->user;

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$firstTeacher->id])
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->first();

        $secondAssignment = TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $secondTeacher = $secondAssignment->user;

        Notification::fake();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->set('recipient_ids', [$firstTeacher->id, $secondTeacher->id])
            ->call('save')
            ->assertHasNoErrors();

        Notification::assertSentTo($secondTeacher, EvidenceAssignedNotification::class);
        Notification::assertNotSentTo($firstTeacher, EvidenceAssignedNotification::class);
    }

    public function test_can_create_a_cross_cutting_deliverable_without_an_activity(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $commitment = CrossCuttingCommitment::factory()->create();
        $this->teacher();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'cross_cutting')
            ->set('cross_cutting_commitment_id', $commitment->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('deliverables', [
            'name' => 'Entregable de prueba',
            'activity_id' => null,
            'cross_cutting_commitment_id' => $commitment->id,
        ]);
    }

    public function test_cannot_leave_the_activity_unselected_when_scope_is_activity(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasErrors('activity_id');

        $this->assertDatabaseCount('deliverables', 0);
    }

    public function test_database_rejects_a_deliverable_with_both_an_activity_and_a_commitment(): void
    {
        // Defensa en profundidad: el CHECK constraint de la base de datos
        // debe rechazar esto incluso si algo se salta la validación de Livewire.
        $this->expectException(QueryException::class);

        Deliverable::factory()->create([
            'activity_id' => Activity::factory(),
            'cross_cutting_commitment_id' => CrossCuttingCommitment::factory(),
        ]);
    }

    public function test_database_rejects_a_deliverable_with_neither_scope(): void
    {
        $this->expectException(QueryException::class);

        Deliverable::factory()->create([
            'activity_id' => null,
            'cross_cutting_commitment_id' => null,
        ]);
    }

    public function test_deliverable_count_is_independent_from_assigned_hours(): void
    {
        // Regla de negocio central: una actividad de 5 horas puede tener
        // cualquier cantidad de entregables, nunca 5 "porque sí".
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'assigned_hours' => 5,
        ]);

        foreach (['Propuesta', 'Informe final'] as $name) {
            Livewire::actingAs($admin)
                ->test(DeliverableForm::class)
                ->set('academic_period_id', $period->id)
                ->set('scope_type', 'activity')
                ->set('activity_id', $activity->id)
                ->set($this->baseFormState())
                ->set('name', $name)
                ->call('save');
        }

        $this->assertDatabaseCount('deliverables', 2);
        $this->assertNotEquals(5, Deliverable::where('activity_id', $activity->id)->count());
    }

    public function test_recipient_mode_all_includes_every_teacher_currently_assigned_to_the_activity(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacherA = $this->teacher();
        $teacherB = $this->teacher();

        foreach ([$teacherA, $teacherB] as $teacher) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'activity_hours')
            ->call('save');

        $deliverable = Deliverable::firstOrFail();
        $this->assertEqualsCanonicalizing(
            [$teacherA->id, $teacherB->id],
            $deliverable->recipients->pluck('id')->all()
        );
    }

    /**
     * Segunda revisión de la directora, punto 5 (fase B): un docente 4M
     * cuya vinculación no se cruza con el rango opens_at..due_at del
     * entregable se excluye en silencio al resolver destinatarios — nunca
     * un error, simplemente no aparece como candidato.
     */
    public function test_a_four_month_teacher_outside_their_employment_dates_does_not_receive_the_deliverable(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        $teacher->update([
            'employment_type' => 'tiempo_completo_4m',
            'employment_starts_at' => '2026-02-01',
            'employment_ends_at' => '2026-05-31',
        ]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('opens_at', '2026-08-01 00:00:00')
            ->set('due_at', '2026-08-15 00:00:00')
            ->set('recipient_mode', 'activity_hours')
            ->call('save')
            ->assertHasErrors('recipient_ids');

        $this->assertDatabaseCount('deliverables', 0);
    }

    public function test_a_four_month_teacher_within_their_employment_dates_receives_the_deliverable(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        $teacher->update([
            'employment_type' => 'tiempo_completo_4m',
            'employment_starts_at' => '2026-02-01',
            'employment_ends_at' => '2026-05-31',
        ]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('opens_at', '2026-03-01 00:00:00')
            ->set('due_at', '2026-03-15 00:00:00')
            ->set('recipient_mode', 'activity_hours')
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::firstOrFail();
        $this->assertEqualsCanonicalizing([$teacher->id], $deliverable->recipients->pluck('id')->all());
    }

    /**
     * Un entregable "del intersemestral" solo puede llegar a docentes de
     * 11 meses — un 4M nunca lo recibe, sin importar sus fechas.
     */
    public function test_an_eleven_month_teacher_receives_an_intersemester_deliverable(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        $teacher->update(['employment_type' => 'tiempo_completo_11m']);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('is_intersemester', true)
            ->set('recipient_mode', 'activity_hours')
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::firstOrFail();
        $this->assertTrue($deliverable->is_intersemester);
        $this->assertEqualsCanonicalizing([$teacher->id], $deliverable->recipients->pluck('id')->all());
    }

    public function test_a_four_month_teacher_never_receives_an_intersemester_deliverable_even_within_their_dates(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        $teacher->update([
            'employment_type' => 'tiempo_completo_4m',
            'employment_starts_at' => '2026-02-01',
            'employment_ends_at' => '2026-05-31',
        ]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('opens_at', '2026-03-01 00:00:00')
            ->set('due_at', '2026-03-15 00:00:00')
            ->set('is_intersemester', true)
            ->set('recipient_mode', 'activity_hours')
            ->call('save')
            ->assertHasErrors('recipient_ids');

        $this->assertDatabaseCount('deliverables', 0);
    }

    public function test_the_intersemester_badge_is_shown_in_the_index_and_in_the_teacher_and_leader_detail_views(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        $teacher->update(['employment_type' => 'tiempo_completo_11m']);
        $programUnit = \App\Models\ProgramUnit::factory()->create();

        $assignment = TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('is_intersemester', true)
            ->set('recipient_mode', 'activity_hours')
            ->call('save');

        Livewire::actingAs($admin)
            ->test(\App\Livewire\Deliverables\DeliverableIndex::class)
            ->assertSee('Intersemestral');

        $evidence = Evidence::where('user_id', $teacher->id)->firstOrFail();

        Livewire::actingAs($teacher)
            ->test(\App\Livewire\Evidence\EvidenceWorkspace::class, ['evidence' => $evidence])
            ->assertSee('Intersemestral');

        $version = $evidence->startOrGetDraftVersion($teacher);
        $version->update(['description' => 'Contenido de prueba']);
        $evidence->submitCurrentVersion();

        $leader = $this->userWithRole(RoleName::Leader);
        \App\Models\Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'activity_id' => null,
            'program_unit_id' => $programUnit->id,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($leader)
            ->test(\App\Livewire\Reviews\ReviewShow::class, ['evidence' => $evidence->fresh()])
            ->assertSee('Intersemestral');
    }

    public function test_recipient_mode_subset_only_includes_selected_teachers(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacherA = $this->teacher();
        $teacherB = $this->teacher();

        foreach ([$teacherA, $teacherB] as $teacher) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacherA->id])
            ->call('save');

        $deliverable = Deliverable::firstOrFail();
        $this->assertEquals([$teacherA->id], $deliverable->recipients->pluck('id')->all());
    }

    public function test_subset_mode_requires_at_least_one_recipient(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [])
            ->call('save')
            ->assertHasErrors('recipient_ids');

        $this->assertDatabaseCount('deliverables', 0);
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
     * Cerrado — Archivado sigue exactamente el mismo
     * Rule::exists(...)->whereIn('status', ['planning', 'active']), pero
     * nunca se había probado explícitamente.
     */
    #[DataProvider('closedOrArchived')]
    public function test_cannot_create_a_deliverable_for_a_closed_or_archived_period(AcademicPeriodStatus $status): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => $status]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasErrors('academic_period_id');

        $this->assertDatabaseCount('deliverables', 0);
    }

    public function test_leaving_the_optional_closing_date_blank_does_not_error(): void
    {
        // Regresión: closes_at es opcional y llegaba como cadena vacía en
        // lugar de null, lo que Postgres rechazaba como timestamp inválido.
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('closes_at', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(Deliverable::firstOrFail()->closes_at);
    }

    public function test_loading_a_template_copies_its_plain_array_evidence_types_without_crashing(): void
    {
        // Regresión: DeliverableTemplate::allowed_evidence_types es un array
        // plano (cast 'array'), no una colección de enums; tratarlo como tal
        // (->map->value) lanzaba un error fatal al seleccionar la plantilla.
        $admin = $this->userWithRole(RoleName::Administrator);
        $template = DeliverableTemplate::factory()->create([
            'allowed_evidence_types' => [EvidenceType::File->value, EvidenceType::Text->value],
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->call('$refresh')
            ->assertSet('allowed_evidence_types', [EvidenceType::File->value, EvidenceType::Text->value])
            ->assertSet('name', $template->name);
    }

    /**
     * Cuadro de seguimiento, punto 18: solo existía esta prueba para
     * Cerrado — Archivado nunca se había probado explícitamente, aunque
     * $periodLocked ya lo incluye (in_array(..., ['closed', 'archived'])).
     */
    #[DataProvider('closedOrArchived')]
    public function test_editing_a_deliverable_in_a_closed_or_archived_period_is_locked(AcademicPeriodStatus $status): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => AcademicPeriod::factory()->create(['status' => $status])->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->assertSet('periodLocked', true)
            ->set('name', 'Nombre cambiado')
            ->call('save')
            ->assertHasErrors('academic_period_id');

        $this->assertNotEquals('Nombre cambiado', $deliverable->fresh()->name);
    }

    public function test_administrator_can_view_the_recipients_list(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $deliverable = Deliverable::factory()->create();
        Evidence::factory()->create(['deliverable_id' => $deliverable->id, 'user_id' => $teacher->id]);

        $this->actingAs($admin)
            ->get(route('deliverables.recipients', $deliverable))
            ->assertOk()
            ->assertSee($teacher->name);
    }

    public function test_teacher_cannot_view_the_recipients_list(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);
        $deliverable = Deliverable::factory()->create();

        $this->actingAs($teacher)
            ->get(route('deliverables.recipients', $deliverable))
            ->assertForbidden();
    }

    /**
     * Prioridad 5: conversión del formulario de creación en un wizard de 6
     * pasos, con borrador en memoria (nunca persistido a medias en BD) y
     * validación progresiva por paso. save() conserva exactamente el mismo
     * comportamiento de antes (todos los tests previos de esta clase lo
     * ejercitan sin pasar por el wizard), así que estos tests cubren
     * específicamente la navegación nueva: nextStep/previousStep/goToStep.
     */
    public function test_cannot_advance_past_step_one_without_its_required_fields(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->assertSet('step', 1)
            ->call('nextStep')
            // Ajustes 15-dic, prompt 5: 'activity_id' se mudó al paso 2
            // junto con 'name', así que el paso 1 ya no lo exige.
            ->assertHasErrors(['academic_period_id'])
            ->assertHasNoErrors('activity_id')
            ->assertSet('step', 1)
            ->assertSet('maxStepReached', 1);
    }

    public function test_advancing_through_each_step_only_requires_that_steps_own_fields(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        // El paso 2 ahora exige 'activity_id' (mudado desde el paso 1) y
        // 'name': sin ninguno de los dos no debe dejar avanzar al paso 3.
        $component->call('nextStep')
            ->assertHasErrors(['activity_id', 'name'])
            ->assertSet('step', 2);

        $component->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 4)
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 5)
            ->assertSet('maxStepReached', 5);
    }

    /**
     * Ampliación de la Prioridad 5 (revisión de la directora, punto 2): el
     * borrador permite avanzar y guardar sin destinatarios resueltos
     * todavía — esa exigencia se reserva para "Publicar" (save()), nunca
     * para la navegación del wizard.
     */
    public function test_advancing_past_step_five_never_requires_recipients(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('step', 5)
            ->set('maxStepReached', 5)
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [])
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 6);
    }

    /**
     * Revisión de la directora, punto 1: "subset" vacío sigue bloqueando
     * la publicación (comportamiento ya existente), pero ahora save()
     * también devuelve al usuario al paso 5 para que vea el error, ya que
     * el wizard pudo haber avanzado hasta el paso 6 sin pasar por ahí.
     */
    public function test_publishing_with_an_empty_subset_returns_to_step_five_with_the_error(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [])
            ->set('step', 6)
            ->set('maxStepReached', 6)
            ->call('save')
            ->assertHasErrors('recipient_ids')
            ->assertSet('step', 5);

        $this->assertDatabaseCount('deliverables', 0);
    }

    /**
     * Revisión de la directora, punto 1: antes de este cambio, modo "all"
     * sin ningún docente que cumpliera el ámbito (actividad sin
     * asignaciones) dejaba crear el entregable igual, huérfano — sin
     * destinatarios ni evidencia para nadie.
     */
    public function test_publishing_in_all_mode_with_zero_candidate_teachers_is_blocked(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'activity_hours')
            ->call('save')
            ->assertHasErrors('recipient_ids');

        $this->assertDatabaseCount('deliverables', 0);
    }

    /**
     * Ajuste de UX sobre el punto 1: el aviso informativo (amarillo, "no
     * hay ningún docente en este ámbito todavía") y el error de validación
     * (rojo, tras un intento de publicar fallido) no deben coexistir — el
     * rojo solo aparece después de intentar publicar, y desaparece en
     * cuanto la condición que lo causó se corrige, sin que haga falta otro
     * intento fallido de por medio.
     */
    public function test_recipient_error_clears_once_the_scope_resolves_to_a_teacher(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activityWithoutTeachers = Activity::factory()->create();
        $activityWithTeacher = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activityWithTeacher->id,
        ]);

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activityWithoutTeachers->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'activity_hours')
            ->assertHasNoErrors('recipient_ids');

        $component->call('save')->assertHasErrors('recipient_ids');

        $component->set('activity_id', $activityWithTeacher->id)
            ->assertHasNoErrors('recipient_ids')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('deliverables', 1);
    }

    /**
     * Revisión de la directora, punto 2: guardar como borrador no exige
     * destinatarios y no dispara ningún efecto real (sin sync, sin
     * evidencia creada) — el entregable existe en BD pero no es accionable
     * para ningún docente todavía.
     */
    /**
     * saveAsDraft() nunca crea evidencias (eso sigue siendo exclusivo de
     * save(), la publicación real) — pero, desde el punto 3 de la
     * revisión de perfil Coordinación, SÍ sincroniza la selección de
     * destinatarios resuelta (ver
     * test_saving_as_draft_preserves_the_recipient_selection_when_reopened()
     * para el bug concreto que esto corrige). Aquí no hay ningún docente
     * asignado a la actividad, así que el modo "all" de todas formas
     * resuelve a una lista vacía — distinto del caso de abajo, donde sí
     * hay alguien.
     */
    public function test_saving_as_draft_never_creates_evidence_even_with_recipients_resolved(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'activity_hours')
            ->call('saveAsDraft')
            ->assertHasNoErrors();

        $deliverable = Deliverable::firstOrFail();
        $this->assertEquals(DeliverableStatus::Draft, $deliverable->status);
        $this->assertCount(0, $deliverable->recipients);
        $this->assertDatabaseCount('evidences', 0);
    }

    /**
     * Reporte de la directora, punto 3: "seleccionar un docente
     * específico como destinatario, guardar el entregable como borrador
     * y reabrirlo: la selección se pierde, aunque aún no existan
     * evidencias". Causa exacta: saveAsDraft() nunca escribía
     * recipient_ids en deliverable_recipients (solo save(), la
     * publicación, lo hacía) — mount() siempre encontraba la tabla vacía
     * al reabrir, sin importar qué se hubiera seleccionado antes.
     */
    public function test_saving_as_draft_preserves_the_recipient_selection_when_reopened(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacher->id])
            ->call('saveAsDraft')
            ->assertHasNoErrors();

        $deliverable = Deliverable::firstOrFail();
        $this->assertEquals(DeliverableStatus::Draft, $deliverable->status);
        // Guardar como borrador conserva la selección, pero sigue sin
        // crear ninguna evidencia ni notificar a nadie — el entregable no
        // es visible para el docente todavía.
        $this->assertEquals([$teacher->id], $deliverable->recipients->pluck('id')->all());
        $this->assertDatabaseCount('evidences', 0);

        // Reabrir: mount() debe encontrar la selección ya guardada.
        $reopened = Livewire::actingAs($admin)->test(DeliverableForm::class, ['deliverable' => $deliverable->fresh()]);
        $reopened->assertSet('recipient_mode', 'specific');
        $reopened->assertSet('recipient_ids', [$teacher->id]);
    }

    /**
     * El modo "all" también debe sobrevivir a guardar-como-borrador y
     * reabrir — se guarda como el subconjunto que resolvía en ese
     * momento (mismo criterio que ya aplicaba save() al publicar).
     */
    public function test_saving_as_draft_preserves_the_recipient_selection_in_all_mode(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacherA = $this->teacher();
        $teacherB = $this->teacher();
        foreach ([$teacherA, $teacherB] as $t) {
            TeacherAssignment::factory()->create([
                'user_id' => $t->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'activity_hours')
            ->call('saveAsDraft')
            ->assertHasNoErrors();

        $deliverable = Deliverable::firstOrFail();
        $this->assertEqualsCanonicalizing([$teacherA->id, $teacherB->id], $deliverable->recipients->pluck('id')->all());
        $this->assertDatabaseCount('evidences', 0);
    }

    /**
     * Cuadro de seguimiento, punto 10: "que el docente seleccionado no se
     * pierda al cambiar el periodo o la actividad en el formulario".
     * Causa exacta: updatedActivityId() vaciaba recipient_ids por
     * completo ante CUALQUIER cambio de actividad, incluso cuando el
     * docente ya seleccionado seguía siendo un candidato válido en la
     * actividad nueva (ej. un docente asignado a dos actividades del
     * mismo periodo) — se perdía la selección sin ninguna razón real.
     */
    public function test_changing_the_activity_keeps_a_selected_teacher_who_is_still_a_valid_candidate(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activityA = Activity::factory()->create();
        $activityB = Activity::factory()->create();
        $teacher = $this->teacher();
        foreach ([$activityA, $activityB] as $activity) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activityA->id)
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacher->id]);

        $component->set('activity_id', $activityB->id)
            ->assertSet('recipient_ids', [$teacher->id]);
    }

    /**
     * Prompt 4 (quién entrega): "específicos" ya no deriva su candidatos
     * de la actividad (ver candidateTeachers() — solo el modo
     * 'activity_hours' consulta teacherAssignments; 'specific' usa
     * RecipientResolver::allActiveTeachers(), igual que 'all_active'),
     * justo el objetivo del prompt ("quién recibe no debe depender de en
     * qué actividad esté guardado el entregable"). Antes (punto 10, con
     * el viejo 'subset') cambiar de actividad sí quitaba a quien ya no
     * tuviera asignación ahí; ahora un docente activo elegido a mano se
     * mantiene aunque la actividad cambie y él no tenga horas en la
     * nueva.
     */
    public function test_changing_the_activity_keeps_a_specific_teacher_without_an_assignment_in_the_new_activity(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activityA = Activity::factory()->create();
        $activityB = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activityA->id,
        ]);

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activityA->id)
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacher->id]);

        // $teacher no tiene asignación en $activityB, pero sigue siendo un
        // docente activo elegible: el modo 'specific' no depende de la
        // actividad.
        $component->set('activity_id', $activityB->id)
            ->assertSet('recipient_ids', [$teacher->id]);
    }

    /**
     * Mismo criterio que el test anterior, visto por periodo: el modo
     * 'specific' tampoco deriva su pool de academic_period_id (ver
     * RecipientResolver::allActiveTeachers(), sin filtro de periodo), así
     * que cambiar de periodo no quita a un docente ya elegido a mano.
     */
    public function test_changing_the_period_keeps_a_specific_teacher_not_assigned_in_the_new_period(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $periodA = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $periodB = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Planning]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $periodA->id,
            'activity_id' => $activity->id,
        ]);

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $periodA->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacher->id]);

        // $teacher no tiene asignación en $periodB para esta misma
        // actividad, pero 'specific' no depende del periodo.
        $component->set('academic_period_id', $periodB->id)
            ->assertSet('recipient_ids', [$teacher->id]);
    }

    /**
     * Punto 10, caso simétrico que faltaba en la cobertura: si el docente
     * SÍ sigue asignado en el periodo nuevo, la selección debe
     * conservarse — nunca un vaciado incondicional por el simple hecho de
     * cambiar el periodo.
     */
    public function test_changing_the_period_keeps_a_selected_teacher_who_is_still_assigned_there(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $periodA = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $periodB = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Planning]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        foreach ([$periodA, $periodB] as $period) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $periodA->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacher->id]);

        $component->set('academic_period_id', $periodB->id)
            ->assertSet('recipient_ids', [$teacher->id]);
    }

    /**
     * Reabrir un borrador y cambiar la selección (quitar un docente,
     * agregar otro) debe reemplazarla, no sumarse a la anterior —
     * recipients()->sync(), no attach().
     */
    public function test_editing_a_reopened_draft_replaces_the_previous_recipient_selection(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacherA = $this->teacher();
        $teacherB = $this->teacher();
        foreach ([$teacherA, $teacherB] as $t) {
            TeacherAssignment::factory()->create([
                'user_id' => $t->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        $deliverable = Deliverable::factory()->draft()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);
        $deliverable->recipients()->sync([$teacherA->id]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacherB->id])
            ->call('saveAsDraft')
            ->assertHasNoErrors();

        $this->assertEquals([$teacherB->id], $deliverable->fresh()->recipients->pluck('id')->all());
        $this->assertDatabaseCount('evidences', 0);
    }

    /**
     * Publicar un borrador reabierto, sin volver a tocar el paso de
     * destinatarios, debe usar la selección ya conservada — no una lista
     * vacía.
     */
    public function test_publishing_a_reopened_draft_uses_its_preserved_recipient_selection(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'specific')
            ->set('recipient_ids', [$teacher->id])
            ->call('saveAsDraft')
            ->assertHasNoErrors();

        $deliverable = Deliverable::firstOrFail();

        // Reabre y publica sin volver a tocar recipient_ids/recipient_mode
        // — mount() debe haberlos restaurado ya.
        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable->fresh()])
            ->call('save')
            ->assertHasNoErrors();

        $deliverable->refresh();
        $this->assertEquals(DeliverableStatus::Published, $deliverable->status);
        $this->assertEquals([$teacher->id], $deliverable->recipients->pluck('id')->all());
        $this->assertDatabaseHas('evidences', ['deliverable_id' => $deliverable->id, 'user_id' => $teacher->id]);
    }

    /**
     * Efecto colateral deliberado de guardar destinatarios desde el
     * Borrador: Deliverable::isReferenceFileViewableBy() ya no puede
     * fiarse solo de "es destinatario" (ahora también cierto para un
     * Borrador) — debe exigir además que el entregable esté Publicado,
     * o un docente ya marcado como destinatario podría descargar el
     * archivo de referencia de algo que todavía no le es visible en
     * ninguna pantalla.
     */
    public function test_a_draft_recipients_reference_file_is_not_downloadable_before_publishing(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        $deliverable = Deliverable::factory()->draft()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);
        $deliverable->recipients()->sync([$teacher->id]);

        $this->assertFalse($deliverable->isReferenceFileViewableBy($teacher));
    }

    /**
     * Editar un borrador y publicarlo sí dispara los efectos reales en ese
     * momento — es la transición que lo activa.
     */
    public function test_publishing_an_existing_draft_triggers_recipient_sync_and_evidence_creation(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);
        $deliverable = Deliverable::factory()->draft()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->set('recipient_mode', 'activity_hours')
            ->call('save')
            ->assertHasNoErrors();

        $deliverable->refresh();
        $this->assertEquals(DeliverableStatus::Published, $deliverable->status);
        $this->assertEquals([$teacher->id], $deliverable->recipients->pluck('id')->all());
        $this->assertDatabaseHas('evidences', ['deliverable_id' => $deliverable->id, 'user_id' => $teacher->id]);
    }

    /**
     * Un entregable ya Publicado no vuelve a Borrador: saveAsDraft() no
     * debe tener ningún efecto sobre él (la transición es de un solo
     * sentido).
     */
    public function test_saving_as_draft_has_no_effect_on_an_already_published_deliverable(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active])->id,
            'name' => 'Nombre original',
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->set('name', 'Nombre cambiado')
            ->call('saveAsDraft');

        $deliverable->refresh();
        $this->assertEquals(DeliverableStatus::Published, $deliverable->status);
        $this->assertEquals('Nombre original', $deliverable->name);
    }

    /**
     * Un entregable en Borrador no cuenta como dependiente "activo" para
     * CatalogDependencyChecker — no es visible ni accionable todavía, así
     * que no debería bloquear desactivar su actividad.
     */
    public function test_a_draft_deliverable_does_not_block_deactivating_its_activity(): void
    {
        $activity = Activity::factory()->create(['is_active' => true]);
        $openPeriod = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        Deliverable::factory()->draft()->create(['activity_id' => $activity->id, 'academic_period_id' => $openPeriod->id]);

        $this->assertSame(0, CatalogDependencyChecker::openDeliverableCountForActivity($activity));
    }

    public function test_cannot_skip_ahead_to_a_step_not_yet_reached(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->assertSet('maxStepReached', 1)
            ->call('goToStep', 6)
            ->assertSet('step', 1);
    }

    public function test_editing_an_existing_deliverable_allows_jumping_to_any_step_immediately(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active])->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->assertSet('maxStepReached', 6)
            ->call('goToStep', 6)
            ->assertSet('step', 6)
            ->call('goToStep', 2)
            ->assertSet('step', 2);
    }

    public function test_completing_the_wizard_end_to_end_creates_the_deliverable_like_the_old_single_page_form(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $teacher = $this->teacher();
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->call('nextStep')->assertSet('step', 2)
            ->set($this->baseFormState())
            ->call('nextStep')->assertSet('step', 3)
            ->call('nextStep')->assertSet('step', 4)
            ->call('nextStep')->assertSet('step', 5)
            ->set('recipient_mode', 'activity_hours')
            ->call('nextStep')->assertSet('step', 6)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('deliverables.index', ['periodFilter' => '']));

        $deliverable = Deliverable::firstOrFail();
        $this->assertEquals('Entregable de prueba', $deliverable->name);
        $this->assertEquals([$teacher->id], $deliverable->recipients->pluck('id')->all());
        $this->assertDatabaseHas('evidences', ['deliverable_id' => $deliverable->id, 'user_id' => $teacher->id]);

        // Bloque de ajustes de interfaz, punto 5: este flash se perdía —
        // redirigía a deliverables.index, que no tenía ningún bloque que
        // lo mostrara. Confirma con una petición real (no Livewire::test(),
        // que no renderiza el layout) que ahora sí llega.
        $this->actingAs($admin)->get(route('deliverables.index'))->assertSee('Entregable guardado correctamente.');
    }

    /**
     * Bloque de ajustes de interfaz, punto 3: estos 8 campos ya tenían su
     * regla de validación en rulesForStep(), pero la plantilla no tenía
     * ningún @error() que la mostrara — una falla quedaba en el error bag
     * sin ningún indicio visible para quien llena el formulario. Fuerza
     * cada campo a un estado inválido y confirma que el mensaje en
     * español aparece en el HTML renderizado, no solo en assertHasErrors().
     */
    public function test_previously_silent_validation_errors_are_now_visible_in_the_form(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'not-a-valid-scope')
            ->set('activity_id', $activity->id)
            ->call('nextStep')
            ->assertHasErrors('scope_type')
            ->assertSet('step', 1);

        $this->assertStringContainsString('tipo de alcance', $component->html());

        // updatedScopeType() limpia activity_id al cambiar de ámbito —
        // hay que volver a fijarlo tras corregir scope_type.
        $component->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 2)
            ->set('name', 'Entregable de prueba')
            ->set('description', str_repeat('a', 2001))
            ->set('instructions', str_repeat('a', 5001))
            ->set('completion_criteria', str_repeat('a', 2001))
            ->call('nextStep')
            ->assertHasErrors(['description', 'instructions', 'completion_criteria'])
            ->assertSet('step', 2);

        $html = $component->html();
        $this->assertStringContainsString('descripción no debe tener más de 2000 caracteres', $html);
        $this->assertStringContainsString('instrucciones no debe tener más de 5000 caracteres', $html);
        $this->assertStringContainsString('criterio de cumplimiento no debe tener más de 2000 caracteres', $html);

        $component->set([
            'description' => '',
            'instructions' => '',
            'completion_criteria' => '',
        ])
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->set('periodicity_type', 'not-a-real-periodicity')
            ->call('nextStep')
            ->assertHasErrors('periodicity_type')
            ->assertSet('step', 3);

        $this->assertStringContainsString('periodicidad', $component->html());

        $component->set(array_merge($this->baseFormState(), ['periodicity_type' => 'single']))
            ->call('nextStep')
            ->assertHasNoErrors()
            ->assertSet('step', 4)
            ->set('max_files', 0)
            ->set('max_file_size_mb', 0)
            ->set('weight_percentage', 0)
            ->call('nextStep')
            ->assertHasErrors(['max_files', 'max_file_size_mb', 'weight_percentage'])
            ->assertSet('step', 4);

        $html = $component->html();
        $this->assertStringContainsString('máximo de archivos debe ser al menos 1', $html);
        $this->assertStringContainsString('tamaño máximo de archivo (MB) debe ser al menos 1', $html);
        $this->assertStringContainsString('peso porcentual debe ser al menos 1', $html);
    }

    /**
     * Cuadro de seguimiento, punto 23: ningún campo del formulario tenía
     * <label for> ni aria-describedby/aria-invalid — un lector de pantalla
     * no podía asociar la etiqueta con el campo, ni el mensaje de error
     * con el campo al que corresponde. Confirma el cableado mínimo sobre
     * un campo de muestra (el resto del paso 2 sigue el mismo patrón).
     */
    public function test_the_name_field_has_an_accessible_label_and_error_wiring(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        $html = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->call('nextStep')
            ->assertSet('step', 2)
            ->set('name', '')
            ->call('nextStep')
            ->assertHasErrors('name')
            ->html();

        $this->assertStringContainsString('for="name"', $html);
        $this->assertStringContainsString('id="name"', $html);
        $this->assertStringContainsString('aria-describedby="name-error"', $html);
        $this->assertStringContainsString('role="alert"', $html);
    }

    /**
     * Bloque de ajustes de interfaz, punto 4: publicar por primera vez es
     * irreversible en el sentido de que congela la edición libre, así que
     * el botón ya no llama a save() directo — pasa primero por el
     * confirm-modal compartido (mismo patrón que desactivar un catálogo).
     */
    public function test_publishing_for_the_first_time_requires_confirmation(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->call('nextStep')->assertSet('step', 2)
            ->set($this->baseFormState())
            ->call('nextStep')->assertSet('step', 3)
            ->call('nextStep')->assertSet('step', 4)
            ->call('nextStep')->assertSet('step', 5)
            ->set('recipient_mode', 'activity_hours')
            ->call('nextStep')->assertSet('step', 6);

        $html = $component->html();
        $this->assertStringContainsString("dispatch('confirm-modal'", $html);
        $this->assertStringContainsString('Publicar entregable', $html);
        $this->assertStringContainsString('$wire.save()', $html);

        $this->assertDatabaseMissing('deliverables', ['name' => 'Entregable de prueba']);
    }

    /**
     * Bloque de ajustes de interfaz, punto 7: "Guardar como borrador" y
     * "Publicar" no tenían ningún estado de carga.
     */
    public function test_draft_and_publish_buttons_disable_themselves_and_show_their_own_loading_state(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();

        $html = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set('step', 6)
            ->html();

        $this->assertStringContainsString('wire:target="saveAsDraft,save"', $html);
        $this->assertStringContainsString('wire:loading.attr="disabled"', $html);
        $this->assertStringContainsString('Guardando...', $html);
        $this->assertStringContainsString('Publicando...', $html);
    }

    /**
     * Guardar cambios sobre un entregable YA publicado no congela nada
     * nuevo (ya estaba publicado) — sigue siendo un submit directo, sin
     * el paso de confirmación que sí exige la primera publicación.
     */
    public function test_saving_changes_to_an_already_published_deliverable_does_not_require_confirmation(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $deliverable = Deliverable::factory()->create();

        $html = Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->set('step', 6)
            ->html();

        $this->assertStringNotContainsString("dispatch('confirm-modal'", $html);
        $this->assertStringContainsString('Guardar cambios', $html);
    }

    /**
     * BUG corregido (revisión de la directora, punto 10): volver a "sin
     * plantilla" dejaba pegados los 11 campos que la plantilla había
     * copiado. Reproduce exactamente el caso descrito: elegir plantilla,
     * (avanzar/volver no afecta el estado, solo la navegación visual del
     * wizard), elegir "sin plantilla" — todos los campos deben quedar en
     * su valor por defecto, el mismo que tendría el componente si nunca
     * se hubiera tocado el selector de plantilla.
     */
    public function test_returning_to_no_template_resets_every_field_the_template_had_copied(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $template = DeliverableTemplate::factory()->create([
            'name' => 'Plantilla de informe mensual',
            'description' => 'Descripción de la plantilla',
            'instructions' => 'Instrucciones de la plantilla',
            'completion_criteria' => 'Criterio de la plantilla',
            'reference_url' => 'https://uts.edu.co/referencia.pdf',
            'is_mandatory' => false,
            'is_intersemester' => true,
            'periodicity_type' => PeriodicityType::Monthly,
            'allowed_evidence_types' => [EvidenceType::Text->value],
            'allowed_file_types' => ['docx'],
            'max_files' => 5,
            'max_file_size_mb' => 20,
            'weight_percentage' => 50,
        ]);
        $templateFile = $template->attachReferenceFile(
            UploadedFile::fake()->create('referencia.pdf', 100, 'application/pdf'),
            $admin
        );

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->assertSet('name', 'Plantilla de informe mensual')
            ->assertSet('max_files', 5)
            ->assertSet('reference_url', 'https://uts.edu.co/referencia.pdf')
            ->assertSet('is_intersemester', true);

        $component->set('template_id', null)
            ->assertSet('reference_url', '')
            ->assertSet('name', '')
            ->assertSet('description', '')
            ->assertSet('instructions', '')
            ->assertSet('completion_criteria', '')
            ->assertSet('employmentRules.planta', 'mandatory')
            ->assertSet('employmentRules.catedra', 'mandatory')
            ->assertSet('is_intersemester', false)
            ->assertSet('periodicity_type', PeriodicityType::Single->value)
            ->assertSet('allowed_evidence_types', [])
            ->assertSet('allowed_file_types', [])
            ->assertSet('max_files', 1)
            ->assertSet('max_file_size_mb', 10)
            ->assertSet('weight_percentage', null);
    }

    /**
     * Punto 5: no basta con que el reseteo limpie las propiedades del
     * componente (test de arriba) — el archivo de la plantilla nunca
     * llega a copiarse de verdad si el admin volvió a "sin plantilla"
     * ANTES de guardar (la copia ocurre en save(), ver
     * DeliverableForm::copyReferenceFileFromTemplate()), así que el
     * entregable final no debe tener ni el enlace ni ningún archivo de
     * referencia.
     */
    public function test_returning_to_no_template_before_saving_copies_neither_the_link_nor_the_file(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        $template = DeliverableTemplate::factory()->create([
            'reference_url' => 'https://uts.edu.co/referencia.pdf',
        ]);
        $template->attachReferenceFile(
            UploadedFile::fake()->create('referencia.pdf', 100, 'application/pdf'),
            $admin
        );

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->set('template_id', null)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('saveAsDraft');

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->first();

        $this->assertNotNull($deliverable);
        $this->assertNull($deliverable->reference_url);
        $this->assertSame(0, $deliverable->referenceFiles()->count());
    }

    /**
     * Punto 5: crear un entregable desde una plantilla con enlace y
     * archivo copia ambos — el archivo se duplica como una fila propia
     * del entregable (comparte disk_path, pero no stored_name, único en
     * la base).
     */
    public function test_creating_a_deliverable_from_a_template_copies_the_reference_link_and_file(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        $template = DeliverableTemplate::factory()->create([
            'reference_url' => 'https://uts.edu.co/referencia.pdf',
        ]);
        $templateFile = $template->attachReferenceFile(
            UploadedFile::fake()->create('referencia.pdf', 100, 'application/pdf'),
            $admin
        );

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('saveAsDraft');

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->first();

        $this->assertNotNull($deliverable);
        $this->assertSame('https://uts.edu.co/referencia.pdf', $deliverable->reference_url);

        $copiedFile = $deliverable->referenceFiles()->first();
        $this->assertNotNull($copiedFile);
        $this->assertSame('referencia.pdf', $copiedFile->original_name);
        $this->assertSame($templateFile->disk_path, $copiedFile->disk_path);
        $this->assertNotSame($templateFile->stored_name, $copiedFile->stored_name);
        $this->assertNull($copiedFile->deliverable_template_id);
        $this->assertSame($deliverable->id, $copiedFile->deliverable_id);
    }

    /**
     * RF8: la matriz por vinculación de la plantilla (no solo el enlace y
     * el archivo de referencia) se copia al elegirla — editable después
     * sin que la plantilla la revierta, igual que el resto de los campos
     * heredados.
     */
    public function test_rf8_choosing_a_template_copies_its_employment_matrix_to_the_new_deliverable(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        $template = DeliverableTemplate::factory()->create();
        $template->syncEmploymentRules([
            'planta' => DeliverableEmploymentRuleType::Optional,
            'tiempo_completo_11m' => DeliverableEmploymentRuleType::Mandatory,
            'medio_tiempo_11m' => DeliverableEmploymentRuleType::Mandatory,
            'tiempo_completo_4m' => DeliverableEmploymentRuleType::Mandatory,
            'medio_tiempo_4m' => DeliverableEmploymentRuleType::Mandatory,
            'catedra' => DeliverableEmploymentRuleType::NotApplicable,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->assertSet('employmentRules.planta', 'optional')
            ->assertSet('employmentRules.catedra', 'not_applicable')
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('saveAsDraft');

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->firstOrFail();

        $this->assertEquals(DeliverableEmploymentRuleType::Optional, $deliverable->ruleFor(EmploymentType::Planta));
        $this->assertEquals(DeliverableEmploymentRuleType::NotApplicable, $deliverable->ruleFor(EmploymentType::Catedra));
    }

    // --- Punto C: paridad entregable/plantilla y vista previa de archivos heredados ---

    public function test_choosing_a_template_prefills_the_link_and_shows_its_files_as_inherited(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $template = DeliverableTemplate::factory()->create(['reference_url' => 'https://uts.edu.co/referencia.pdf']);
        $file1 = $template->attachReferenceFile(UploadedFile::fake()->create('uno.pdf', 50, 'application/pdf'), $admin);
        $file2 = $template->attachReferenceFile(UploadedFile::fake()->create('dos.pdf', 50, 'application/pdf'), $admin);

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->assertSet('reference_url', 'https://uts.edu.co/referencia.pdf');

        $this->assertEqualsCanonicalizing([$file1->id, $file2->id], $component->get('inheritedReferenceFileIds'));

        $html = $component->html();
        $this->assertStringContainsString('uno.pdf', $html);
        $this->assertStringContainsString('dos.pdf', $html);
        $this->assertStringContainsString('Heredado de la plantilla', $html);
    }

    public function test_removing_an_inherited_reference_file_before_saving_does_not_copy_it(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        $template = DeliverableTemplate::factory()->create();
        $keep = $template->attachReferenceFile(UploadedFile::fake()->create('uno.pdf', 50, 'application/pdf'), $admin);
        $discard = $template->attachReferenceFile(UploadedFile::fake()->create('dos.pdf', 50, 'application/pdf'), $admin);

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->call('removeInheritedReferenceFile', $discard->id);

        $this->assertSame([$keep->id], $component->get('inheritedReferenceFileIds'));

        $component->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('saveAsDraft');

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->first();
        $this->assertSame(1, $deliverable->referenceFiles()->count());
        $this->assertSame('uno.pdf', $deliverable->referenceFiles()->first()->original_name);
    }

    public function test_switching_templates_replaces_inherited_files_and_keeps_what_the_user_uploaded_manually(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $templateA = DeliverableTemplate::factory()->create();
        $fileA = $templateA->attachReferenceFile(UploadedFile::fake()->create('a.pdf', 50, 'application/pdf'), $admin);

        $templateB = DeliverableTemplate::factory()->create();
        $fileB = $templateB->attachReferenceFile(UploadedFile::fake()->create('b.pdf', 50, 'application/pdf'), $admin);

        $manualUpload = UploadedFile::fake()->create('manual.pdf', 50, 'application/pdf');

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $templateA->id)
            ->set('newReferenceFiles', [$manualUpload]);

        $this->assertSame([$fileA->id], $component->get('inheritedReferenceFileIds'));

        $component->set('template_id', $templateB->id);

        $this->assertSame([$fileB->id], $component->get('inheritedReferenceFileIds'));
        // Lo subido a mano nunca se toca al cambiar de plantilla.
        $this->assertCount(1, $component->get('newReferenceFiles'));
        $this->assertSame('manual.pdf', $component->get('newReferenceFiles')[0]->getClientOriginalName());
    }

    public function test_saving_produces_the_correct_rows_for_inherited_and_manually_uploaded_files_together(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        $template = DeliverableTemplate::factory()->create();
        $template->attachReferenceFile(UploadedFile::fake()->create('heredado.pdf', 50, 'application/pdf'), $admin);
        $manualUpload = UploadedFile::fake()->create('manual.pdf', 50, 'application/pdf');

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->set('newReferenceFiles', [$manualUpload])
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('saveAsDraft');

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->first();
        $names = $deliverable->referenceFiles()->pluck('original_name')->sort()->values()->all();
        $this->assertSame(['heredado.pdf', 'manual.pdf'], $names);
    }

    /**
     * Punto C: antes, una plantilla solo admitía 1 archivo sin ningún
     * tope explícito de tamaño/tipo propio, mientras que un entregable
     * ya admitía hasta DeliverableReferenceFile::MAX_FILES con
     * validación de tipo/tamaño — ahora ambos formularios comparten la
     * misma validación (HasReferenceFileUploads). Este caso cubre que,
     * del lado del entregable, los heredados de la plantilla cuentan
     * para el tope igual que los ya guardados.
     */
    public function test_inherited_files_count_toward_the_max_files_limit_when_uploading_more(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);
        $template = DeliverableTemplate::factory()->create();
        for ($i = 0; $i < DeliverableReferenceFile::MAX_FILES; $i++) {
            $template->attachReferenceFile(UploadedFile::fake()->create("heredado{$i}.pdf", 50, 'application/pdf'), $admin);
        }

        $extra = UploadedFile::fake()->create('de-mas.pdf', 50, 'application/pdf');

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->set('newReferenceFiles', [$extra])
            ->assertHasErrors('newReferenceFiles')
            ->assertSet('newReferenceFiles', []);
    }

    /**
     * Punto C: una plantilla ahora admite los mismos tipos, tamaño y
     * cantidad que un entregable — antes su único archivo no tenía
     * ninguna validación de tipo/tamaño propia más allá de "un solo
     * archivo".
     */
    public function test_a_template_accepts_the_same_file_count_type_and_size_as_a_deliverable(): void
    {
        Storage::fake('local');

        $admin = $this->userWithRole(RoleName::Administrator);

        $files = collect(range(1, DeliverableReferenceFile::MAX_FILES))
            ->map(fn ($n) => UploadedFile::fake()->create("doc{$n}.pdf", 100, 'application/pdf'))
            ->all();

        Livewire::actingAs($admin)
            ->test(TemplateForm::class)
            ->set('newReferenceFiles', $files)
            ->assertHasNoErrors('newReferenceFiles')
            ->assertSet('newReferenceFiles', fn ($kept) => count($kept) === DeliverableReferenceFile::MAX_FILES);

        $tooBig = UploadedFile::fake()->create('grande.pdf', (DeliverableReferenceFile::MAX_FILE_SIZE_MB + 1) * 1024, 'application/pdf');

        Livewire::actingAs($admin)
            ->test(TemplateForm::class)
            ->set('newReferenceFiles', [$tooBig])
            ->assertHasErrors('newReferenceFiles')
            ->assertSet('newReferenceFiles', []);
    }

    /**
     * Punto 4 de la revisión de la directora (ampliado en el prompt 4 a
     * una matriz por vinculación — ver defaultEmploymentRules()): el
     * valor inicial de la matriz de un entregable nuevo se toma de la
     * actividad elegida (nunca al revés) — se puede editar después sin
     * que nada lo revierta. Las 6 vinculaciones parten del mismo valor
     * sugerido.
     */
    public function test_choosing_a_mandatory_activity_defaults_the_new_deliverable_to_mandatory(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $activity = Activity::factory()->create(['is_mandatory' => true]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->assertSet('employmentRules.planta', 'mandatory')
            ->assertSet('employmentRules.catedra', 'mandatory');
    }

    public function test_choosing_a_non_mandatory_activity_defaults_the_new_deliverable_to_not_mandatory(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $activity = Activity::factory()->create(['is_mandatory' => false]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->assertSet('employmentRules.planta', 'optional')
            ->assertSet('employmentRules.catedra', 'optional');
    }

    /**
     * El default heredado de la actividad se puede editar después a mano,
     * por vinculación, sin que la actividad lo revierta (nada vuelve a
     * leerla salvo que el usuario cambie de actividad otra vez).
     */
    public function test_the_inherited_mandatory_default_can_still_be_edited_by_hand(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $activity = Activity::factory()->create(['is_mandatory' => true]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->assertSet('employmentRules.planta', 'mandatory')
            ->set('employmentRules.planta', 'optional')
            ->assertSet('employmentRules.planta', 'optional');
    }
}
