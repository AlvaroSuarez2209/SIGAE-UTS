<?php

namespace Tests\Feature\Catalogs;

use App\Enums\RoleName;
use App\Livewire\Catalogs\ProgramUnitIndex;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Mismo patrón de creación múltiple que ComponentBulkCreateTest, aplicado a
 * Programas. Editar sigue siendo de uno solo — ver CatalogManagementTest.
 */
class ProgramUnitBulkCreateTest extends TestCase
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

    public function test_creating_a_single_program_unit(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->set('names', ['Ingeniería de sistemas'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('1 programa creado.')
            ->assertSet('showModal', false);

        $this->assertDatabaseCount('program_units', 1);
        $this->assertDatabaseHas('program_units', ['name' => 'Ingeniería de sistemas']);
    }

    public function test_creating_three_program_units_at_once(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->set('names', ['Ingeniería de sistemas', 'Derecho', 'Enfermería'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('3 programas creados.');

        $this->assertDatabaseCount('program_units', 3);
    }

    public function test_a_duplicate_within_the_list_blocks_everything(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->call('openCreate')
            ->set('names', ['Derecho', 'Enfermería', 'DERECHO'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Está repetido en la lista.');

        $this->assertDatabaseCount('program_units', 0);
    }

    public function test_a_duplicate_with_an_existing_program_unit_blocks_everything(): void
    {
        ProgramUnit::factory()->create(['name' => 'Derecho', 'is_active' => true]);

        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->call('openCreate')
            ->set('names', ['Enfermería', 'Derecho'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo.');

        $this->assertDatabaseCount('program_units', 1);
    }

    public function test_a_duplicate_with_an_existing_program_unit_is_detected_regardless_of_accents_or_case(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de sistemas']);

        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->set('names', ['INGENIERIA DE SISTEMAS'])
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('program_units', 1);
    }

    public function test_a_duplicate_with_an_inactive_existing_program_unit_is_blocked_and_says_so(): void
    {
        ProgramUnit::factory()->create(['name' => 'Derecho', 'is_active' => false]);

        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->call('openCreate')
            ->set('names', ['Derecho'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo (inactivo).');

        $this->assertDatabaseCount('program_units', 1);
    }

    public function test_exceeding_the_bulk_limit_is_rejected(): void
    {
        $names = array_map(fn ($i) => "Programa {$i}", range(1, 31));

        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->set('names', $names)
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('program_units', 0);
    }

    public function test_creating_the_maximum_of_thirty_program_units_at_once(): void
    {
        $names = array_map(fn ($i) => "Programa {$i}", range(1, 30));

        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->set('names', $names)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('30 programas creados.');

        $this->assertDatabaseCount('program_units', 30);
    }

    public function test_an_empty_submission_is_rejected(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->call('openCreate')
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('program_units', 0);
    }

    public function test_editing_a_program_unit_still_uses_the_single_text_field(): void
    {
        $programUnit = ProgramUnit::factory()->create(['name' => 'Derecho']);

        Livewire::actingAs($this->admin())
            ->test(ProgramUnitIndex::class)
            ->set('names', ['Esto no debería importar'])
            ->call('openEdit', $programUnit)
            ->set('name', 'Derecho penal')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('program_units', ['id' => $programUnit->id, 'name' => 'Derecho penal']);
        $this->assertDatabaseCount('program_units', 1);
    }
}
