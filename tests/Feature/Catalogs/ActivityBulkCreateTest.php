<?php

namespace Tests\Feature\Catalogs;

use App\Enums\RoleName;
use App\Livewire\Catalogs\ActivityIndex;
use App\Models\Activity;
use App\Models\Component;
use App\Models\Role;
use App\Models\Subcomponent;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Mismo patrón de creación múltiple que ComponentBulkCreateTest, aplicado a
 * Actividades: Componente, Subcomponente (opcional) y Obligatoria se eligen
 * una sola vez para todo el envío; la descripción no se pide en modo
 * múltiple (se añade después, editando). Los duplicados se acotan al par
 * (componente, subcomponente) elegido, igual que en modo de edición. Editar
 * sigue siendo de uno solo — ver CatalogManagementTest.
 */
class ActivityBulkCreateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('name', RoleName::Administrator->value)->first());

        return $user;
    }

    public function test_creating_a_single_activity_without_a_subcomponent(): void
    {
        $component = Component::factory()->create();

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('names', ['Clases teóricas'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('1 actividad creada.')
            ->assertSet('showModal', false);

        $this->assertDatabaseCount('activities', 1);
        $this->assertDatabaseHas('activities', [
            'name' => 'Clases teóricas',
            'component_id' => $component->id,
            'subcomponent_id' => null,
            'description' => null,
        ]);
    }

    public function test_creating_three_activities_at_once_under_the_same_subcomponent(): void
    {
        $component = Component::factory()->create();
        $subcomponent = Subcomponent::factory()->create(['component_id' => $component->id]);

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('subcomponent_id', $subcomponent->id)
            ->set('names', ['Clases teóricas', 'Clases prácticas', 'Tutorías'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('3 actividades creadas.');

        $this->assertDatabaseCount('activities', 3);
        foreach (['Clases teóricas', 'Clases prácticas', 'Tutorías'] as $name) {
            $this->assertDatabaseHas('activities', ['name' => $name, 'subcomponent_id' => $subcomponent->id]);
        }
    }

    public function test_a_duplicate_within_the_list_blocks_everything(): void
    {
        $component = Component::factory()->create();

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->call('openCreate')
            ->set('component_id', $component->id)
            ->set('names', ['Clases teóricas', 'Clases prácticas', 'CLASES TEORICAS'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Está repetido en la lista.');

        $this->assertDatabaseCount('activities', 0);
    }

    public function test_a_duplicate_with_an_existing_activity_in_the_same_scope_blocks_everything(): void
    {
        $component = Component::factory()->create();
        Activity::factory()->create(['name' => 'Clases teóricas', 'component_id' => $component->id, 'subcomponent_id' => null, 'is_active' => true]);

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->call('openCreate')
            ->set('component_id', $component->id)
            ->set('names', ['Clases prácticas', 'Clases teóricas'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo.');

        $this->assertDatabaseCount('activities', 1);
    }

    public function test_a_duplicate_with_an_existing_activity_is_detected_regardless_of_accents_or_case(): void
    {
        $component = Component::factory()->create();
        Activity::factory()->create(['name' => 'Clases teóricas', 'component_id' => $component->id, 'subcomponent_id' => null]);

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('names', ['CLASES TEORICAS'])
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('activities', 1);
    }

    public function test_a_duplicate_with_an_inactive_existing_activity_is_blocked_and_says_so(): void
    {
        $component = Component::factory()->create();
        Activity::factory()->create(['name' => 'Clases teóricas', 'component_id' => $component->id, 'subcomponent_id' => null, 'is_active' => false]);

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->call('openCreate')
            ->set('component_id', $component->id)
            ->set('names', ['Clases teóricas'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo (inactivo).');

        $this->assertDatabaseCount('activities', 1);
    }

    /**
     * El mismo nombre SÍ puede repetirse bajo un subcomponente distinto
     * dentro del mismo componente.
     */
    public function test_a_name_is_allowed_to_repeat_under_a_different_subcomponent(): void
    {
        $component = Component::factory()->create();
        $subcomponentA = Subcomponent::factory()->create(['component_id' => $component->id]);
        $subcomponentB = Subcomponent::factory()->create(['component_id' => $component->id]);
        Activity::factory()->create(['name' => 'Inducción docente', 'component_id' => $component->id, 'subcomponent_id' => $subcomponentA->id]);

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('subcomponent_id', $subcomponentB->id)
            ->set('names', ['Inducción docente'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('activities', ['name' => 'Inducción docente', 'subcomponent_id' => $subcomponentB->id]);
        $this->assertDatabaseCount('activities', 2);
    }

    public function test_missing_component_and_names_report_both_errors_at_once(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->call('openCreate')
            ->call('save')
            ->assertHasErrors(['names', 'component_id']);

        $this->assertDatabaseCount('activities', 0);
    }

    public function test_exceeding_the_bulk_limit_is_rejected(): void
    {
        $component = Component::factory()->create();
        $names = array_map(fn ($i) => "Actividad {$i}", range(1, 31));

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('names', $names)
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('activities', 0);
    }

    public function test_creating_the_maximum_of_thirty_activities_at_once(): void
    {
        $component = Component::factory()->create();
        $names = array_map(fn ($i) => "Actividad {$i}", range(1, 30));

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('names', $names)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('30 actividades creadas.');

        $this->assertDatabaseCount('activities', 30);
    }

    /**
     * Componente, subcomponente y obligatoria se aplican a TODAS las filas
     * creadas en el lote, no solo a la primera; la descripción nunca se
     * pide en este modo.
     */
    public function test_shared_fields_are_applied_to_every_created_row_and_description_is_never_set(): void
    {
        $component = Component::factory()->create();
        $subcomponent = Subcomponent::factory()->create(['component_id' => $component->id]);

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('subcomponent_id', $subcomponent->id)
            ->set('is_mandatory', false)
            ->set('names', ['Clases teóricas', 'Clases prácticas'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(
            2,
            Activity::where('component_id', $component->id)
                ->where('subcomponent_id', $subcomponent->id)
                ->where('is_mandatory', false)
                ->whereNull('description')
                ->count()
        );
    }

    public function test_bulk_created_activities_never_receive_a_description_even_if_set(): void
    {
        $component = Component::factory()->create();

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('component_id', $component->id)
            ->set('description', 'Esto no debería guardarse')
            ->set('names', ['Clases prácticas'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('activities', ['name' => 'Clases prácticas', 'description' => null]);
    }

    public function test_editing_an_activity_still_uses_the_single_text_field_and_description(): void
    {
        $component = Component::factory()->create();
        $activity = Activity::factory()->create(['name' => 'Clases teóricas', 'component_id' => $component->id, 'subcomponent_id' => null]);

        Livewire::actingAs($this->admin())
            ->test(ActivityIndex::class)
            ->set('names', ['Esto no debería importar'])
            ->call('openEdit', $activity)
            ->set('name', 'Clases teóricas revisadas')
            ->set('description', 'Incluye foro de discusión')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('activities', [
            'id' => $activity->id,
            'name' => 'Clases teóricas revisadas',
            'description' => 'Incluye foro de discusión',
        ]);
        $this->assertDatabaseCount('activities', 1);
    }
}
