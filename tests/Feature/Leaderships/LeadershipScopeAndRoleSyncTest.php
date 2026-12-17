<?php

namespace Tests\Feature\Leaderships;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Leaderships\LeadershipForm;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Component;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\Subcomponent;
use App\Models\User;
use App\Services\Leaderships\LeadershipRoleSync;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt 2 (líderes por actividad y orden de revisión):
 * - RF1 (4 ámbitos) y RF2 (varias actividades en un mismo formulario).
 * - RF4 (cualquier docente activo; se le agrega el rol Líder al
 *   nombrarlo y se le quita al terminar su último liderazgo vigente,
 *   sin perder nunca el rol Docente).
 * - RF6 (liderazgo repetido) extendido a los 4 ámbitos, no solo
 *   actividad/programa (ya cubierto en LeadershipTest).
 */
class LeadershipScopeAndRoleSyncTest extends TestCase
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

    /**
     * RF2: en un mismo formulario, elegir varias actividades para un
     * líder — debe crear una fila de liderazgo por actividad elegida.
     */
    public function test_rf2_creating_with_several_activities_creates_one_leadership_row_each(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $component = Component::factory()->create();
        $activityA = Activity::factory()->create(['component_id' => $component->id]);
        $activityB = Activity::factory()->create(['component_id' => $component->id]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('scopeType', 'activity')
            ->set('component_id', $component->id)
            ->set('activity_ids', [$activityA->id, $activityB->id])
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('leaderships', 2);
        $this->assertDatabaseHas('leaderships', ['user_id' => $teacher->id, 'activity_id' => $activityA->id]);
        $this->assertDatabaseHas('leaderships', ['user_id' => $teacher->id, 'activity_id' => $activityB->id]);
    }

    /**
     * RF1: también se puede liderar un componente completo o un
     * subcomponente completo, no solo una actividad o todo el programa.
     */
    public function test_rf1_can_create_a_leadership_at_the_component_or_subcomponent_level(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leaderA = $this->userWithRole(RoleName::Teacher);
        $leaderB = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $component = Component::factory()->create();
        $subcomponent = Subcomponent::factory()->create(['component_id' => $component->id]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leaderA->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('scopeType', 'component')
            ->set('scope_component_id', $component->id)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('leaderships', [
            'user_id' => $leaderA->id,
            'component_id' => $component->id,
            'subcomponent_id' => null,
            'activity_id' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leaderB->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('scopeType', 'subcomponent')
            ->set('component_id', $component->id)
            ->set('scope_subcomponent_id', $subcomponent->id)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('leaderships', [
            'user_id' => $leaderB->id,
            'subcomponent_id' => $subcomponent->id,
            'component_id' => null,
            'activity_id' => null,
        ]);
    }

    /**
     * RF6 a nivel de componente: mismo usuario, periodo, programa y
     * componente, con fechas que se cruzan — debe rechazarse igual que ya
     * se exige para actividad/programa (LeadershipTest).
     */
    public function test_rf6_rejects_an_overlapping_duplicate_at_the_component_level(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $component = Component::factory()->create();

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'component_id' => $component->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(LeadershipForm::class)
            ->set('user_id', $leader->id)
            ->set('academic_period_id', $period->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('scopeType', 'component')
            ->set('scope_component_id', $component->id)
            ->set('starts_at', now()->toDateString())
            ->call('save')
            ->assertHasErrors('user_id');

        $this->assertDatabaseCount('leaderships', 1);
    }

    /**
     * RF4: nombrar líder a un docente que solo tenía el rol Docente le
     * agrega el rol Líder sin quitarle el Docente; al terminar su único
     * liderazgo vigente, se le quita el rol Líder (y sigue siendo
     * Docente).
     */
    public function test_rf4_naming_and_then_ending_the_last_leadership_grants_and_revokes_the_leader_role(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);
        $this->assertFalse($teacher->hasRole(RoleName::Leader));

        $leadership = Leadership::factory()->create([
            'user_id' => $teacher->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);
        LeadershipRoleSync::syncFor($teacher->fresh());

        $teacher->refresh();
        $this->assertTrue($teacher->hasRole(RoleName::Leader));
        $this->assertTrue($teacher->hasRole(RoleName::Teacher));

        $leadership->update(['ends_at' => now()->subDay()]);
        LeadershipRoleSync::syncFor($teacher->fresh());

        $teacher->refresh();
        $this->assertFalse($teacher->hasRole(RoleName::Leader));
        $this->assertTrue($teacher->hasRole(RoleName::Teacher));
    }
}
