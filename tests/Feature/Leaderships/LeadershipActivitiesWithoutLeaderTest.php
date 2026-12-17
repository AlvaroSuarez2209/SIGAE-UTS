<?php

namespace Tests\Feature\Leaderships;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Leaderships\LeadershipIndex;
use App\Models\AcademicPeriod;
use App\Models\Activity;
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
 * Prompt 2 (líderes por actividad y orden de revisión), RF7: mostrar una
 * lista de actividades sin líder, con la nota "revisa la coordinación".
 */
class LeadershipActivitiesWithoutLeaderTest extends TestCase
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

    public function test_lists_an_activity_with_no_leadership_at_all_for_the_filtered_period(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create(['name' => 'Tutorías']);

        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipIndex::class)
            ->set('periodFilter', $period->id)
            ->assertViewHas('activitiesWithoutLeader', fn ($list) => $list->count() === 1
                && $list->first()['activity']->id === $activity->id)
            ->assertSee('Actividades sin líder')
            ->assertSee('Tutorías')
            ->assertSee('revisa la coordinación');
    }

    public function test_does_not_list_an_activity_already_covered_by_a_vigente_leader(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();

        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipIndex::class)
            ->set('periodFilter', $period->id)
            ->assertViewHas('activitiesWithoutLeader', fn ($list) => $list->isEmpty());
    }

    /**
     * RF10: PAD, Capacitación y Preparación de clase (Activity::no_leader)
     * siguen apareciendo en esta lista aunque exista un líder de todo el
     * programa — la coordinación siempre las revisa, nunca un líder.
     */
    public function test_lists_a_no_leader_activity_even_with_a_whole_program_leader(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $pad = Activity::factory()->create(['name' => 'PAD', 'no_leader' => true]);

        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $pad->id,
            'program_unit_id' => $programUnit->id,
        ]);
        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipIndex::class)
            ->set('periodFilter', $period->id)
            ->assertViewHas('activitiesWithoutLeader', fn ($list) => $list->count() === 1
                && $list->first()['activity']->id === $pad->id);
    }

    public function test_shows_nothing_when_no_specific_period_is_filtered(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();

        TeacherAssignment::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipIndex::class)
            ->set('periodFilter', null)
            ->assertViewHas('activitiesWithoutLeader', fn ($list) => $list->isEmpty())
            ->assertDontSee('Actividades sin líder');
    }
}
