<?php

namespace Tests\Feature\Reviews;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceStatus;
use App\Enums\EvidenceType;
use App\Enums\RoleName;
use App\Livewire\Admin\Users\UserIndex;
use App\Livewire\Deliverables\DeliverableForm;
use App\Livewire\Deliverables\DeliverableReviewers;
use App\Livewire\Reviews\ReviewInbox;
use App\Livewire\Reviews\ReviewShow;
use App\Livewire\Reviews\ReviewerWorkloadIndex;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Deliverable;
use App\Models\DeliverableTemplate;
use App\Models\Evidence;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Review;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Notifications\Reviews\ReviewerDeactivatedNotification;
use App\Services\Reviews\ReviewerDistributor;
use App\Services\Reviews\ReviewerResolver;
use App\Services\Reviews\ReviewerWorkloadReport;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt 5 (revisores asignados y reparto): una prueba por cada CA, más
 * RF9/RF15/RF24 (los 3 cambios de este prompt que ningún CA ejercita por
 * sí solo).
 */
class DeliverableReviewersTest extends TestCase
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

    private function leadershipAt(User $user, AcademicPeriod $period, ?int $activityId = null): Leadership
    {
        return Leadership::factory()->create([
            'user_id' => $user->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => ProgramUnit::factory()->create()->id,
            'activity_id' => $activityId,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);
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

    /**
     * CA1: Coordinación asigna un docente sin rol Líder como revisor de un
     * entregable; ese docente ve "Revisión" con solo ese entregable (no el
     * de otro autor, sin ningún revisor asignado ahí).
     */
    public function test_ca1_coordination_assigns_a_non_leader_teacher_who_then_sees_only_that_deliverable(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewer = $this->userWithRole(RoleName::Teacher);
        $author = $this->userWithRole(RoleName::Teacher);
        $otherAuthor = $this->userWithRole(RoleName::Teacher);

        $deliverable = Deliverable::factory()->create();
        $otherDeliverable = Deliverable::factory()->create();

        $evidence = $this->submitEvidence($author, $deliverable);
        $this->submitEvidence($otherAuthor, $otherDeliverable);

        Livewire::actingAs($coordinator)
            ->test(DeliverableReviewers::class, ['deliverable' => $deliverable])
            ->call('addReviewer', $reviewer->id)
            ->call('save');

        $this->assertSame([$reviewer->id], $deliverable->fresh()->reviewers()->pluck('users.id')->all());

        $this->actingAs($reviewer)->get('/reviews')->assertOk();

        Livewire::actingAs($reviewer)
            ->test(ReviewInbox::class)
            ->assertViewHas('pending', fn ($pending) => $pending->count() === 1
                && $pending->first()->id === $evidence->id);
    }

    /**
     * CA2: ese mismo revisor, abriendo por URL otra evidencia del mismo
     * docente (en un entregable donde no es el revisor asignado), recibe
     * 403.
     */
    public function test_ca2_opening_another_evidence_of_the_same_author_by_url_is_forbidden(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewer = $this->userWithRole(RoleName::Teacher);
        $author = $this->userWithRole(RoleName::Teacher);

        $deliverable = Deliverable::factory()->create();
        $otherDeliverable = Deliverable::factory()->create();

        $this->submitEvidence($author, $deliverable);
        $otherEvidence = $this->submitEvidence($author, $otherDeliverable);

        $deliverable->saveReviewers([$reviewer->id], 'shared', [], $coordinator);

        $this->actingAs($reviewer)->get('/reviews/'.$otherEvidence->id)->assertForbidden();
        Livewire::actingAs($reviewer)
            ->test(ReviewShow::class, ['evidence' => $otherEvidence])
            ->assertForbidden();
    }

    /**
     * CA3: la líder de "Docencia" puede asignar revisor en un entregable de
     * su propia actividad, pero no en uno transversal ni en uno de otra
     * actividad fuera de su liderazgo.
     */
    public function test_ca3_a_leader_can_assign_reviewers_only_within_their_own_activity(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $docencia = Activity::factory()->create(['name' => 'Colectivo docente']);
        $extension = Activity::factory()->create(['name' => 'Extensión']);

        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipAt($leader, $period, $docencia->id);

        $ownDeliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $docencia->id,
            'created_by' => $leader->id,
        ]);
        $otherActivityDeliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $extension->id,
        ]);
        $transversalDeliverable = Deliverable::factory()->crossCutting()->create([
            'academic_period_id' => $period->id,
        ]);

        $this->assertTrue(Gate::forUser($leader)->allows('assignReviewers', $ownDeliverable));
        $this->assertTrue(Gate::forUser($leader)->denies('assignReviewers', $otherActivityDeliverable));
        $this->assertTrue(Gate::forUser($leader)->denies('assignReviewers', $transversalDeliverable));
    }

    /**
     * CA4: 64 docentes repartidos entre 15 revisores quedan con 4 o 5 cada
     * uno, y nadie queda como revisor de sí mismo (uno de los destinatarios
     * también está en el pool de revisores).
     */
    public function test_ca4_sixty_four_teachers_split_among_fifteen_reviewers_are_balanced_and_nobody_reviews_themselves(): void
    {
        $recipients = collect(range(1, 64))->map(
            fn (int $i) => User::factory()->make(['id' => $i, 'name' => sprintf('Docente %02d', $i)])
        );
        $reviewers = collect(range(1, 15))->map(
            fn (int $i) => User::factory()->make(['id' => $i, 'name' => sprintf('Docente %02d', $i)])
        );

        $assignment = ReviewerDistributor::distributeEvenly($recipients, $reviewers);

        $this->assertCount(64, $assignment);

        foreach ($assignment as $recipientId => $reviewerId) {
            $this->assertNotSame($recipientId, $reviewerId);
        }

        $counts = collect($assignment)->countBy();
        $this->assertTrue($counts->every(fn (int $count) => $count === 4 || $count === 5));
    }

    /**
     * CA5: un revisor del pool que envía su propia evidencia nunca la
     * decide él mismo — en Compartido, queda excluido y decide el resto del
     * pool; en Repartido, con un pool de un solo revisor que coincide con
     * el destinatario, cae a la cascada normal en vez de asignársela a sí
     * mismo.
     */
    public function test_ca5_a_reviewer_who_submits_their_own_evidence_is_never_its_decider(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewerA = $this->userWithRole(RoleName::Teacher);
        $reviewerB = $this->userWithRole(RoleName::Teacher);

        $deliverableShared = Deliverable::factory()->create();
        $deliverableShared->saveReviewers([$reviewerA->id, $reviewerB->id], 'shared', [], $coordinator);
        $ownEvidence = $this->submitEvidence($reviewerA, $deliverableShared);

        $this->assertSame([$reviewerB->id], ReviewerResolver::reviewersFor($ownEvidence)->pluck('id')->all());
        $this->assertFalse(ReviewerResolver::canReview($reviewerA, $ownEvidence));

        $deliverableSplit = Deliverable::factory()->create();
        $soleSelfEvidence = $this->submitEvidence($reviewerA, $deliverableSplit);
        $deliverableSplit->saveReviewers([$reviewerA->id], 'split', [$reviewerA->id => $reviewerA->id], $coordinator);

        $this->assertFalse(ReviewerResolver::canReview($reviewerA, $soleSelfEvidence->fresh()));
    }

    /**
     * CA6: una vez Coordinación asigna revisores en un entregable, el
     * líder de esa actividad ya no puede cambiarlo (RF6).
     */
    public function test_ca6_a_leader_cannot_change_reviewers_that_coordination_already_set(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $leader = $this->userWithRole(RoleName::Leader);
        $this->leadershipAt($leader, $period, $activity->id);
        $reviewer = $this->userWithRole(RoleName::Teacher);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'created_by' => $leader->id,
        ]);

        $this->assertTrue(Gate::forUser($leader)->allows('assignReviewers', $deliverable));

        $deliverable->saveReviewers([$reviewer->id], 'shared', [], $coordinator);

        $this->assertTrue($deliverable->fresh()->reviewersLockedFor($leader));
        $this->assertTrue(Gate::forUser($leader)->denies('assignReviewers', $deliverable->fresh()));
        $this->assertTrue(Gate::forUser($coordinator)->allows('assignReviewers', $deliverable->fresh()));
    }

    /**
     * CA7: al quitar un revisor con 3 pendientes y 1 aprobada, las 3
     * pendientes se reparten de nuevo entre lo que queda del pool; la
     * aprobada conserva quién la decidió de verdad (el Review histórico no
     * se toca).
     */
    public function test_ca7_removing_a_reviewer_redistributes_only_the_pending_ones_and_keeps_the_approved_deciders(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewerOne = $this->userWithRole(RoleName::Teacher);
        $reviewerTwo = $this->userWithRole(RoleName::Teacher);

        $deliverable = Deliverable::factory()->create();

        $t1 = $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable);
        $t2 = $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable);
        $t3 = $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable);
        $t4 = $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable);

        $deliverable->saveReviewers(
            [$reviewerOne->id, $reviewerTwo->id],
            'split',
            [
                $t1->user_id => $reviewerOne->id,
                $t2->user_id => $reviewerTwo->id,
                $t3->user_id => $reviewerOne->id,
                $t4->user_id => $reviewerTwo->id,
            ],
            $coordinator
        );

        Livewire::actingAs($reviewerTwo)
            ->test(ReviewShow::class, ['evidence' => $t4->fresh()])
            ->call('approve');

        $t4Review = Review::whereHas('version', fn ($q) => $q->where('evidence_id', $t4->id))->sole();
        $this->assertSame($reviewerTwo->id, $t4Review->reviewer_id);

        Livewire::actingAs($coordinator)
            ->test(DeliverableReviewers::class, ['deliverable' => $deliverable])
            ->call('removeReviewer', $reviewerTwo->id)
            ->call('save');

        $deliverable->refresh();
        $this->assertSame(
            [$reviewerOne->id],
            $deliverable->reviewers()->pluck('users.id')->all()
        );

        foreach ([$t1, $t2, $t3] as $pending) {
            $this->assertSame(
                $reviewerOne->id,
                DB::table('deliverable_recipients')
                    ->where('deliverable_id', $deliverable->id)
                    ->where('user_id', $pending->user_id)
                    ->value('reviewer_id')
            );
        }

        $this->assertSame(EvidenceStatus::Approved, $t4->fresh()->status);
        $t4Review->refresh();
        $this->assertSame($reviewerTwo->id, $t4Review->reviewer_id);
    }

    /**
     * CA8: PIERA (bajo "Orientación de curso", liderada por Docencia) tiene
     * como revisor asignado a la líder de "Resultados de aprendizaje" — le
     * llega a ella, no a la líder de Docencia; ella no puede abrir otra
     * evidencia de la misma actividad (p. ej. "Parciales", sin revisor
     * asignado); y su propia PIERA la decide otra persona.
     */
    public function test_ca8_piera_reaches_the_assigned_reviewer_not_the_activitys_own_leader(): void
    {
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $orientacion = Activity::factory()->create(['name' => 'Orientación de curso']);
        $docenciaLeader = $this->userWithRole(RoleName::Leader);
        $leadership = $this->leadershipAt($docenciaLeader, $period, $orientacion->id);

        $resultadosLeader = $this->userWithRole(RoleName::Teacher);
        $coordinator = $this->userWithRole(RoleName::Coordination);

        $piera = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $orientacion->id,
        ]);
        $piera->saveReviewers([$resultadosLeader->id], 'shared', [], $coordinator);

        $teacher = $this->userWithRole(RoleName::Teacher);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $orientacion->id,
            'program_unit_id' => $leadership->program_unit_id,
        ]);
        $pieraEvidence = $this->submitEvidence($teacher, $piera);

        $this->assertSame(
            [$resultadosLeader->id],
            ReviewerResolver::reviewersFor($pieraEvidence)->pluck('id')->all()
        );
        $this->assertFalse(ReviewerResolver::canReview($docenciaLeader, $pieraEvidence));
        $this->assertTrue(ReviewerResolver::canReview($resultadosLeader, $pieraEvidence));

        $parciales = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $orientacion->id,
        ]);
        $parcialesEvidence = $this->submitEvidence($teacher, $parciales);

        $this->assertSame(
            [$docenciaLeader->id],
            ReviewerResolver::reviewersFor($parcialesEvidence)->pluck('id')->all()
        );
        $this->actingAs($resultadosLeader)->get('/reviews/'.$parcialesEvidence->id)->assertForbidden();

        TeacherAssignment::factory()->create([
            'user_id' => $resultadosLeader->id,
            'academic_period_id' => $period->id,
            'activity_id' => $orientacion->id,
            'program_unit_id' => $leadership->program_unit_id,
        ]);
        $resultadosLeaderOwnPiera = $this->submitEvidence($resultadosLeader, $piera);
        $this->assertSame(
            [$docenciaLeader->id],
            ReviewerResolver::reviewersFor($resultadosLeaderOwnPiera->fresh())->pluck('id')->all()
        );
    }

    /**
     * CA9: asignar/guardar revisores nunca cambia destinatarios, estados ni
     * la actividad del entregable, y nunca duplica evidencias.
     */
    public function test_ca9_assigning_reviewers_never_touches_recipients_statuses_activity_or_duplicates_evidence(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewerOne = $this->userWithRole(RoleName::Teacher);
        $reviewerTwo = $this->userWithRole(RoleName::Teacher);

        $deliverable = Deliverable::factory()->create();
        $teachers = collect([
            $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable),
            $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable),
            $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable),
        ]);

        $beforeRecipientIds = $deliverable->recipients()->pluck('users.id')->sort()->values()->all();
        $beforeEvidenceCount = Evidence::where('deliverable_id', $deliverable->id)->count();
        $beforeStatuses = $teachers->mapWithKeys(fn (Evidence $e) => [$e->id => $e->status]);
        $beforeActivityId = $deliverable->activity_id;
        $beforeAcademicPeriodId = $deliverable->academic_period_id;

        $deliverable->saveReviewers(
            [$reviewerOne->id, $reviewerTwo->id],
            'split',
            $teachers->mapWithKeys(fn (Evidence $e, int $i) => [$e->user_id => $i % 2 === 0 ? $reviewerOne->id : $reviewerTwo->id])->all(),
            $coordinator
        );

        $deliverable->refresh();

        $this->assertSame($beforeRecipientIds, $deliverable->recipients()->pluck('users.id')->sort()->values()->all());
        $this->assertSame($beforeEvidenceCount, Evidence::where('deliverable_id', $deliverable->id)->count());
        $this->assertSame($beforeActivityId, $deliverable->activity_id);
        $this->assertSame($beforeAcademicPeriodId, $deliverable->academic_period_id);

        foreach ($teachers as $evidence) {
            $this->assertSame($beforeStatuses[$evidence->id], $evidence->fresh()->status);
        }
    }

    /**
     * CA10: la tabla de carga (Coordinación) nunca resuelve evidencia por
     * evidencia — son 2 consultas agregadas fijas, sin importar cuántas
     * evidencias existan.
     */
    public function test_ca10_workload_report_and_review_inbox_use_a_bounded_number_of_queries(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewer = $this->userWithRole(RoleName::Teacher);

        for ($i = 0; $i < 20; $i++) {
            $deliverable = Deliverable::factory()->create();
            $deliverable->saveReviewers([$reviewer->id], 'shared', [], $coordinator);
            $this->submitEvidence($this->userWithRole(RoleName::Teacher), $deliverable);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        ReviewerWorkloadReport::build();
        $workloadQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(2, $workloadQueryCount, "Se esperaban exactamente 2 consultas agregadas, hubo {$workloadQueryCount}.");

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($reviewer)->test(ReviewInbox::class);
        $inboxQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(15, $inboxQueryCount, "Se esperaban menos de 15 consultas independientemente del número de evidencias, hubo {$inboxQueryCount}.");

        Livewire::actingAs($coordinator)->test(ReviewerWorkloadIndex::class)->assertOk();
    }

    /**
     * RF9: la propuesta de revisores de una plantilla se copia al entregable
     * nuevo creado a partir de ella, una sola vez.
     */
    public function test_rf9_a_templates_proposed_reviewer_pool_copies_to_a_new_deliverable_created_from_it(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $reviewer = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        TeacherAssignment::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        $template = DeliverableTemplate::factory()->create();
        $template->syncReviewers([$reviewer->id], 'shared');

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('template_id', $template->id)
            ->set('academic_period_id', $period->id)
            ->set('scope_type', 'activity')
            ->set('activity_id', $activity->id)
            ->set($this->baseFormState())
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Entregable de prueba')->first();

        $this->assertNotNull($deliverable);
        $this->assertSame([$reviewer->id], $deliverable->reviewers()->pluck('users.id')->all());
        $this->assertSame('shared', $deliverable->reviewer_sharing_mode);
    }

    /**
     * RF15: si el revisor puntual de un destinatario (modo Repartido) se
     * desactiva, sus pendientes siguen el orden normal (cae a la cascada de
     * líderes/Coordinación) y nadie queda sin revisor.
     */
    public function test_rf15_a_deactivated_reviewers_pending_items_fall_through_to_the_next_level(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewer = $this->userWithRole(RoleName::Teacher);
        $teacher = $this->userWithRole(RoleName::Teacher);

        $deliverable = Deliverable::factory()->create();
        $evidence = $this->submitEvidence($teacher, $deliverable);

        $deliverable->saveReviewers([$reviewer->id], 'split', [$teacher->id => $reviewer->id], $coordinator);

        $this->assertSame([$reviewer->id], ReviewerResolver::reviewersFor($evidence->fresh())->pluck('id')->all());

        $reviewer->update(['is_active' => false]);

        $this->assertSame([$coordinator->id], ReviewerResolver::reviewersFor($evidence->fresh())->pluck('id')->all());
    }

    /**
     * RF15: al desactivar a un revisor (por el administrador, desde el
     * listado de usuarios), se avisa a quien lo había puesto en el pool
     * de cada entregable donde seguía estando.
     */
    public function test_rf15_deactivating_a_reviewer_notifies_whoever_assigned_them(): void
    {
        Notification::fake();

        $admin = $this->userWithRole(RoleName::Administrator);
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewer = $this->userWithRole(RoleName::Teacher);

        $deliverable = Deliverable::factory()->create();
        $deliverable->saveReviewers([$reviewer->id], 'shared', [], $coordinator);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $reviewer);

        $this->assertFalse($reviewer->fresh()->is_active);

        Notification::assertSentTo(
            $coordinator,
            ReviewerDeactivatedNotification::class,
            fn ($notification) => true
        );
    }

    /**
     * RF24: guardar revisores audita quién asignó, a quién, en qué
     * entregable, y el valor anterior y nuevo del pool y del modo.
     */
    public function test_rf24_saving_reviewers_records_who_assigned_to_whom_and_the_previous_and_new_value(): void
    {
        $coordinator = $this->userWithRole(RoleName::Coordination);
        $reviewer = $this->userWithRole(RoleName::Teacher);
        $deliverable = Deliverable::factory()->create();

        $this->actingAs($coordinator);
        $deliverable->saveReviewers([$reviewer->id], 'shared', [], $coordinator);

        $log = AuditLog::where('action', 'deliverable_reviewers_changed')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertSame($coordinator->id, $log->user_id);
        $this->assertSame($deliverable->getMorphClass(), $log->auditable_type);
        $this->assertSame($deliverable->id, $log->auditable_id);
        $this->assertSame([], $log->metadata['previous_reviewer_ids']);
        $this->assertSame([$reviewer->id], $log->metadata['reviewer_ids']);
        $this->assertNull($log->metadata['previous_sharing_mode']);
        $this->assertSame('shared', $log->metadata['sharing_mode']);
    }
}
