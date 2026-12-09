<?php

namespace Tests\Feature\Distribution;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Distribution\AssignmentForm;
use App\Models\AcademicPeriod;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\TeacherPeriodExtraMinutes;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Segunda revisión de la directora, punto 5: la fracción adicional
 * (0,33 = 15 min / 0,66 = 30 min) que Coordinación fija al final de la
 * distribución semanal de un docente en un periodo — una vez por
 * docente+periodo, nunca editable después (ver
 * App\Livewire\Distribution\AssignmentForm::saveExtraMinutes()).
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

    public function test_coordination_can_fix_the_fraction_once(): void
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
     * "La fracción solo se puede fijar una vez" — un segundo intento
     * (incluso con un valor distinto) se rechaza, nunca la sobrescribe.
     */
    public function test_the_fraction_cannot_be_changed_once_already_set(): void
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
            ->assertHasErrors('extraMinutes');

        $this->assertSame(15, TeacherPeriodExtraMinutes::where('user_id', $teacher->id)
            ->where('academic_period_id', $period->id)
            ->value('extra_minutes'));

        $this->assertSame(1, TeacherPeriodExtraMinutes::where('user_id', $teacher->id)
            ->where('academic_period_id', $period->id)
            ->count());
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
}
