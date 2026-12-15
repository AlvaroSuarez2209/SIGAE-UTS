<?php

namespace Tests\Feature\Catalogs;

use App\Enums\RoleName;
use App\Livewire\Catalogs\ComponentIndex;
use App\Models\Component;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajuste del 15 de diciembre: el formulario de creación de Componentes
 * pasa de "un nombre por envío" a "varios nombres a la vez" (campo de
 * etiquetas, ver resources/views/components/tag-input.blade.php). Editar
 * sigue siendo de uno solo — ver CatalogManagementTest para esas pruebas,
 * que no cambiaron.
 *
 * Lo que SÍ puede probarse aquí en PHPUnit es el resultado de cada forma
 * de confirmar un nombre (coma, Enter, pegado) una vez que ya llegó al
 * servidor como una etiqueta más en `names` — la división del texto
 * pegado por comas/saltos de línea y las teclas Enter/coma en sí mismas
 * viven en Alpine (<x-tag-input>), sin ejecución de JS en este runner, así
 * que se verifican dejando que `names` llegue exactamente como Alpine lo
 * dejaría tras cada gesto (varias etiquetas ya separadas) y comprobando
 * que ComponentIndex::save() las procesa bien.
 */
class ComponentBulkCreateTest extends TestCase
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

    public function test_creating_a_single_component(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', ['Bienestar institucional'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('1 componente creado.')
            ->assertSet('showModal', false);

        $this->assertDatabaseCount('components', 1);
        $this->assertDatabaseHas('components', ['name' => 'Bienestar institucional']);
    }

    /**
     * Equivalente a lo que Alpine deja en `names` tras escribir 3 nombres
     * separados por coma o Enter (cada gesto empuja una etiqueta más).
     */
    public function test_creating_three_components_at_once(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', ['Docencia', 'Investigación', 'Extensión'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('3 componentes creados.');

        $this->assertDatabaseCount('components', 3);
        foreach (['Docencia', 'Investigación', 'Extensión'] as $name) {
            $this->assertDatabaseHas('components', ['name' => $name]);
        }
    }

    /**
     * Equivalente a pegar una lista larga copiada de Excel/Word, ya
     * dividida por Alpine en 30 etiquetas — el máximo permitido por envío.
     */
    public function test_creating_the_maximum_of_thirty_components_at_once(): void
    {
        $names = array_map(fn ($i) => "Componente {$i}", range(1, 30));

        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', $names)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('30 componentes creados.');

        $this->assertDatabaseCount('components', 30);
    }

    /**
     * Punto 1 del ajuste: si el usuario escribió un último nombre pero no
     * pulsó coma/Enter ni salió del campo antes de Guardar, ese texto
     * pendiente cuenta igual.
     */
    public function test_pending_text_left_in_the_field_is_taken_as_a_tag_when_saving(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('pendingName', 'Bienestar institucional')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('1 componente creado.');

        $this->assertDatabaseHas('components', ['name' => 'Bienestar institucional']);
    }

    public function test_pending_text_is_combined_with_already_confirmed_tags(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', ['Docencia'])
            ->set('pendingName', 'Investigación')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('2 componentes creados.');

        $this->assertDatabaseCount('components', 2);
    }

    /**
     * Normalización (punto 2): se recorta y se colapsan espacios internos
     * repetidos antes de crear — nunca se guarda el texto crudo.
     */
    public function test_names_are_normalized_before_creating(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', ['  Docencia    directa  '])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('components', ['name' => 'Docencia directa']);
    }

    public function test_a_duplicate_within_the_list_blocks_everything(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openCreate')
            ->set('names', ['Docencia', 'Investigación', 'DOCENCIA'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Está repetido en la lista.');

        $this->assertDatabaseCount('components', 0);
    }

    public function test_a_duplicate_with_an_existing_active_component_blocks_everything(): void
    {
        Component::factory()->create(['name' => 'Docencia', 'is_active' => true]);

        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openCreate')
            ->set('names', ['Investigación', 'Docencia'])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo.');

        // Todo o nada: tampoco se creó "Investigación", que por sí sola no
        // tenía ningún problema.
        $this->assertDatabaseCount('components', 1);
    }

    public function test_a_duplicate_with_an_existing_component_is_detected_regardless_of_accents_or_case(): void
    {
        Component::factory()->create(['name' => 'Inducción']);

        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', ['INDUCCION'])
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('components', 1);
    }

    public function test_a_duplicate_with_an_inactive_existing_component_is_blocked_and_says_so(): void
    {
        Component::factory()->create(['name' => 'Docencia', 'is_active' => false]);

        $test = Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openCreate')
            ->set('names', ['Docencia'])
            ->call('save');

        $test->assertHasErrors('names')
            ->assertSee('Ya existe en el catálogo (inactivo).');

        $this->assertDatabaseCount('components', 1);
    }

    public function test_a_name_over_the_maximum_length_is_rejected(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openCreate')
            ->set('names', [str_repeat('a', 256)])
            ->call('save')
            ->assertHasErrors('names')
            ->assertSee('Supera el largo máximo de 255 caracteres.');

        $this->assertDatabaseCount('components', 0);
    }

    public function test_exceeding_the_bulk_limit_is_rejected(): void
    {
        $names = array_map(fn ($i) => "Componente {$i}", range(1, 31));

        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', $names)
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('components', 0);
    }

    public function test_an_empty_submission_is_rejected(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openCreate')
            ->call('save')
            ->assertHasErrors('names');

        $this->assertDatabaseCount('components', 0);
    }

    /**
     * Editar sigue siendo de uno solo: el campo de etiquetas ni siquiera
     * se usa en ese modo, aunque `names` tuviera algo cargado de una
     * creación anterior en la misma sesión del navegador.
     */
    public function test_editing_a_component_still_uses_the_single_text_field(): void
    {
        $component = Component::factory()->create(['name' => 'Docencia']);

        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', ['Esto no debería importar'])
            ->call('openEdit', $component)
            ->set('name', 'Docencia directa')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('components', ['id' => $component->id, 'name' => 'Docencia directa']);
        $this->assertDatabaseCount('components', 1);
    }

    public function test_opening_create_resets_the_tag_fields(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->set('names', ['Algo'])
            ->set('pendingName', 'Otra cosa')
            ->call('openCreate')
            ->assertSet('names', [])
            ->assertSet('pendingName', '');
    }

    public function test_closing_the_modal_resets_the_tag_fields(): void
    {
        Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openCreate')
            ->set('names', ['Algo'])
            ->set('pendingName', 'Otra cosa')
            ->call('closeModal')
            ->assertSet('names', [])
            ->assertSet('pendingName', '');
    }

    /**
     * El modal expone, en el HTML, el campo de etiquetas reutilizable
     * (<x-tag-input>) y no el campo de texto simple mientras se crea —
     * resguardo contra una regresión que vuelva a mostrar ambos a la vez
     * o ninguno.
     */
    public function test_the_create_modal_renders_the_tag_input_not_the_plain_text_field(): void
    {
        $html = Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openCreate')
            ->html();

        $this->assertStringContainsString('wire:model', $html);
        $this->assertStringContainsString('Escribe un nombre y pulsa Enter o coma...', $html);
        $this->assertStringNotContainsString('wire:model="name"', $html);
    }

    public function test_the_edit_modal_renders_the_plain_text_field_not_the_tag_input(): void
    {
        $component = Component::factory()->create();

        $html = Livewire::actingAs($this->admin())
            ->test(ComponentIndex::class)
            ->call('openEdit', $component)
            ->html();

        $this->assertStringContainsString('wire:model="name"', $html);
        $this->assertStringNotContainsString('Escribe un nombre y pulsa Enter o coma...', $html);
    }
}
