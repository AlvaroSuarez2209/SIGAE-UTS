<?php

namespace Tests\Feature\Ui;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Admin\Users\UserIndex;
use App\Livewire\Catalogs\ComponentIndex;
use App\Livewire\Catalogs\CrossCuttingCommitmentIndex;
use App\Livewire\Deliverables\DeliverableIndex;
use App\Livewire\Deliverables\TemplateIndex;
use App\Livewire\Distribution\AssignmentIndex;
use App\Livewire\Leaderships\LeadershipIndex;
use App\Models\AcademicPeriod;
use App\Models\Component;
use App\Models\CrossCuttingCommitment;
use App\Models\Deliverable;
use App\Models\DeliverableTemplate;
use App\Models\Leadership;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajustes del 15 de diciembre, prompt 3: botones de acción como icono
 * con tooltip (<x-icon-button>) en vistas de gestión. Esta prueba cubre
 * los 3 tipos de acción pedidos (editar, eliminar con confirmación,
 * activar/desactivar con cambio de estado) en al menos 3 vistas
 * distintas cada uno, verificando que el icono siga siendo accesible
 * (aria-label + <span class="sr-only">) aunque ya no haya texto visible.
 */
class IconButtonActionsTest extends TestCase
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

    // --- Editar: botón (wire:click) y enlace (href), en 4 vistas ---

    public function test_the_edit_action_is_accessible_in_the_component_catalog(): void
    {
        $component = Component::factory()->create();

        $html = Livewire::actingAs($this->admin())->test(ComponentIndex::class)->html();

        $this->assertStringContainsString('aria-label="Editar"', $html);
        $this->assertStringContainsString('title="Editar"', $html);
        $this->assertStringContainsString('<span class="sr-only">Editar</span>', $html);
        $this->assertStringContainsString('openEdit('.$component->id.')', $html);
    }

    public function test_the_edit_action_is_accessible_in_templates_as_a_link(): void
    {
        $template = DeliverableTemplate::factory()->create();

        $html = Livewire::actingAs($this->admin())->test(TemplateIndex::class)->html();

        $this->assertStringContainsString('aria-label="Editar"', $html);
        $this->assertStringContainsString('<span class="sr-only">Editar</span>', $html);
        $this->assertStringContainsString('deliverable-templates/'.$template->id.'/edit', $html);
    }

    public function test_the_edit_action_is_accessible_in_assignments_as_a_link(): void
    {
        $period = AcademicPeriod::factory()->create();
        $assignment = TeacherAssignment::factory()->create(['academic_period_id' => $period->id]);

        $html = Livewire::actingAs($this->admin())->test(AssignmentIndex::class)->html();

        $this->assertStringContainsString('aria-label="Editar"', $html);
        $this->assertStringContainsString('<span class="sr-only">Editar</span>', $html);
        $this->assertStringContainsString('distribution/'.$assignment->id.'/edit', $html);
    }

    public function test_the_edit_action_is_accessible_in_deliverables_as_a_link(): void
    {
        $deliverable = Deliverable::factory()->create();

        $html = Livewire::actingAs($this->admin())->test(DeliverableIndex::class)->html();

        $this->assertStringContainsString('aria-label="Editar"', $html);
        $this->assertStringContainsString('<span class="sr-only">Editar</span>', $html);
        $this->assertStringContainsString('deliverables/'.$deliverable->id.'/edit', $html);
    }

    // --- Eliminar: icono + tooltip, el modal de confirmación sigue intacto ---

    public function test_the_delete_action_is_accessible_in_the_component_catalog(): void
    {
        $component = Component::factory()->create();

        $component2 = Livewire::actingAs($this->admin())->test(ComponentIndex::class);
        $html = $component2->html();

        $this->assertStringContainsString('aria-label="Eliminar"', $html);
        $this->assertStringContainsString('<span class="sr-only">Eliminar</span>', $html);

        // El icono sigue abriendo el mismo modal de confirmación de siempre.
        $component2->call('openDeleteConfirmation', $component->id)
            ->assertSet('deleting.id', $component->id);
    }

    public function test_the_delete_action_is_accessible_in_the_cross_cutting_commitment_catalog(): void
    {
        $commitment = CrossCuttingCommitment::factory()->create();

        $html = Livewire::actingAs($this->admin())->test(CrossCuttingCommitmentIndex::class)->html();

        $this->assertStringContainsString('aria-label="Eliminar"', $html);
        $this->assertStringContainsString('<span class="sr-only">Eliminar</span>', $html);
        $this->assertStringContainsString('openDeleteConfirmation('.$commitment->id.')', $html);
    }

    public function test_the_delete_action_is_accessible_for_templates(): void
    {
        $template = DeliverableTemplate::factory()->create();

        $html = Livewire::actingAs($this->admin())->test(TemplateIndex::class)->html();

        $this->assertStringContainsString('aria-label="Eliminar"', $html);
        $this->assertStringContainsString('<span class="sr-only">Eliminar</span>', $html);
        $this->assertStringContainsString('openDeleteConfirmation('.$template->id.')', $html);
    }

    // --- Activar/Desactivar: un solo icono, la etiqueta cambia con el estado ---

    public function test_the_toggle_action_label_announces_what_it_will_do_in_the_component_catalog(): void
    {
        $active = Component::factory()->create(['is_active' => true]);
        $inactive = Component::factory()->create(['is_active' => false]);

        $html = Livewire::actingAs($this->admin())->test(ComponentIndex::class)->html();

        // La fila activa ofrece "Desactivar" (lo que HARÁ el clic);
        // la inactiva ofrece "Activar" — nunca el estado actual.
        $this->assertStringContainsString('aria-label="Desactivar"', $html);
        $this->assertStringContainsString('aria-label="Activar"', $html);
        $this->assertStringContainsString('toggleActive('.$inactive->id.')', $html);
    }

    public function test_the_toggle_action_label_announces_what_it_will_do_for_templates(): void
    {
        DeliverableTemplate::factory()->create(['is_active' => true]);
        DeliverableTemplate::factory()->create(['is_active' => false]);

        $html = Livewire::actingAs($this->admin())->test(TemplateIndex::class)->html();

        $this->assertStringContainsString('aria-label="Desactivar"', $html);
        $this->assertStringContainsString('aria-label="Activar"', $html);
    }

    public function test_the_toggle_action_label_announces_what_it_will_do_for_users(): void
    {
        $active = User::factory()->create(['is_active' => true]);
        $active->roles()->attach(Role::where('name', RoleName::Teacher->value)->first());
        $inactive = User::factory()->create(['is_active' => false]);
        $inactive->roles()->attach(Role::where('name', RoleName::Teacher->value)->first());

        $html = Livewire::actingAs($this->admin())->test(UserIndex::class)->html();

        $this->assertStringContainsString('aria-label="Desactivar"', $html);
        $this->assertStringContainsString('aria-label="Activar"', $html);
        $this->assertStringContainsString('toggleActive('.$inactive->id.')', $html);
    }

    /**
     * "Reemplazar líder"/"Designar líder" (icon="swap") también pasó a
     * icono — cubre el ejemplo de la alcance del prompt que no es un
     * simple Editar/Eliminar/Activar/Desactivar.
     */
    public function test_the_replace_leader_action_is_accessible(): void
    {
        // Liderazgo vigente (ends_at null) + periodo Activo: exactamente
        // la combinación que leadership-index.blade.php ofrece como
        // "Reemplazar líder" (ver $isOpenRow).
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $leadership = Leadership::factory()->create([
            'academic_period_id' => $period->id,
            'ends_at' => null,
        ]);

        $html = Livewire::actingAs($this->admin())->test(LeadershipIndex::class)->html();

        $this->assertStringContainsString('aria-label="Reemplazar líder"', $html);
        $this->assertStringContainsString('<span class="sr-only">Reemplazar líder</span>', $html);
        $this->assertStringContainsString('openReplace('.$leadership->id.')', $html);
    }
}
