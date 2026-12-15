<?php

namespace Tests\Feature\Deliverables;

use App\Enums\RoleName;
use App\Livewire\Deliverables\DeliverableForm;
use App\Models\Activity;
use App\Models\Component;
use App\Models\CrossCuttingCommitment;
use App\Models\Deliverable;
use App\Models\DeliverableTemplate;
use App\Models\Role;
use App\Models\Subcomponent;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajustes del 15 de diciembre, prompt 5: el paso 1 ("Vinculación") pasa a
 * tener la cascada Componente > Subcomponente > Actividad (mismo patrón
 * que LeadershipForm, ver LeadershipCascadeTest) en vez del selector plano
 * de actividad, que ahora vive al inicio del paso 2 ("Información") junto
 * con el autocompletado de "Nombre".
 */
class DeliverableCascadeAndAutofillTest extends TestCase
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

    public function test_choosing_a_component_offers_only_its_own_subcomponents(): void
    {
        $admin = $this->admin();
        $componentA = Component::factory()->create();
        $componentB = Component::factory()->create();
        $subcomponentA = Subcomponent::factory()->create(['component_id' => $componentA->id]);
        $subcomponentB = Subcomponent::factory()->create(['component_id' => $componentB->id]);

        $availableSubcomponents = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $componentA->id)
            ->viewData('availableSubcomponents');

        $this->assertTrue($availableSubcomponents->contains('id', $subcomponentA->id));
        $this->assertFalse($availableSubcomponents->contains('id', $subcomponentB->id));
    }

    public function test_choosing_a_component_offers_only_its_own_activities_and_clears_activity(): void
    {
        $admin = $this->admin();
        $componentA = Component::factory()->create();
        $componentB = Component::factory()->create();
        $activityA = Activity::factory()->create(['component_id' => $componentA->id]);
        $activityB = Activity::factory()->create(['component_id' => $componentB->id]);

        $component = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('activity_id', $activityB->id)
            ->set('component_id', $componentA->id);

        $component->assertSet('activity_id', null);

        $activities = $component->viewData('activities');
        $this->assertTrue($activities->contains('id', $activityA->id));
        $this->assertFalse($activities->contains('id', $activityB->id));
    }

    public function test_choosing_a_subcomponent_narrows_the_activity_list_further_and_clears_activity(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $subcomponent = Subcomponent::factory()->create(['component_id' => $component->id]);
        $nestedActivity = Activity::factory()->create(['component_id' => $component->id, 'subcomponent_id' => $subcomponent->id]);
        $directActivity = Activity::factory()->create(['component_id' => $component->id, 'subcomponent_id' => null]);

        $component2 = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $component->id)
            ->set('activity_id', $directActivity->id)
            ->set('subcomponent_id', $subcomponent->id);

        $component2->assertSet('activity_id', null);

        $withSubcomponent = $component2->viewData('activities');
        $this->assertTrue($withSubcomponent->contains('id', $nestedActivity->id));
        $this->assertFalse($withSubcomponent->contains('id', $directActivity->id));
    }

    public function test_no_activities_are_offered_until_a_component_is_chosen(): void
    {
        $admin = $this->admin();
        Activity::factory()->create();

        $activities = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->viewData('activities');

        $this->assertTrue($activities->isEmpty());
    }

    public function test_choosing_a_cross_cutting_scope_clears_the_cascade(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $activity = Activity::factory()->create(['component_id' => $component->id]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $component->id)
            ->set('activity_id', $activity->id)
            ->set('scope_type', 'cross_cutting')
            ->assertSet('component_id', null)
            ->assertSet('subcomponent_id', null)
            ->assertSet('activity_id', null);
    }

    public function test_selecting_an_activity_autofills_the_name(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $activity = Activity::factory()->create(['component_id' => $component->id, 'name' => 'Informe de seguimiento semestral']);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $component->id)
            ->set('activity_id', $activity->id)
            ->assertSet('name', 'Informe de seguimiento semestral');
    }

    public function test_manually_editing_the_name_blocks_future_autofill_on_activity_change(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $activityA = Activity::factory()->create(['component_id' => $component->id, 'name' => 'Actividad A']);
        $activityB = Activity::factory()->create(['component_id' => $component->id, 'name' => 'Actividad B']);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $component->id)
            ->set('activity_id', $activityA->id)
            ->assertSet('name', 'Actividad A')
            ->set('name', 'Nombre escrito a mano')
            ->set('activity_id', $activityB->id)
            ->assertSet('name', 'Nombre escrito a mano');
    }

    public function test_changing_activity_still_autofills_the_name_when_it_was_never_edited_by_hand(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $activityA = Activity::factory()->create(['component_id' => $component->id, 'name' => 'Actividad A']);
        $activityB = Activity::factory()->create(['component_id' => $component->id, 'name' => 'Actividad B']);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $component->id)
            ->set('activity_id', $activityA->id)
            ->assertSet('name', 'Actividad A')
            ->set('activity_id', $activityB->id)
            ->assertSet('name', 'Actividad B');
    }

    public function test_choosing_a_template_overrides_the_autofilled_name_and_locks_it(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $activity = Activity::factory()->create(['component_id' => $component->id, 'name' => 'Actividad con nombre propio']);
        $template = DeliverableTemplate::factory()->create(['name' => 'Nombre de la plantilla']);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $component->id)
            ->set('activity_id', $activity->id)
            ->assertSet('name', 'Actividad con nombre propio')
            ->set('template_id', $template->id)
            ->assertSet('name', 'Nombre de la plantilla')
            // Tras la plantilla, cambiar de actividad no debe pisar el
            // nombre que trajo la plantilla.
            ->set('activity_id', Activity::factory()->create(['component_id' => $component->id, 'name' => 'Otra actividad'])->id)
            ->assertSet('name', 'Nombre de la plantilla');
    }

    public function test_clearing_the_template_reautofills_the_name_from_the_current_activity(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $activity = Activity::factory()->create(['component_id' => $component->id, 'name' => 'Actividad con nombre propio']);
        $template = DeliverableTemplate::factory()->create(['name' => 'Nombre de la plantilla']);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('component_id', $component->id)
            ->set('activity_id', $activity->id)
            ->set('template_id', $template->id)
            ->assertSet('name', 'Nombre de la plantilla')
            ->set('template_id', '')
            ->assertSet('name', 'Actividad con nombre propio');
    }

    public function test_editing_an_existing_deliverable_preloads_the_cascade_without_overwriting_the_saved_name(): void
    {
        $admin = $this->admin();
        $component = Component::factory()->create();
        $subcomponent = Subcomponent::factory()->create(['component_id' => $component->id]);
        $activity = Activity::factory()->create([
            'component_id' => $component->id,
            'subcomponent_id' => $subcomponent->id,
            'name' => 'Nombre de la actividad',
        ]);
        $deliverable = Deliverable::factory()->create([
            'activity_id' => $activity->id,
            'name' => 'Nombre guardado manualmente distinto',
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->assertSet('component_id', $component->id)
            ->assertSet('subcomponent_id', $subcomponent->id)
            ->assertSet('activity_id', $activity->id)
            ->assertSet('name', 'Nombre guardado manualmente distinto')
            // Cambiar de actividad al editar tampoco debe pisar el nombre
            // ya guardado.
            ->set('activity_id', Activity::factory()->create(['component_id' => $component->id, 'name' => 'Otra actividad'])->id)
            ->assertSet('name', 'Nombre guardado manualmente distinto');
    }

    public function test_editing_a_cross_cutting_deliverable_preloads_an_empty_cascade(): void
    {
        $admin = $this->admin();
        $commitment = CrossCuttingCommitment::factory()->create();
        $deliverable = Deliverable::factory()->crossCutting()->create([
            'cross_cutting_commitment_id' => $commitment->id,
        ]);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class, ['deliverable' => $deliverable])
            ->assertSet('component_id', null)
            ->assertSet('subcomponent_id', null)
            ->assertSet('activity_id', null)
            ->assertSet('scope_type', 'cross_cutting');
    }

    /**
     * El ámbito transversal nunca pasa por la cascada ni por el
     * autocompletado de nombre basado en actividad: el selector de
     * actividad del paso 2 no debe aparecer en absoluto.
     */
    public function test_the_activity_select_does_not_appear_for_a_cross_cutting_scope(): void
    {
        $admin = $this->admin();
        $commitment = CrossCuttingCommitment::factory()->create();

        $html = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('scope_type', 'cross_cutting')
            ->set('cross_cutting_commitment_id', $commitment->id)
            ->set('step', 2)
            ->html();

        $this->assertStringNotContainsString('id="activity_id"', $html);
    }

    public function test_the_component_and_subcomponent_selects_only_appear_for_an_activity_scope(): void
    {
        $admin = $this->admin();

        $html = Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set('scope_type', 'cross_cutting')
            ->html();

        $this->assertStringNotContainsString('id="component_id"', $html);
        $this->assertStringNotContainsString('id="subcomponent_id"', $html);
    }
}
