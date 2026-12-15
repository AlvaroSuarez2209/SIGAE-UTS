<?php

namespace Tests\Feature\Leaderships;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceStatus;
use App\Enums\RoleName;
use App\Livewire\Dashboard;
use App\Livewire\Leaderships\LeadershipIndex;
use App\Livewire\Reviews\ReviewShow;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Notifications\Leadership\LeadershipAssignedNotification;
use App\Notifications\Leadership\LeadershipReplacedNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Segunda revisión de la directora, punto 5 (fase D): Coordinación puede
 * designar o reemplazar a un líder desde el aplicativo mientras el
 * periodo esté abierto — ver LeadershipIndex::openReplace()/confirmReplace().
 */
class LeadershipReplaceTest extends TestCase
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
     * Docente con una asignación real (periodo activo, programa,
     * actividad) y un líder vigente con alcance de todo el programa
     * desde hace un mes — el ámbito que se reemplaza en la mayoría de
     * estas pruebas.
     */
    private function scopeWithVigenteLeader(): array
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $oldLeader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        $leadership = Leadership::factory()->create([
            'user_id' => $oldLeader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        return compact('coordination', 'teacher', 'oldLeader', 'period', 'activity', 'programUnit', 'leadership');
    }

    private function submittedEvidence(User $teacher, AcademicPeriod $period, Activity $activity): Evidence
    {
        $evidence = Evidence::factory()->create([
            'user_id' => $teacher->id,
            'status' => EvidenceStatus::Pending,
            'deliverable_id' => Deliverable::factory()->create([
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ])->id,
        ]);

        $version = $evidence->startOrGetDraftVersion($teacher);
        $version->update(['description' => 'Contenido de prueba']);
        $evidence->submitCurrentVersion();

        return $evidence->fresh();
    }

    public function test_coordination_can_replace_the_vigente_leader(): void
    {
        Notification::fake();

        ['coordination' => $coordination, 'oldLeader' => $oldLeader, 'leadership' => $leadership] = $this->scopeWithVigenteLeader();
        $newLeader = $this->userWithRole(RoleName::Leader);

        $effectiveDate = now()->addWeek()->toDateString();

        Livewire::actingAs($coordination)
            ->test(LeadershipIndex::class)
            ->call('openReplace', $leadership)
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', $effectiveDate)
            ->set('replace_reason', 'El líder anterior se retiró.')
            ->call('confirmReplace')
            ->assertHasNoErrors();

        $leadership->refresh();
        $this->assertSame(now()->addWeek()->subDay()->toDateString(), $leadership->ends_at->toDateString());

        $newLeadership = Leadership::where('user_id', $newLeader->id)->first();
        $this->assertNotNull($newLeadership);
        $this->assertSame($leadership->program_unit_id, $newLeadership->program_unit_id);
        $this->assertNull($newLeadership->activity_id);
        $this->assertSame($leadership->academic_period_id, $newLeadership->academic_period_id);
        $this->assertSame($effectiveDate, $newLeadership->starts_at->toDateString());
        $this->assertNull($newLeadership->ends_at);

        $this->assertTrue($newLeader->fresh()->hasRole(RoleName::Leader));

        Notification::assertSentTo($newLeader, LeadershipAssignedNotification::class);
        Notification::assertSentTo($coordination, LeadershipReplacedNotification::class);

        $log = AuditLog::where('action', 'leadership_replaced')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($oldLeader->name, $log->metadata['previous_leader']);
        $this->assertSame($newLeader->name, $log->metadata['new_leader']);
        $this->assertSame('El líder anterior se retiró.', $log->metadata['reason']);
    }

    public function test_replacing_grants_the_leader_role_to_a_user_who_did_not_have_it(): void
    {
        Notification::fake();

        $data = $this->scopeWithVigenteLeader();
        $plainTeacher = $this->userWithRole(RoleName::Teacher);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $plainTeacher->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasNoErrors();

        $this->assertTrue($plainTeacher->fresh()->hasRole(RoleName::Leader));
        $this->assertTrue($plainTeacher->fresh()->hasRole(RoleName::Teacher));
    }

    /**
     * "Si no hay líder vigente en el ámbito, la acción es «Designar
     * líder»" — mismo flujo, sin liderazgo previo que finalizar.
     */
    public function test_designating_a_leader_when_none_is_currently_vigente(): void
    {
        Notification::fake();

        $data = $this->scopeWithVigenteLeader();
        // El único liderazgo del ámbito ya terminó — nadie lo cubre hoy.
        $data['leadership']->update(['ends_at' => now()->subDay()->toDateString()]);
        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasNoErrors();

        $newLeadership = Leadership::where('user_id', $newLeader->id)->first();
        $this->assertNotNull($newLeadership);
        $this->assertNull($newLeadership->ends_at);

        $log = AuditLog::where('action', 'leadership_replaced')->latest('id')->first();
        $this->assertArrayNotHasKey('previous_leader', $log->metadata);
    }

    public function test_new_leader_can_review_a_pending_evidence_submitted_before_the_effective_date(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $evidence = $this->submittedEvidence($data['teacher'], $data['period'], $data['activity']);
        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasNoErrors();

        Livewire::actingAs($newLeader)
            ->test(ReviewShow::class, ['evidence' => $evidence])
            ->call('approve')
            ->assertHasNoErrors();

        $this->assertSame(EvidenceStatus::Approved, $evidence->fresh()->status);
    }

    public function test_previous_leader_can_no_longer_review_after_being_replaced(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $evidence = $this->submittedEvidence($data['teacher'], $data['period'], $data['activity']);
        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasNoErrors();

        $this->assertFalse(Gate::forUser($data['oldLeader'])->allows('review', $evidence));
    }

    public function test_review_history_keeps_the_original_reviewer_after_leadership_ends(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $evidence = $this->submittedEvidence($data['teacher'], $data['period'], $data['activity']);

        $evidence->approveCurrentReview($data['oldLeader'], 'Todo en orden.');

        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasNoErrors();

        $review = $evidence->fresh()->reviews()->latest('id')->first();
        $this->assertSame($data['oldLeader']->id, $review->reviewer_id);
        $this->assertSame($data['oldLeader']->name, $review->reviewer->name);
    }

    public function test_cannot_replace_leader_in_a_closed_period(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $data['period']->update(['status' => AcademicPeriodStatus::Closed]);
        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasErrors('replace_effective_date');

        $this->assertDatabaseCount('leaderships', 1);
        $this->assertNull($data['leadership']->fresh()->ends_at);
    }

    public function test_replacing_does_not_leave_two_open_ended_leaderships_for_the_same_scope(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasNoErrors();

        $openEnded = Leadership::where('program_unit_id', $data['programUnit']->id)
            ->where('academic_period_id', $data['period']->id)
            ->whereNull('activity_id')
            ->whereNull('ends_at')
            ->count();

        $this->assertSame(1, $openEnded);
    }

    /**
     * El panel de liderazgo del Dashboard cuenta evidencias únicas (no
     * filas duplicadas por el join a liderazgos) — confirma que el
     * traspaso se refleja ahí: el líder anterior deja de verla, el
     * nuevo la ve, cada uno contándola una sola vez.
     */
    public function test_leader_panel_pending_review_count_reflects_the_handoff(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $this->submittedEvidence($data['teacher'], $data['period'], $data['activity']);
        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['oldLeader'])
            ->test(Dashboard::class)
            ->set('periodFilter', $data['period']->id)
            ->assertViewHas('leaderPanel', fn ($panel) => $panel['pendingReviewCount'] === 1);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasNoErrors();

        Livewire::actingAs($data['oldLeader']->fresh())
            ->test(Dashboard::class)
            ->set('periodFilter', $data['period']->id)
            ->assertViewHas('leaderPanel', fn ($panel) => $panel === null || $panel['pendingReviewCount'] === 0);

        Livewire::actingAs($newLeader)
            ->test(Dashboard::class)
            ->set('periodFilter', $data['period']->id)
            ->assertViewHas('leaderPanel', fn ($panel) => $panel['pendingReviewCount'] === 1);
    }

    /**
     * "No permitas borrar al usuario con revisiones": no hay ninguna
     * función de borrado de usuarios en toda la aplicación (se
     * desactivan, nunca se eliminan) — esta prueba confirma que, aunque
     * alguien lo intentara a nivel de base de datos, la restricción
     * reviewer_id→users (restrictOnDelete) lo bloquea.
     */
    public function test_cannot_delete_a_user_with_reviews_at_the_database_level(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $evidence = $this->submittedEvidence($data['teacher'], $data['period'], $data['activity']);
        $evidence->approveCurrentReview($data['oldLeader'], 'Aprobada.');

        $this->expectException(\Illuminate\Database\QueryException::class);

        $data['oldLeader']->delete();
    }

    public function test_effective_date_cannot_be_before_the_current_leaderships_start(): void
    {
        $data = $this->scopeWithVigenteLeader();
        $newLeader = $this->userWithRole(RoleName::Leader);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', $data['leadership']->starts_at->subDay()->toDateString())
            ->call('confirmReplace')
            ->assertHasErrors('replace_effective_date');

        $this->assertDatabaseCount('leaderships', 1);
    }

    public function test_teacher_cannot_access_the_leadership_index_to_replace_anyone(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)->get('/leaderships')->assertForbidden();
    }

    /**
     * Ajustes 15-dic, prompt 4, punto 4: elegir como "nuevo líder" a quien
     * ya es el líder vigente no traslapa por fecha (el vigente cerraría el
     * día antes de que el "nuevo" empezara) — se bloquea con un chequeo
     * directo, aparte de Leadership::overlapping(), y no se toca nada.
     */
    public function test_cannot_replace_the_vigente_leader_with_themselves(): void
    {
        $data = $this->scopeWithVigenteLeader();

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $data['oldLeader']->id)
            ->set('replace_effective_date', now()->addWeek()->toDateString())
            ->call('confirmReplace')
            ->assertHasErrors('replace_user_id');

        $this->assertDatabaseCount('leaderships', 1);
        $this->assertNull($data['leadership']->fresh()->ends_at);
    }

    /**
     * Rama "Designar" (sin liderazgo vigente que cerrar): mismo chequeo de
     * duplicado que LeadershipForm::save() — si la persona elegida ya
     * tiene OTRO liderazgo que cubre este mismo ámbito en la fecha
     * efectiva (aunque no esté "abierto" con ends_at nulo), se bloquea.
     */
    public function test_cannot_designate_a_leader_who_already_covers_the_scope_on_the_effective_date(): void
    {
        $data = $this->scopeWithVigenteLeader();
        // El único liderazgo del ámbito ya terminó — nadie lo cubre hoy
        // según openLeadershipForScope(), así que la acción es "Designar".
        $data['leadership']->update(['ends_at' => now()->subDay()->toDateString()]);

        $newLeader = $this->userWithRole(RoleName::Leader);
        // Liderazgo YA existente del candidato sobre el mismo ámbito, con
        // fecha de fin futura (no nula) — por eso openLeadershipForScope()
        // no lo cuenta como "vigente abierto", pero sigue cubriendo hoy.
        Leadership::factory()->create([
            'user_id' => $newLeader->id,
            'academic_period_id' => $data['period']->id,
            'program_unit_id' => $data['programUnit']->id,
            'activity_id' => null,
            'starts_at' => now()->subWeek(),
            'ends_at' => now()->addMonth(),
        ]);

        Livewire::actingAs($data['coordination'])
            ->test(LeadershipIndex::class)
            ->call('openReplace', $data['leadership'])
            ->set('replace_user_id', $newLeader->id)
            ->set('replace_effective_date', now()->toDateString())
            ->call('confirmReplace')
            ->assertHasErrors('replace_user_id');

        $this->assertDatabaseCount('leaderships', 2);
    }
}
