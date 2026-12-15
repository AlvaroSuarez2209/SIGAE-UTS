<?php

namespace Tests\Feature\Catalogs;

use App\Enums\RoleName;
use App\Livewire\Catalogs\SubcomponentIndex;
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
 * Subcomponentes: el Componente se elige una sola vez para todo el envío y
 * los duplicados se acotan a ese mismo componente (el mismo nombre SÍ puede
 * repetirse bajo un componente distinto). Editar sigue siendo de uno solo —
 * ver CatalogManagementTest.
 */
class SubcomponentBulkCreateTest extends TestCase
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

    public function test_creating_a_single_subcomponent(): void
    {
        $component = Component::factory()->create();

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('component_id', $component->id)
            ->set('names', ['Procesos OACA'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('1 subcomponente creado.')
            ->assertSet('showModal', false);

        $this->assertDatabaseCount('subcomponents', 1);
        $this->assertDatabaseHas('subcomponents', ['name' => 'Procesos OACA', 'component_id' => $component->id]);
    }

    public function test_creating_three_subcomponents_at_once_under_the_same_component(): void
    {
        $component = Component::factory()->create();

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('component_id', $component->id)
            ->set('names', ['Procesos OACA', 'Gestión curricular', 'Seguimiento a egresados'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('3 subcomponentes creados.');

        $this->assertDatabaseCount('subcomponents', 3);
        foreach (['Procesos OACA', 'Gestión curricular', 'Seguimiento a egresados'] as $name) {
            $this->assertDatabaseHas('subcomponents', ['name' => $name, 'component_id' => $component->id]);
        }
    }

    public function test_a_duplicate_within_the_list_blocks_everything(): void
    {
        $component = Component::factory()->create();

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->call('openCreate')
            ->set('component_id', $component->id)
            ->set('names', ['Procesos OACA', 'Gestión curricular', 'PROCESOS OACA'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Está repetido en la lista.');

        $this->assertDatabaseCount('subcomponents', 0);
    }

    public function test_a_duplicate_with_an_existing_subcomponent_under_the_same_component_blocks_everything(): void
    {
        $component = Component::factory()->create();
        Subcomponent::factory()->create(['name' => 'Procesos OACA', 'component_id' => $component->id, 'is_active' => true]);

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->call('openCreate')
            ->set('component_id', $component->id)
            ->set('names', ['Gestión curricular', 'Procesos OACA'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo.');

        $this->assertDatabaseCount('subcomponents', 1);
    }

    public function test_a_duplicate_with_an_existing_subcomponent_is_detected_regardless_of_accents_or_case(): void
    {
        $component = Component::factory()->create();
        Subcomponent::factory()->create(['name' => 'Procesos OACA', 'component_id' => $component->id]);

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('component_id', $component->id)
            ->set('names', ['PROCESOS OACA'])
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('subcomponents', 1);
    }

    public function test_a_duplicate_with_an_inactive_existing_subcomponent_is_blocked_and_says_so(): void
    {
        $component = Component::factory()->create();
        Subcomponent::factory()->create(['name' => 'Procesos OACA', 'component_id' => $component->id, 'is_active' => false]);

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->call('openCreate')
            ->set('component_id', $component->id)
            ->set('names', ['Procesos OACA'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo (inactivo).');

        $this->assertDatabaseCount('subcomponents', 1);
    }

    /**
     * El mismo nombre SÍ puede repetirse bajo un componente distinto — la
     * búsqueda de duplicados en el lote queda acotada al componente elegido,
     * igual que en modo de edición.
     */
    public function test_a_name_is_allowed_to_repeat_under_a_different_component(): void
    {
        $componentA = Component::factory()->create();
        $componentB = Component::factory()->create();
        Subcomponent::factory()->create(['name' => 'Procesos OACA', 'component_id' => $componentA->id]);

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('component_id', $componentB->id)
            ->set('names', ['Procesos OACA'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('subcomponents', ['name' => 'Procesos OACA', 'component_id' => $componentB->id]);
        $this->assertDatabaseCount('subcomponents', 2);
    }

    public function test_missing_component_and_names_report_both_errors_at_once(): void
    {
        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->call('openCreate')
            ->call('save')
            ->assertHasErrors(['names', 'component_id']);

        $this->assertDatabaseCount('subcomponents', 0);
    }

    public function test_exceeding_the_bulk_limit_is_rejected(): void
    {
        $component = Component::factory()->create();
        $names = array_map(fn ($i) => "Subcomponente {$i}", range(1, 31));

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('component_id', $component->id)
            ->set('names', $names)
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('subcomponents', 0);
    }

    public function test_creating_the_maximum_of_thirty_subcomponents_at_once(): void
    {
        $component = Component::factory()->create();
        $names = array_map(fn ($i) => "Subcomponente {$i}", range(1, 30));

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('component_id', $component->id)
            ->set('names', $names)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('30 subcomponentes creados.');

        $this->assertDatabaseCount('subcomponents', 30);
    }

    /**
     * El componente elegido se aplica a todas las filas creadas en el lote,
     * no solo a la primera.
     */
    public function test_the_chosen_component_is_applied_to_every_created_row(): void
    {
        $component = Component::factory()->create();

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('component_id', $component->id)
            ->set('names', ['Procesos OACA', 'Gestión curricular'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(2, Subcomponent::where('component_id', $component->id)->count());
    }

    public function test_editing_a_subcomponent_still_uses_the_single_text_field(): void
    {
        $component = Component::factory()->create();
        $subcomponent = Subcomponent::factory()->create(['name' => 'Procesos OACA', 'component_id' => $component->id]);

        Livewire::actingAs($this->admin())
            ->test(SubcomponentIndex::class)
            ->set('names', ['Esto no debería importar'])
            ->call('openEdit', $subcomponent)
            ->set('name', 'Procesos OACA revisado')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('subcomponents', ['id' => $subcomponent->id, 'name' => 'Procesos OACA revisado']);
        $this->assertDatabaseCount('subcomponents', 1);
    }
}
