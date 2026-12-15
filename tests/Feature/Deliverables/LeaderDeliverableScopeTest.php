<?php

namespace Tests\Feature\Deliverables;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceType;
use App\Enums\RoleName;
use App\Livewire\Deliverables\DeliverableForm;
use App\Livewire\Deliverables\TemplateForm;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Deliverable;
use App\Models\DeliverableTemplate;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajuste de permisos (líder en Entregables/Plantillas): el rol Líder puede
 * crear/editar Entregables y Plantillas de entregables dentro de su propio
 * ámbito (liderazgos vigentes), sin depender de Coordinación/Administrador
 * para el resto de Gestión académica (ver DeliverablePolicy,
 * DeliverableTemplatePolicy y LeadershipScope). El resto de pantallas de
 * Gestión académica, y la numeración consecutiva del menú del líder, se
 * cubren en tests\Feature\Ui\SetupStepsTest y en las pruebas de rutas ya
 * existentes (CoordinationUserManagementTest, EmploymentTypeHourLimitIndexTest, etc.).
 */
class LeaderDeliverableScopeTest extends TestCase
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

    public function test_leader_with_vigente_leadership_can_access_both_screens(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $program = ProgramUnit::factory()->create();
        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $program->id,
        ]);
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'program_unit_id' => $program->id,
            'activity_id' => $activity->id,
            'academic_period_id' => $period->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        $this->actingAs($leader)->get('/deliverables')->assertOk();
        $this->actingAs($leader)->get('/deliverables/create')->assertOk();
        $this->actingAs($leader)->get('/deliverable-templates')->assertOk();
        $this->actingAs($leader)->get('/deliverable-templates/create')->assertOk();
    }

    public function test_leader_without_vigente_leadership_sees_empty_state_and_cannot_create(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);

        $response = $this->actingAs($leader)->get('/deliverables');
        $response->assertOk();
        $response->assertSee('No tienes un liderazgo vigente');

        $this->actingAs($leader)->get('/deliverables/create')->assertForbidden();
        $this->actingAs($leader)->get('/deliverable-templates/create')->assertForbidden();
    }

    public function test_leader_cannot_open_a_deliverable_from_another_activity(): void
    {
        [$leader, $period, $program, $ownActivity] = $this->leaderWithLeadership();

        $otherActivity = Activity::factory()->create();
        $foreign = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $otherActivity->id,
        ]);

        $this->actingAs($leader)->get("/deliverables/{$foreign->id}/edit")->assertForbidden();
    }

    public function test_leader_cannot_open_a_deliverable_from_another_period(): void
    {
        [$leader, $period, $program, $activity] = $this->leaderWithLeadership();

        $otherPeriod = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $foreign = Deliverable::factory()->create([
            'academic_period_id' => $otherPeriod->id,
            'activity_id' => $activity->id,
        ]);

        $this->actingAs($leader)->get("/deliverables/{$foreign->id}/edit")->assertForbidden();
    }

    public function test_leader_cannot_open_a_cross_cutting_deliverable(): void
    {
        [$leader] = $this->leaderWithLeadership();

        $crossCutting = Deliverable::factory()->crossCutting()->create();

        $this->actingAs($leader)->get("/deliverables/{$crossCutting->id}/edit")->assertForbidden();
    }

    public function test_leader_can_create_and_publish_a_deliverable_within_scope(): void
    {
        [$leader, $period, $program, $activity] = $this->leaderWithLeadership();
        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $program->id,
        ]);

        Livewire::actingAs($leader)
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
            'academic_period_id' => $period->id,
        ]);
    }

    public function test_leader_cannot_choose_cross_cutting_scope_in_the_form(): void
    {
        [$leader, $period] = $this->leaderWithLeadership();

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class)
            ->assertDontSee('Compromiso transversal (sin actividad)');
    }

    public function test_manipulated_request_rejects_a_foreign_period(): void
    {
        [$leader, $period, $program, $activity] = $this->leaderWithLeadership();
        $foreignPeriod = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $foreignPeriod->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertForbidden();

        $this->assertDatabaseMissing('deliverables', ['name' => 'Entregable de prueba']);
    }

    public function test_manipulated_request_rejects_a_foreign_activity(): void
    {
        [$leader, $period] = $this->leaderWithLeadership();
        $foreignActivity = Activity::factory()->create();

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $foreignActivity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertForbidden();

        $this->assertDatabaseMissing('deliverables', ['name' => 'Entregable de prueba']);
    }

    public function test_manipulated_request_rejects_a_foreign_recipient(): void
    {
        [$leader, $period, $program, $activity] = $this->leaderWithLeadership();
        $assignment = TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $program->id,
        ]);
        $outsider = User::factory()->create(['is_active' => true]);

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->set('recipient_mode', 'subset')
            ->set('recipient_ids', [$assignment->user_id, $outsider->id])
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->sole();
        $this->assertTrue($deliverable->recipients->pluck('id')->contains($assignment->user_id));
        $this->assertFalse($deliverable->recipients->pluck('id')->contains($outsider->id));
    }

    public function test_leadership_with_an_activity_restricts_to_that_activity(): void
    {
        [$leader, $period, $program, $activity] = $this->leaderWithLeadership();
        $otherActivityInSameProgram = Activity::factory()->create();
        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $otherActivityInSameProgram->id,
            'program_unit_id' => $program->id,
        ]);

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $otherActivityInSameProgram->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertForbidden();
    }

    public function test_leadership_without_an_activity_covers_the_whole_program(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $program = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $program->id,
        ]);
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'program_unit_id' => $program->id,
            'activity_id' => null,
            'academic_period_id' => $period->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('deliverables', ['name' => 'Entregable de prueba', 'activity_id' => $activity->id]);
    }

    public function test_closed_period_blocks_creation_for_leader(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $closedPeriod = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Closed]);
        $program = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'program_unit_id' => $program->id,
            'activity_id' => $activity->id,
            'academic_period_id' => $closedPeriod->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class)
            ->set('academic_period_id', $closedPeriod->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasErrors('academic_period_id');
    }

    public function test_leader_never_sees_a_delete_action(): void
    {
        [$leader] = $this->leaderWithLeadership();

        $this->actingAs($leader)->get('/deliverables')->assertDontSee('Eliminar');
    }

    public function test_leader_cannot_delete_a_template(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $template = DeliverableTemplate::factory()->create(['created_by' => $leader->id]);

        Livewire::actingAs($leader)
            ->test(\App\Livewire\Deliverables\TemplateIndex::class)
            ->call('openDeleteConfirmation', $template)
            ->assertForbidden();
    }

    public function test_leader_can_edit_only_the_templates_they_created(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $program = ProgramUnit::factory()->create();
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'program_unit_id' => $program->id,
            'activity_id' => null,
            'academic_period_id' => AcademicPeriod::factory()->create()->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        $own = DeliverableTemplate::factory()->create(['created_by' => $leader->id]);
        $foreign = DeliverableTemplate::factory()->create(['created_by' => User::factory()->create()->id]);
        $legacy = DeliverableTemplate::factory()->create(['created_by' => null]);

        $this->actingAs($leader)->get("/deliverable-templates/{$own->id}/edit")->assertOk();
        $this->actingAs($leader)->get("/deliverable-templates/{$foreign->id}/edit")->assertForbidden();
        $this->actingAs($leader)->get("/deliverable-templates/{$legacy->id}/edit")->assertForbidden();
    }

    public function test_leader_has_no_access_to_the_rest_of_academic_management(): void
    {
        [$leader] = $this->leaderWithLeadership();

        $this->actingAs($leader)->get('/periods')->assertForbidden();
        $this->actingAs($leader)->get('/distribution')->assertForbidden();
        $this->actingAs($leader)->get('/leaderships')->assertForbidden();
        $this->actingAs($leader)->get('/catalogs/components')->assertForbidden();
        $this->actingAs($leader)->get('/admin/employment-type-hour-limits')->assertForbidden();
        $this->actingAs($leader)->get('/admin/audit-logs')->assertForbidden();
        $this->actingAs($leader)->get('/reports/teacher')->assertForbidden();
        $this->actingAs($leader)->get('/admin/users')->assertForbidden();
    }

    public function test_an_expired_leadership_removes_access_immediately(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $program = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $program->id,
        ]);
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'program_unit_id' => $program->id,
            'activity_id' => $activity->id,
            'academic_period_id' => $period->id,
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subDay(),
        ]);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        $this->actingAs($leader)->get("/deliverables/{$deliverable->id}/edit")->assertForbidden();
        $this->actingAs($leader)->get('/deliverables/create')->assertForbidden();

        $response = $this->actingAs($leader)->get('/deliverables');
        $response->assertOk();
        $response->assertDontSee($deliverable->name);
    }

    public function test_coordination_and_administrator_access_is_unaffected(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $admin = $this->userWithRole(RoleName::Administrator);

        $this->actingAs($coordination)->get('/deliverables')->assertOk();
        $this->actingAs($coordination)->get('/deliverable-templates')->assertOk();
        $this->actingAs($admin)->get('/deliverables')->assertOk();
        $this->actingAs($admin)->get('/deliverable-templates')->assertOk();

        $crossCutting = Deliverable::factory()->crossCutting()->create();
        $this->actingAs($coordination)->get("/deliverables/{$crossCutting->id}/edit")->assertOk();
        $this->actingAs($admin)->get("/deliverables/{$crossCutting->id}/edit")->assertOk();
    }

    /**
     * @return array{0: User, 1: AcademicPeriod, 2: ProgramUnit, 3: Activity}
     */
    private function leaderWithLeadership(): array
    {
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $program = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'program_unit_id' => $program->id,
            'activity_id' => $activity->id,
            'academic_period_id' => $period->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        return [$leader, $period, $program, $activity];
    }
}
