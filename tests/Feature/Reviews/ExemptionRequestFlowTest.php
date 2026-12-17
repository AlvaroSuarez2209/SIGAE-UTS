<?php

namespace Tests\Feature\Reviews;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceStatus;
use App\Enums\ExemptionReason;
use App\Enums\ExemptionRequestStatus;
use App\Enums\RoleName;
use App\Livewire\Evidence\EvidenceWorkspace;
use App\Livewire\Reviews\ExemptionRequestIndex;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\ExemptionRequest;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\Exemptions\ExemptionDeciderResolver;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt 3 (la exención debe ser validada) — una prueba por cada CA1-CA10
 * de la especificación, más RF5/RF13 (concurrencia) y RF21/RF22
 * (seguridad) que las pruebas de EvidenceWorkspaceTest no cubren porque
 * viven del lado de quien DECIDE (ExemptionRequestIndex), no de quien
 * solicita.
 */
class ExemptionRequestFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Storage::fake('local');
    }

    private function userWithRole(RoleName $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('name', $role->value)->first());

        return $user;
    }

    /**
     * Docente con una asignación real en una actividad/programa/periodo —
     * necesaria para que ReviewerResolver/ExemptionDeciderResolver
     * encuentren el ámbito de liderazgo correspondiente (mismo patrón que
     * ReviewInboxTest::submitEvidence()).
     */
    private function teacherWithAssignment(?Activity $activity = null, ?ProgramUnit $programUnit = null, ?AcademicPeriod $period = null): array
    {
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period ??= AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity ??= Activity::factory()->create();
        $programUnit ??= ProgramUnit::factory()->create();

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        $evidence = Evidence::factory()->create([
            'user_id' => $teacher->id,
            'deliverable_id' => $deliverable->id,
            'status' => EvidenceStatus::Pending,
        ]);

        return [$evidence, $teacher, $period, $activity, $programUnit];
    }

    private function leadershipOver(User $leader, AcademicPeriod $period, ProgramUnit $programUnit, ?int $activityId = null): Leadership
    {
        return Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => $activityId,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);
    }

    private function requestExemptionFor(Evidence $evidence, ExemptionReason $reason = ExemptionReason::AcademicLoad): ExemptionRequest
    {
        Livewire::actingAs($evidence->user)
            ->test(EvidenceWorkspace::class, ['evidence' => $evidence])
            ->set('requestReason', $reason->value)
            ->set('requestJustification', 'Justificación de prueba.')
            ->call('requestExemption')
            ->assertHasNoErrors();

        return ExemptionRequest::pendingFor($evidence->fresh());
    }

    /**
     * CA1: un docente solicita: su evidencia sigue Pendiente y su % no
     * cambia (ComplianceCalculator solo excluye EvidenceStatus::Exempt —
     * ver tests/Unit/ComplianceCalculatorTest.php — así que basta con que
     * el estado siga Pendiente).
     */
    public function test_ca1_requesting_exemption_leaves_the_evidence_pending(): void
    {
        [$evidence] = $this->teacherWithAssignment();

        $this->requestExemptionFor($evidence);

        $this->assertEquals(EvidenceStatus::Pending, $evidence->fresh()->status);
    }

    /**
     * CA2: la solicitud le llega al líder de esa actividad y no a los
     * demás.
     */
    public function test_ca2_the_request_reaches_only_the_leader_of_that_activity(): void
    {
        [$evidence, , $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $ownLeader = $this->userWithRole(RoleName::Leader);
        $otherLeader = $this->userWithRole(RoleName::Leader);
        $otherActivity = Activity::factory()->create();

        $this->leadershipOver($ownLeader, $period, $programUnit, $activity->id);
        $this->leadershipOver($otherLeader, $period, $programUnit, $otherActivity->id);

        $request = $this->requestExemptionFor($evidence);

        $this->assertTrue(ExemptionDeciderResolver::canDecide($ownLeader, $evidence));
        $this->assertFalse(ExemptionDeciderResolver::canDecide($otherLeader, $evidence));

        Livewire::actingAs($ownLeader)->test(ExemptionRequestIndex::class)
            ->assertViewHas('requests', fn ($requests) => $requests->count() === 1 && $requests->first()->id === $request->id);

        Livewire::actingAs($otherLeader)->test(ExemptionRequestIndex::class)
            ->assertViewHas('requests', fn ($requests) => $requests->count() === 0);
    }

    /**
     * CA3: el líder aprueba: queda Exento y el % se recalcula (basta con
     * comprobar el estado, ComplianceCalculator ya excluye Exempt).
     */
    public function test_ca3_leader_approves_and_the_evidence_becomes_exempt(): void
    {
        [$evidence, , $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($leader, $period, $programUnit, $activity->id);

        $request = $this->requestExemptionFor($evidence);

        Livewire::actingAs($leader)->test(ExemptionRequestIndex::class)
            ->call('approve', $request->id)
            ->assertHasNoErrors();

        $evidence->refresh();
        $this->assertEquals(EvidenceStatus::Exempt, $evidence->status);
        $this->assertEquals(ExemptionRequestStatus::Approved, $request->fresh()->status);
        $this->assertEquals($leader->id, $request->fresh()->decided_by);
    }

    /**
     * CA4: rechazar sin observación no se permite.
     */
    public function test_ca4_rejecting_without_an_observation_is_not_allowed(): void
    {
        [$evidence, , $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($leader, $period, $programUnit, $activity->id);

        $request = $this->requestExemptionFor($evidence);

        Livewire::actingAs($leader)->test(ExemptionRequestIndex::class)
            ->call('startReject', $request->id)
            ->set('rejectObservation', '')
            ->call('reject')
            ->assertHasErrors('rejectObservation');

        $this->assertEquals(ExemptionRequestStatus::Pending, $request->fresh()->status);
    }

    /**
     * CA5: un líder solicita en la actividad que lidera: le llega a la
     * coordinación y él no puede aprobarla, ni por solicitud directa
     * (RF9/RF12).
     */
    public function test_ca5_a_leader_requesting_on_their_own_activity_is_decided_by_coordination_only(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($leader, $period, $programUnit, $activity->id);

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = Evidence::factory()->create(['user_id' => $leader->id, 'deliverable_id' => $deliverable->id, 'status' => EvidenceStatus::Pending]);

        $request = $this->requestExemptionFor($evidence);

        $this->assertFalse(ExemptionDeciderResolver::canDecide($leader, $evidence));
        $this->assertFalse($leader->can('markExempt', $evidence));

        $coordination = $this->userWithRole(RoleName::Coordination);
        $this->assertTrue(ExemptionDeciderResolver::canDecide($coordination, $evidence));

        Livewire::actingAs($leader)->test(ExemptionRequestIndex::class)
            ->call('approve', $request->id)
            ->assertForbidden();

        $this->assertEquals(ExemptionRequestStatus::Pending, $request->fresh()->status);
    }

    /**
     * CA6: un líder solicita en la actividad de otro líder: también le
     * llega a la coordinación (nunca al otro líder).
     */
    public function test_ca6_a_leader_requesting_on_another_leaders_activity_is_decided_by_coordination(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        $requestingLeader = $this->userWithRole(RoleName::Leader);
        $otherLeader = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($otherLeader, $period, $programUnit, $activity->id);

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = Evidence::factory()->create(['user_id' => $requestingLeader->id, 'deliverable_id' => $deliverable->id, 'status' => EvidenceStatus::Pending]);

        $this->requestExemptionFor($evidence);

        $this->assertFalse(ExemptionDeciderResolver::canDecide($otherLeader, $evidence));

        $coordination = $this->userWithRole(RoleName::Coordination);
        $this->assertTrue(ExemptionDeciderResolver::canDecide($coordination, $evidence));
    }

    /**
     * CA7: una solicitud en una actividad sin líder (RF10, "PAD") le
     * llega a la coordinación.
     */
    public function test_ca7_a_request_on_an_activity_with_no_leader_is_decided_by_coordination(): void
    {
        $activity = Activity::factory()->create(['no_leader' => true]);
        [$evidence] = $this->teacherWithAssignment($activity);

        $this->requestExemptionFor($evidence);

        $coordination = $this->userWithRole(RoleName::Coordination);
        $this->assertTrue(ExemptionDeciderResolver::canDecide($coordination, $evidence));
    }

    /**
     * CA8: el docente entrega con una solicitud pendiente: la solicitud
     * queda Retirada (RF6).
     */
    public function test_ca8_submitting_while_a_request_is_pending_withdraws_it(): void
    {
        [$evidence, $teacher] = $this->teacherWithAssignment();
        $request = $this->requestExemptionFor($evidence);

        $version = $evidence->fresh()->startOrGetDraftVersion($teacher);
        $version->update(['description' => 'Contenido de la entrega.']);
        $evidence->fresh()->submitCurrentVersion();

        $this->assertEquals(ExemptionRequestStatus::Withdrawn, $request->fresh()->status);
        $this->assertEquals(EvidenceStatus::Submitted, $evidence->fresh()->status);
    }

    /**
     * CA9: rechazar después de la fecha límite deja la evidencia en
     * Vencido (RF18).
     */
    public function test_ca9_rejecting_after_the_due_date_leaves_the_evidence_expired(): void
    {
        [$evidence, , $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $evidence->deliverable->update(['due_at' => now()->subDay()]);
        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($leader, $period, $programUnit, $activity->id);

        $request = $this->requestExemptionFor($evidence);

        Livewire::actingAs($leader)->test(ExemptionRequestIndex::class)
            ->call('startReject', $request->id)
            ->set('rejectObservation', 'No aplica el motivo indicado.')
            ->call('reject')
            ->assertHasNoErrors();

        $evidence->refresh();
        $this->assertEquals(EvidenceStatus::Expired, $evidence->status);
        $this->assertEquals(ExemptionRequestStatus::Rejected, $request->fresh()->status);
        $this->assertEquals('No aplica el motivo indicado.', $request->fresh()->decision_observation);
    }

    /**
     * CA10: ningún docente queda exento por su cuenta, ni desde la
     * pantalla (requestExemption solo crea una solicitud, ver CA1) ni por
     * solicitud directa a markExempt().
     */
    public function test_ca10_no_teacher_ever_becomes_exempt_on_their_own(): void
    {
        [$evidence, $teacher] = $this->teacherWithAssignment();

        $this->assertFalse($teacher->can('markExempt', $evidence));

        Livewire::actingAs($teacher)
            ->test(EvidenceWorkspace::class, ['evidence' => $evidence])
            ->set('exemptionJustification', 'Intento directo.')
            ->call('markExempt')
            ->assertForbidden();

        $this->assertEquals(EvidenceStatus::Pending, $evidence->fresh()->status);
    }

    /**
     * RF11: si quien solicita es de la coordinación, decide el
     * administrador — nunca otro miembro de coordinación.
     */
    public function test_rf11_a_coordination_members_request_is_decided_only_by_administrators(): void
    {
        [$evidence] = $this->teacherWithAssignment();
        $coordinationOwner = $this->userWithRole(RoleName::Coordination);
        $evidence->update(['user_id' => $coordinationOwner->id]);

        $otherCoordination = $this->userWithRole(RoleName::Coordination);
        $administrator = $this->userWithRole(RoleName::Administrator);

        $this->assertFalse(ExemptionDeciderResolver::canDecide($otherCoordination, $evidence));
        $this->assertTrue(ExemptionDeciderResolver::canDecide($administrator, $evidence));
    }

    /**
     * RF5: a lo sumo una solicitud Pendiente por evidencia — el índice
     * único parcial de la migración la respalda incluso ante una
     * inserción directa que se salte la policy.
     */
    public function test_rf5_database_rejects_a_second_pending_request_for_the_same_evidence(): void
    {
        [$evidence] = $this->teacherWithAssignment();
        ExemptionRequest::factory()->create(['evidence_id' => $evidence->id, 'status' => ExemptionRequestStatus::Pending]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        ExemptionRequest::factory()->create(['evidence_id' => $evidence->id, 'status' => ExemptionRequestStatus::Pending]);
    }

    /**
     * RF13: si dos deciden a la vez, vale la primera decisión — el
     * segundo intento (aprobar o rechazar) no encuentra nada que decidir.
     */
    public function test_rf13_the_second_simultaneous_decision_is_a_no_op(): void
    {
        [$evidence, , $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $leaderA = $this->userWithRole(RoleName::Leader);
        $leaderB = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($leaderA, $period, $programUnit, $activity->id);
        $this->leadershipOver($leaderB, $period, $programUnit, $activity->id);

        $request = $this->requestExemptionFor($evidence);

        $this->assertTrue($request->approve($leaderA));
        $this->assertFalse($request->fresh()->approve($leaderB));

        $this->assertEquals($leaderA->id, $request->fresh()->decided_by);
    }

    /**
     * RF21: lo no permitido responde 403 — un docente sin ningún rol de
     * revisión no puede ni siquiera abrir la pantalla de solicitudes.
     */
    public function test_rf21_a_teacher_cannot_reach_the_exemption_requests_screen(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)
            ->get(route('reviews.exemption-requests'))
            ->assertForbidden();
    }

    /**
     * RF21: un líder fuera de ámbito tampoco puede aprobar/rechazar por
     * URL/llamada directa, aunque conozca el id de la solicitud.
     */
    public function test_rf21_a_leader_outside_the_scope_cannot_decide_the_request(): void
    {
        [$evidence, , $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $outsideLeader = $this->userWithRole(RoleName::Leader);
        $otherActivity = Activity::factory()->create();
        $this->leadershipOver($outsideLeader, $period, $programUnit, $otherActivity->id);

        $request = $this->requestExemptionFor($evidence);

        Livewire::actingAs($outsideLeader)->test(ExemptionRequestIndex::class)
            ->call('approve', $request->id)
            ->assertForbidden();

        $this->assertEquals(ExemptionRequestStatus::Pending, $request->fresh()->status);
    }

    /**
     * RF22: el soporte solo lo ven el docente, quien decide, Coordinación
     * y Administrador — un docente sin relación con esta evidencia no.
     */
    public function test_rf22_support_file_visibility_is_limited_to_the_allowed_roles(): void
    {
        [$evidence, $teacher, $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($leader, $period, $programUnit, $activity->id);
        $unrelatedTeacher = $this->userWithRole(RoleName::Teacher);
        $administrator = $this->userWithRole(RoleName::Administrator);

        $file = \Illuminate\Http\UploadedFile::fake()->create('certificado.pdf', 100, 'application/pdf');

        Livewire::actingAs($teacher)
            ->test(EvidenceWorkspace::class, ['evidence' => $evidence])
            ->set('requestReason', ExemptionReason::MastersStudent->value)
            ->set('requestJustification', 'Estoy cursando una maestría.')
            ->set('requestSupportFile', $file)
            ->call('requestExemption')
            ->assertHasNoErrors();

        $request = ExemptionRequest::pendingFor($evidence->fresh());

        $this->assertTrue($teacher->can('view', $request));
        $this->assertTrue($leader->can('view', $request));
        $this->assertTrue($administrator->can('view', $request));
        $this->assertFalse($unrelatedTeacher->can('view', $request));

        $this->actingAs($unrelatedTeacher)
            ->get(route('exemption-requests.support-download', $request))
            ->assertForbidden();

        $this->actingAs($teacher)
            ->get(route('exemption-requests.support-download', $request))
            ->assertOk();
    }

    /**
     * RF23: la auditoría guarda quién solicitó, quién decidió, fecha,
     * motivo y observación.
     */
    public function test_rf23_the_audit_trail_records_who_requested_and_who_decided(): void
    {
        [$evidence, $teacher, $period, $activity, $programUnit] = $this->teacherWithAssignment();
        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipOver($leader, $period, $programUnit, $activity->id);

        $request = $this->requestExemptionFor($evidence, ExemptionReason::Incident);

        $requestedLog = AuditLog::where('action', 'exemption_requested')->where('auditable_id', $request->id)->first();
        $this->assertNotNull($requestedLog);
        $this->assertEquals($teacher->id, $requestedLog->user_id);

        Livewire::actingAs($leader)->test(ExemptionRequestIndex::class)
            ->call('approve', $request->id)
            ->assertHasNoErrors();

        $approvedLog = AuditLog::where('action', 'exemption_request_approved')->where('auditable_id', $request->id)->first();
        $this->assertNotNull($approvedLog);
        $this->assertEquals($leader->id, $approvedLog->user_id);
    }
}
