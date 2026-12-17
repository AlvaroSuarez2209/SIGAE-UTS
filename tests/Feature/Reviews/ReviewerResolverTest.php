<?php

namespace Tests\Feature\Reviews;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceStatus;
use App\Enums\RoleName;
use App\Livewire\Reviews\ReviewShow;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Component;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\Subcomponent;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\Leaderships\LeadershipRoleSync;
use App\Services\Reviews\ReviewerResolver;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt 2 (líderes por actividad y orden de revisión): una prueba por cada
 * CA del prompt, más una tabla de casos para el orden de RF8
 * (App\Services\Reviews\ReviewerResolver).
 */
class ReviewerResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function userWithRole(RoleName $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('name', $role->value)->first());

        return $user;
    }

    private function submitEvidence(User $teacher, Deliverable $deliverable): Evidence
    {
        $evidence = Evidence::factory()->create([
            'user_id' => $teacher->id,
            'deliverable_id' => $deliverable->id,
            'status' => EvidenceStatus::Pending,
        ]);

        $version = $evidence->startOrGetDraftVersion($teacher);
        $version->update(['description' => 'Contenido de prueba']);
        $evidence->submitCurrentVersion();

        return $evidence->fresh();
    }

    private function leadershipAt(
        User $user,
        AcademicPeriod $period,
        ProgramUnit $programUnit,
        ?int $activityId = null,
        ?int $subcomponentId = null,
        ?int $componentId = null,
        ?string $startsAt = null,
        ?string $endsAt = null,
    ): Leadership {
        return Leadership::factory()->create([
            'user_id' => $user->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => $activityId,
            'subcomponent_id' => $subcomponentId,
            'component_id' => $componentId,
            'starts_at' => $startsAt ?? now()->subMonth(),
            'ends_at' => $endsAt,
        ]);
    }

    /**
     * Tabla de casos para el orden de RF8: con un líder vigente en cada uno
     * de los 4 niveles a la vez, gana siempre el más específico; al
     * finalizar ese nivel, pasa al siguiente, y al finalizar los 4, pasa a
     * Coordinación y, si tampoco hay Coordinación, a Administrador (RF14).
     *
     * | Nivel vigente más específico       | Revisor esperado       |
     * |-------------------------------------|-------------------------|
     * | Actividad                            | líder de actividad      |
     * | Subcomponente (sin líder de actividad)| líder de subcomponente |
     * | Componente (sin los 2 anteriores)    | líder de componente     |
     * | Programa (sin los 3 anteriores)      | líder de programa       |
     * | Ninguno (los 4 terminados)            | Coordinación            |
     * | Ninguno + sin Coordinación activa    | Administrador            |
     */
    public function test_rf8_reviewer_order_falls_through_each_level_in_turn(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $component = Component::factory()->create();
        $subcomponent = Subcomponent::factory()->create(['component_id' => $component->id]);
        $activity = Activity::factory()->create(['component_id' => $component->id, 'subcomponent_id' => $subcomponent->id]);

        $teacher = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);
        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = $this->submitEvidence($teacher, $deliverable);

        $leaderActivity = $this->userWithRole(RoleName::Leader);
        $leaderSubcomponent = $this->userWithRole(RoleName::Leader);
        $leaderComponent = $this->userWithRole(RoleName::Leader);
        $leaderProgram = $this->userWithRole(RoleName::Leader);
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $administrator = $this->userWithRole(RoleName::Administrator);

        $leadershipActivity = $this->leadershipAt($leaderActivity, $period, $programUnit, activityId: $activity->id);
        $leadershipSubcomponent = $this->leadershipAt($leaderSubcomponent, $period, $programUnit, subcomponentId: $subcomponent->id);
        $leadershipComponent = $this->leadershipAt($leaderComponent, $period, $programUnit, componentId: $component->id);
        $leadershipProgram = $this->leadershipAt($leaderProgram, $period, $programUnit);

        $this->assertSame([$leaderActivity->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());

        $leadershipActivity->update(['ends_at' => now()->subDay()]);
        $this->assertSame([$leaderSubcomponent->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());

        $leadershipSubcomponent->update(['ends_at' => now()->subDay()]);
        $this->assertSame([$leaderComponent->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());

        $leadershipComponent->update(['ends_at' => now()->subDay()]);
        $this->assertSame([$leaderProgram->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());

        $leadershipProgram->update(['ends_at' => now()->subDay()]);
        $this->assertSame([$coordinator->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());

        $coordinator->roles()->detach(Role::where('name', RoleName::Coordination->value)->first());
        $this->assertSame([$administrator->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());
    }

    /**
     * CA1: con una líder de Extensión (componente) y otra de todo el
     * programa, una evidencia de Emprendimiento (actividad dentro de
     * Extensión) llega solo a la de Extensión — el ámbito más específico
     * gana sobre el más amplio.
     */
    public function test_ca1_the_more_specific_component_leader_wins_over_the_whole_program_leader(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $extension = Component::factory()->create(['name' => 'Extensión']);
        $emprendimiento = Activity::factory()->create(['component_id' => $extension->id, 'name' => 'Emprendimiento']);

        $teacher = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $emprendimiento->id,
            'program_unit_id' => $programUnit->id,
        ]);
        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $emprendimiento->id]);
        $evidence = $this->submitEvidence($teacher, $deliverable);

        $leaderExtension = $this->userWithRole(RoleName::Leader);
        $leaderProgram = $this->userWithRole(RoleName::Leader);
        $this->leadershipAt($leaderExtension, $period, $programUnit, componentId: $extension->id);
        $this->leadershipAt($leaderProgram, $period, $programUnit);

        $reviewers = ReviewerResolver::reviewersFor($evidence);

        $this->assertSame([$leaderExtension->id], $reviewers->pluck('id')->all());
        $this->assertTrue(ReviewerResolver::canReview($leaderExtension, $evidence));
        $this->assertFalse(ReviewerResolver::canReview($leaderProgram, $evidence));
    }

    /**
     * CA2: "Resultados de aprendizaje" tiene un solo docente con horas (6).
     * Si además es su único líder, su informe llega al siguiente nivel
     * (Coordinación, aquí sin ningún otro líder) y no puede aprobarlo ni
     * por la URL (403 al abrir ReviewShow).
     */
    public function test_ca2_sole_teacher_who_is_also_sole_leader_cannot_review_their_own_evidence(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create(['name' => 'Resultados de aprendizaje']);

        $teacherLeader = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacherLeader->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 6,
        ]);
        $this->leadershipAt($teacherLeader, $period, $programUnit, activityId: $activity->id);
        LeadershipRoleSync::syncFor($teacherLeader->fresh());

        $coordinator = $this->userWithRole(RoleName::Coordination);

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = $this->submitEvidence($teacherLeader, $deliverable);

        $reviewers = ReviewerResolver::reviewersFor($evidence);
        $this->assertSame([$coordinator->id], $reviewers->pluck('id')->all());
        $this->assertFalse(ReviewerResolver::canReview($teacherLeader, $evidence));

        $this->actingAs($teacherLeader)->get('/reviews/'.$evidence->id)->assertForbidden();
        Livewire::actingAs($teacherLeader)
            ->test(ReviewShow::class, ['evidence' => $evidence])
            ->assertForbidden();
    }

    /**
     * CA3: dos líderes en la misma actividad ("Colectivo docente"); si uno
     * entrega (es el autor), revisa el otro.
     */
    public function test_ca3_when_one_of_two_leaders_is_the_author_the_other_leader_reviews(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create(['name' => 'Colectivo docente']);

        $leaderOne = $this->userWithRole(RoleName::Teacher);
        $leaderTwo = $this->userWithRole(RoleName::Leader);

        TeacherAssignment::factory()->create([
            'user_id' => $leaderOne->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);
        $this->leadershipAt($leaderOne, $period, $programUnit, activityId: $activity->id);
        $this->leadershipAt($leaderTwo, $period, $programUnit, activityId: $activity->id);

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = $this->submitEvidence($leaderOne, $deliverable);

        $reviewers = ReviewerResolver::reviewersFor($evidence);

        $this->assertSame([$leaderTwo->id], $reviewers->pluck('id')->all());
        $this->assertFalse(ReviewerResolver::canReview($leaderOne, $evidence));
        $this->assertTrue(ReviewerResolver::canReview($leaderTwo, $evidence));
    }

    /**
     * CA4: una evidencia de PAD (Activity::no_leader) llega a la
     * coordinación aunque exista un líder de todo el programa.
     */
    public function test_ca4_a_no_leader_activity_always_goes_to_coordination_even_with_a_whole_program_leader(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $pad = Activity::factory()->create(['name' => 'PAD', 'no_leader' => true]);

        $teacher = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $pad->id,
            'program_unit_id' => $programUnit->id,
        ]);

        $leaderProgram = $this->userWithRole(RoleName::Leader);
        $this->leadershipAt($leaderProgram, $period, $programUnit);
        $coordinator = $this->userWithRole(RoleName::Coordination);

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $pad->id]);
        $evidence = $this->submitEvidence($teacher, $deliverable);

        $reviewers = ReviewerResolver::reviewersFor($evidence);

        $this->assertSame([$coordinator->id], $reviewers->pluck('id')->all());
        $this->assertFalse(ReviewerResolver::canReview($leaderProgram, $evidence));
    }

    /**
     * CA5: una evidencia transversal (sin actividad) llega a la
     * coordinación, sin importar los liderazgos que existan.
     */
    public function test_ca5_a_cross_cutting_evidence_goes_to_coordination(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();

        $teacher = $this->userWithRole(RoleName::Teacher);
        $leaderProgram = $this->userWithRole(RoleName::Leader);
        $this->leadershipAt($leaderProgram, $period, $programUnit);
        $coordinator = $this->userWithRole(RoleName::Coordination);

        $deliverable = Deliverable::factory()->crossCutting()->create(['academic_period_id' => $period->id]);
        $evidence = $this->submitEvidence($teacher, $deliverable);

        $reviewers = ReviewerResolver::reviewersFor($evidence);

        $this->assertSame([$coordinator->id], $reviewers->pluck('id')->all());
    }

    /**
     * CA6: al finalizar un liderazgo, sus pendientes pasan al siguiente
     * revisor — sin tocar la evidencia, solo por ser la resolución
     * siempre dinámica (nunca cacheada).
     */
    public function test_ca6_ending_a_leadership_moves_its_pending_evidence_to_the_next_reviewer(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();

        $teacher = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        $leader = $this->userWithRole(RoleName::Leader);
        $leadership = $this->leadershipAt($leader, $period, $programUnit, activityId: $activity->id);
        $coordinator = $this->userWithRole(RoleName::Coordination);

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = $this->submitEvidence($teacher, $deliverable);

        $this->assertSame([$leader->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());

        $leadership->update(['ends_at' => now()->subDay()]);
        LeadershipRoleSync::syncFor($leader->fresh());

        $this->assertSame(EvidenceStatus::Submitted, $evidence->fresh()->status);
        $this->assertSame([$coordinator->id], ReviewerResolver::reviewersFor($evidence->fresh())->pluck('id')->all());
        $this->assertFalse(ReviewerResolver::canReview($leader, $evidence->fresh()));
    }

    /**
     * CA7: un docente nombrado líder sigue viendo sus propios entregables
     * — LeadershipRoleSync nunca le quita el rol Docente, y la policy de
     * edición de su propia evidencia solo exige ser el dueño.
     */
    public function test_ca7_a_teacher_named_leader_keeps_seeing_their_own_deliverables(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();

        $teacher = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        $otherActivity = Activity::factory()->create();
        $this->leadershipAt($teacher, $period, $programUnit, activityId: $otherActivity->id);
        LeadershipRoleSync::syncFor($teacher->fresh());

        $teacher->refresh();
        $this->assertTrue($teacher->hasRole(RoleName::Teacher));
        $this->assertTrue($teacher->hasRole(RoleName::Leader));

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $deliverable->id]);

        $this->assertTrue(Gate::forUser($teacher)->allows('update', $evidence));
        $this->assertTrue($evidence->isViewableBy($teacher));
    }

    /**
     * CA8: una evidencia enviada antes de que empiece el liderazgo llega a
     * la coordinación; si sigue pendiente cuando el liderazgo empieza,
     * pasa al líder (igual que los 24 liderazgos actuales, que empiezan el
     * 25 ene 2027).
     */
    public function test_ca8_evidence_submitted_before_the_leadership_starts_goes_to_coordination_then_to_the_leader(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();

        $teacher = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        $leader = $this->userWithRole(RoleName::Leader);
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $leadershipStart = now()->addMonth()->startOfDay();
        $this->leadershipAt($leader, $period, $programUnit, activityId: $activity->id, startsAt: $leadershipStart->toDateString());

        $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $evidence = $this->submitEvidence($teacher, $deliverable);

        $this->assertSame([$coordinator->id], ReviewerResolver::reviewersFor($evidence)->pluck('id')->all());

        Carbon::setTestNow($leadershipStart);

        $this->assertSame([$leader->id], ReviewerResolver::reviewersFor($evidence->fresh())->pluck('id')->all());
    }
}
