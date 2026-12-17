<?php

namespace Tests\Feature\Deliverables;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceType;
use App\Enums\RoleName;
use App\Livewire\Deliverables\DeliverableForm;
use App\Livewire\Deliverables\DeliverableIndex;
use App\Livewire\Deliverables\DeliverableRecipients;
use App\Livewire\Deliverables\TemplateForm;
use App\Livewire\Deliverables\TemplateIndex;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Deliverable;
use App\Models\DeliverableReferenceFile;
use App\Models\DeliverableTemplate;
use App\Models\Evidence;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajuste de permisos (líder en Entregables/Plantillas, punto 2): un líder
 * solo puede gestionar (editar/eliminar/publicar/destinatarios/archivos de
 * referencia) los entregables y plantillas que él mismo creó
 * (created_by) — nunca los de otro líder, Coordinación o Administrador,
 * aunque caigan dentro de su propio ámbito vigente (donde sí los sigue
 * VIENDO, ver DeliverablePolicy::view()). Administrador y Coordinación
 * nunca se restringen por autoría.
 */
class DeliverableOwnershipPermissionsTest extends TestCase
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

    public function test_creating_a_deliverable_sets_created_by_to_the_leader(): void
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

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->sole();
        $this->assertSame($leader->id, $deliverable->created_by);
    }

    public function test_editing_an_existing_deliverable_never_changes_its_creator(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        [$leader, $period, , $activity] = $this->leaderWithLeadership();

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->set('name', 'Entregable renombrado por administración')
            ->call('saveAsDraft')
            ->assertHasNoErrors();

        $this->assertSame($leader->id, $deliverable->fresh()->created_by);
    }

    public function test_leader_can_manage_their_own_deliverable(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $own = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
        ]);

        $this->assertTrue(Gate::forUser($leader)->allows('update', $own));
        $this->assertTrue(Gate::forUser($leader)->allows('delete', $own));

        $this->actingAs($leader)->get("/deliverables/{$own->id}/edit")->assertOk();
    }

    public function test_leader_cannot_manage_a_colleagues_deliverable_in_the_same_scope(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);

        $foreign = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $colleague->id,
        ]);

        $this->assertTrue(Gate::forUser($leader)->allows('view', $foreign));
        $this->assertTrue(Gate::forUser($leader)->denies('update', $foreign));
        $this->assertTrue(Gate::forUser($leader)->denies('delete', $foreign));
        $this->assertTrue(Gate::forUser($leader)->denies('assignReviewers', $foreign));

        $this->actingAs($leader)->get("/deliverables/{$foreign->id}/edit")->assertForbidden();
    }

    public function test_leader_cannot_manage_a_deliverable_created_by_coordination_or_administrator(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $coordination = $this->userWithRole(RoleName::Coordination);

        $fromCoordination = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $coordination->id,
        ]);
        $withoutCreator = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => null,
        ]);

        $this->assertTrue(Gate::forUser($leader)->denies('update', $fromCoordination));
        $this->assertTrue(Gate::forUser($leader)->denies('update', $withoutCreator));
        $this->assertTrue(Gate::forUser($leader)->denies('delete', $withoutCreator));
    }

    /**
     * Mismo criterio que un entregable creado por otro líder, pero
     * atacado directo vía una llamada Livewire manipulada (nunca pasó
     * por el enlace "Editar", que ni siquiera se le muestra).
     */
    public function test_manipulated_livewire_call_cannot_edit_a_foreign_deliverable(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);
        $foreign = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $colleague->id,
        ]);

        Livewire::actingAs($leader)
            ->test(DeliverableForm::class, ['deliverable' => $foreign])
            ->assertForbidden();
    }

    public function test_manipulated_recipient_mandatory_change_is_rejected_on_a_foreign_deliverable(): void
    {
        [$leader, $period, $program, $activity] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);
        $foreign = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $colleague->id,
        ]);
        $teacher = User::factory()->create(['is_active' => true, 'employment_type' => 'planta']);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $program->id,
        ]);
        $foreign->recipients()->attach($teacher->id, ['is_mandatory' => true]);

        Livewire::actingAs($leader)
            ->test(DeliverableRecipients::class, ['deliverable' => $foreign])
            ->call('updateRecipientMandatory', $teacher->id, false)
            ->assertForbidden();
    }

    public function test_manipulated_remove_reference_file_is_rejected_when_the_file_belongs_to_another_deliverable(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();

        $own = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
        ]);
        $otherLeaderActivity = Activity::factory()->create();
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'activity_id' => $otherLeaderActivity->id,
            'academic_period_id' => $period->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);
        $alsoOwnedByLeader = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $otherLeaderActivity->id,
            'created_by' => $leader->id,
        ]);

        $fileOfTheOtherDeliverable = DeliverableReferenceFile::create([
            'deliverable_id' => $alsoOwnedByLeader->id,
            'original_name' => 'referencia.pdf',
            'stored_name' => 'stored-'.uniqid().'.pdf',
            'disk_path' => 'deliverables/'.$alsoOwnedByLeader->id.'/referencia.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 10,
        ]);

        // Aunque el líder SÍ pueda editar $own (es suyo), el archivo que
        // intenta quitar no es de $own, sino de otro entregable suyo —
        // nunca debe poder tocarse desde este formulario.
        Livewire::actingAs($leader)
            ->test(DeliverableForm::class, ['deliverable' => $own])
            ->call('removeReferenceFile', $fileOfTheOtherDeliverable->id)
            ->assertForbidden();

        $this->assertTrue($fileOfTheOtherDeliverable->fresh()->is_active);
    }

    public function test_leader_loses_access_to_their_own_deliverable_once_scope_is_lost(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $own = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
        ]);

        Leadership::where('user_id', $leader->id)->update(['ends_at' => now()->subDay()]);

        $this->assertTrue(Gate::forUser($leader)->denies('update', $own->fresh()));
        $this->assertTrue(Gate::forUser($leader)->denies('delete', $own->fresh()));
    }

    public function test_deleting_a_deliverable_is_blocked_while_it_has_evidence(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $own = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
        ]);
        Evidence::factory()->create(['deliverable_id' => $own->id]);

        Livewire::actingAs($leader)
            ->test(DeliverableIndex::class)
            ->call('openDeleteConfirmation', $own)
            ->call('deleteDeliverable')
            ->assertSet('deletionError', fn ($message) => str_contains($message, 'evidencia'));

        $this->assertModelExists($own);
    }

    public function test_leader_can_delete_their_own_deliverable_without_evidence(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $own = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
        ]);

        Livewire::actingAs($leader)
            ->test(DeliverableIndex::class)
            ->call('openDeleteConfirmation', $own)
            ->call('deleteDeliverable');

        $this->assertModelMissing($own);
    }

    public function test_leader_sees_a_colleagues_deliverable_in_the_listing_without_action_icons(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);
        $colleague->update(['name' => 'Líder Colega']);
        $foreign = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $colleague->id,
        ]);

        Livewire::actingAs($leader)
            ->test(DeliverableIndex::class)
            ->set('periodFilter', $period->id)
            ->assertSee($foreign->name)
            ->assertSee('Líder Colega')
            ->assertDontSee('Eliminar');
    }

    public function test_only_mine_filter_restricts_the_leaders_own_listing(): void
    {
        [$leader, $period, , $activity] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);
        $own = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
            'name' => 'Entregable propio del líder',
        ]);
        $foreign = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $colleague->id,
            'name' => 'Entregable de otro líder',
        ]);

        Livewire::actingAs($leader)
            ->test(DeliverableIndex::class)
            ->set('periodFilter', $period->id)
            ->assertSee($own->name)
            ->assertSee($foreign->name)
            ->set('onlyMine', true)
            ->assertSee($own->name)
            ->assertDontSee($foreign->name);
    }

    public function test_coordination_and_administrator_can_manage_any_deliverable_regardless_of_creator(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $admin = $this->userWithRole(RoleName::Administrator);
        $someLeader = $this->userWithRole(RoleName::Leader);

        $deliverable = Deliverable::factory()->create(['created_by' => $someLeader->id]);
        $legacyDeliverable = Deliverable::factory()->create(['created_by' => null]);

        $this->assertTrue(Gate::forUser($coordination)->allows('update', $deliverable));
        $this->assertTrue(Gate::forUser($coordination)->allows('update', $legacyDeliverable));
        $this->assertTrue(Gate::forUser($admin)->allows('update', $deliverable));
        $this->assertTrue(Gate::forUser($admin)->allows('delete', $deliverable));
        $this->assertTrue(Gate::forUser($admin)->allows('delete', $legacyDeliverable));

        // Coordinación nunca pudo eliminar (ni antes de este cambio) —
        // comportamiento sin cambios.
        $this->assertTrue(Gate::forUser($coordination)->denies('delete', $deliverable));
    }

    // -- Plantillas: mismo criterio de autoría, ver también
    // LeaderDeliverableScopeTest::test_leader_can_edit_only_the_templates_they_created().

    public function test_leader_can_delete_their_own_template_but_not_a_colleagues(): void
    {
        [$leader] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);

        $own = DeliverableTemplate::factory()->create(['created_by' => $leader->id]);
        $foreign = DeliverableTemplate::factory()->create(['created_by' => $colleague->id]);

        Livewire::actingAs($leader)
            ->test(TemplateIndex::class)
            ->call('openDeleteConfirmation', $own)
            ->call('deleteTemplate');
        $this->assertModelMissing($own);

        Livewire::actingAs($leader)
            ->test(TemplateIndex::class)
            ->call('openDeleteConfirmation', $foreign)
            ->assertForbidden();
        $this->assertModelExists($foreign);
    }

    public function test_coordination_still_cannot_delete_a_template(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $template = DeliverableTemplate::factory()->create();

        Livewire::actingAs($coordination)
            ->test(TemplateIndex::class)
            ->call('openDeleteConfirmation', $template)
            ->assertForbidden();
    }

    public function test_manipulated_remove_reference_file_is_rejected_when_it_belongs_to_another_template(): void
    {
        [$leader] = $this->leaderWithLeadership();
        $own = DeliverableTemplate::factory()->create(['created_by' => $leader->id]);
        $alsoOwnedByLeader = DeliverableTemplate::factory()->create(['created_by' => $leader->id]);

        $fileOfTheOtherTemplate = DeliverableReferenceFile::create([
            'deliverable_template_id' => $alsoOwnedByLeader->id,
            'original_name' => 'referencia.pdf',
            'stored_name' => 'stored-'.uniqid().'.pdf',
            'disk_path' => 'deliverable-templates/'.$alsoOwnedByLeader->id.'/referencia.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 10,
        ]);

        Livewire::actingAs($leader)
            ->test(TemplateForm::class, ['deliverableTemplate' => $own])
            ->call('removeReferenceFile', $fileOfTheOtherTemplate->id)
            ->assertForbidden();

        $this->assertTrue($fileOfTheOtherTemplate->fresh()->is_active);
    }

    public function test_leader_can_view_but_not_download_a_colleagues_template_reference_file(): void
    {
        [$leader] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);
        $foreignTemplate = DeliverableTemplate::factory()->create(['created_by' => $colleague->id]);
        $file = DeliverableReferenceFile::create([
            'deliverable_template_id' => $foreignTemplate->id,
            'original_name' => 'referencia.pdf',
            'stored_name' => 'stored-'.uniqid().'.pdf',
            'disk_path' => 'deliverable-templates/'.$foreignTemplate->id.'/referencia.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 10,
        ]);

        $this->assertTrue(Gate::forUser($leader)->denies('view', $file));
        $this->actingAs($leader)->get(route('deliverable-reference-files.download', $file))->assertForbidden();
    }

    public function test_only_mine_filter_restricts_the_templates_listing(): void
    {
        [$leader] = $this->leaderWithLeadership();
        $colleague = $this->userWithRole(RoleName::Leader);
        $own = DeliverableTemplate::factory()->create(['created_by' => $leader->id, 'name' => 'Plantilla propia']);
        $foreign = DeliverableTemplate::factory()->create(['created_by' => $colleague->id, 'name' => 'Plantilla ajena']);

        Livewire::actingAs($leader)
            ->test(TemplateIndex::class)
            ->assertSee($own->name)
            ->assertSee($foreign->name)
            ->set('onlyMine', true)
            ->assertSee($own->name)
            ->assertDontSee($foreign->name);
    }
}
