<?php

namespace Tests\Feature\Catalogs;

use App\Enums\RoleName;
use App\Livewire\Catalogs\CrossCuttingCommitmentIndex;
use App\Models\CrossCuttingCommitment;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Mismo patrón de creación múltiple que ComponentBulkCreateTest, aplicado a
 * Compromisos transversales. Editar sigue siendo de uno solo — ver
 * CatalogManagementTest.
 */
class CrossCuttingCommitmentBulkCreateTest extends TestCase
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

    public function test_creating_a_single_cross_cutting_commitment(): void
    {
        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->set('names', ['Bilingüismo'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('1 compromiso transversal creado.')
            ->assertSet('showModal', false);

        $this->assertDatabaseCount('cross_cutting_commitments', 1);
        $this->assertDatabaseHas('cross_cutting_commitments', ['name' => 'Bilingüismo']);
    }

    public function test_creating_three_cross_cutting_commitments_at_once(): void
    {
        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->set('names', ['Bilingüismo', 'Inclusión', 'Sostenibilidad'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('3 compromisos transversales creados.');

        $this->assertDatabaseCount('cross_cutting_commitments', 3);
    }

    public function test_a_duplicate_within_the_list_blocks_everything(): void
    {
        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->call('openCreate')
            ->set('names', ['Inclusión', 'Sostenibilidad', 'INCLUSION'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Está repetido en la lista.');

        $this->assertDatabaseCount('cross_cutting_commitments', 0);
    }

    public function test_a_duplicate_with_an_existing_cross_cutting_commitment_blocks_everything(): void
    {
        CrossCuttingCommitment::factory()->create(['name' => 'Inclusión', 'is_active' => true]);

        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->call('openCreate')
            ->set('names', ['Sostenibilidad', 'Inclusión'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo.');

        $this->assertDatabaseCount('cross_cutting_commitments', 1);
    }

    public function test_a_duplicate_with_an_existing_cross_cutting_commitment_is_detected_regardless_of_accents_or_case(): void
    {
        CrossCuttingCommitment::factory()->create(['name' => 'Bilingüismo']);

        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->set('names', ['BILINGUISMO'])
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('cross_cutting_commitments', 1);
    }

    public function test_a_duplicate_with_an_inactive_existing_cross_cutting_commitment_is_blocked_and_says_so(): void
    {
        CrossCuttingCommitment::factory()->create(['name' => 'Inclusión', 'is_active' => false]);

        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->call('openCreate')
            ->set('names', ['Inclusión'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo (inactivo).');

        $this->assertDatabaseCount('cross_cutting_commitments', 1);
    }

    public function test_exceeding_the_bulk_limit_is_rejected(): void
    {
        $names = array_map(fn ($i) => "Compromiso {$i}", range(1, 31));

        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->set('names', $names)
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('cross_cutting_commitments', 0);
    }

    public function test_creating_the_maximum_of_thirty_cross_cutting_commitments_at_once(): void
    {
        $names = array_map(fn ($i) => "Compromiso {$i}", range(1, 30));

        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->set('names', $names)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('30 compromisos transversales creados.');

        $this->assertDatabaseCount('cross_cutting_commitments', 30);
    }

    public function test_an_empty_submission_is_rejected(): void
    {
        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->call('openCreate')
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('cross_cutting_commitments', 0);
    }

    public function test_editing_a_cross_cutting_commitment_still_uses_the_single_text_field(): void
    {
        $commitment = CrossCuttingCommitment::factory()->create(['name' => 'Inclusión']);

        Livewire::actingAs($this->admin())
            ->test(CrossCuttingCommitmentIndex::class)
            ->set('names', ['Esto no debería importar'])
            ->call('openEdit', $commitment)
            ->set('name', 'Inclusión educativa')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('cross_cutting_commitments', ['id' => $commitment->id, 'name' => 'Inclusión educativa']);
        $this->assertDatabaseCount('cross_cutting_commitments', 1);
    }
}
