<?php

namespace Tests\Feature\Distribution;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Distribution\AssignmentForm;
use App\Models\AcademicPeriod;
use App\Models\AuditLog;
use App\Models\EmploymentTypeHourLimit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\TeacherPeriodExtraMinutes;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt 1 (horas con decimales), RF4: la fracción adicional (0,33 = 15 min
 * / 0,66 = 30 min) que Coordinación fija al final de la distribución
 * semanal de un docente en un periodo — ya NO se fija una sola vez: se
 * puede editar o dejar en "Sin fracción" mientras el periodo esté abierto
 * (ver App\Livewire\Distribution\AssignmentForm::saveExtraMinutes()). La
 * confirmación antes de guardar (RF4) es un modal de la vista
 * (<x-confirm-modal>), no algo que una prueba de backend pueda verificar.
 */
class TeacherPeriodExtraMinutesTest extends TestCase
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

    public function test_coordination_can_fix_the_fraction(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '15')
            ->call('saveExtraMinutes')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('teacher_period_extra_minutes', [
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'extra_minutes' => 15,
        ]);
    }

    /**
     * RF4: ya no se fija una sola vez — un segundo guardado con otro valor
     * actualiza la misma fila (no crea una segunda).
     */
    public function test_the_fraction_can_be_changed_after_already_set(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        TeacherPeriodExtraMinutes::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'extra_minutes' => 15,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->assertSet('extraMinutesAlreadySet', true)
            ->set('extraMinutes', '30')
            ->call('saveExtraMinutes')
            ->assertHasNoErrors();

        $this->assertSame(30, TeacherPeriodExtraMinutes::where('user_id', $teacher->id)
            ->where('academic_period_id', $period->id)
            ->value('extra_minutes'));

        $this->assertSame(1, TeacherPeriodExtraMinutes::where('user_id', $teacher->id)
            ->where('academic_period_id', $period->id)
            ->count());
    }

    /**
     * RF4: "dejarla en Sin fracción" — vuelve a 0, la fila sigue
     * existiendo (0 minutos extra es un valor válido, no se borra la
     * fila).
     */
    public function test_the_fraction_can_be_cleared_back_to_none(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        TeacherPeriodExtraMinutes::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'extra_minutes' => 30,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '0')
            ->call('saveExtraMinutes')
            ->assertHasNoErrors();

        $this->assertSame(0, TeacherPeriodExtraMinutes::where('user_id', $teacher->id)
            ->where('academic_period_id', $period->id)
            ->value('extra_minutes'));
    }

    public function test_an_invalid_fraction_value_is_rejected(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '20')
            ->call('saveExtraMinutes')
            ->assertHasErrors('extraMinutes');

        $this->assertDatabaseCount('teacher_period_extra_minutes', 0);
    }

    public function test_setting_the_fraction_is_audited(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '30')
            ->call('saveExtraMinutes');

        $log = AuditLog::where('action', 'created')
            ->where('auditable_type', TeacherPeriodExtraMinutes::class)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
    }

    /**
     * Mismo mecanismo que save(): un periodo Cerrado/Archivado no pasa la
     * regla `Rule::exists(...)->whereIn('status', ['planning','active'])`
     * — el error cae en academic_period_id, igual que en el guardado
     * normal de la asignación.
     */
    public function test_the_fraction_is_rejected_when_the_period_is_closed_or_archived(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Closed]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '15')
            ->call('saveExtraMinutes')
            ->assertHasErrors('academic_period_id');

        $this->assertDatabaseCount('teacher_period_extra_minutes', 0);
    }

    /**
     * RF5/RF7: cambiar la fracción se valida igual que una asignación —
     * si el docente ya está en su tope, subir la fracción se rechaza y no
     * se guarda.
     */
    public function test_increasing_the_fraction_beyond_the_limit_is_rejected(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $teacher->update(['employment_type' => 'tiempo_completo_11m']); // tope 40 h = 53,33 horas académicas
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'assigned_hours' => 53.33,
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '15')
            ->call('saveExtraMinutes')
            ->assertHasErrors('extraMinutes');

        $message = $component->instance()->getErrorBag()->first('extraMinutes');
        $this->assertStringContainsString('53,66 horas académicas', $message);
        $this->assertStringContainsString('53,33', $message);

        $this->assertDatabaseCount('teacher_period_extra_minutes', 0);
    }

    public function test_increasing_the_fraction_within_the_limit_is_accepted(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $teacher->update(['employment_type' => 'tiempo_completo_11m']); // tope 40 h = 53,33 horas académicas

        EmploymentTypeHourLimit::where('employment_type', 'tiempo_completo_11m')->update(['weekly_hour_limit' => 40]);

        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'assigned_hours' => 53,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '15')
            ->call('saveExtraMinutes')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('teacher_period_extra_minutes', [
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'extra_minutes' => 15,
        ]);
    }
}
