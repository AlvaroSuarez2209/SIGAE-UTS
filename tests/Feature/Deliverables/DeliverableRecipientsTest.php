<?php

namespace Tests\Feature\Deliverables;

use App\Enums\RoleName;
use App\Livewire\Deliverables\DeliverableRecipients;
use App\Models\AuditLog;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DeliverableRecipientsTest extends TestCase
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

    /**
     * Punto 6 (ampliación): este listado ordena en PHP (es una colección
     * ya cargada, no una consulta) usando el nuevo macro de Collection
     * sortByAccentInsensitive(), insensible a tildes igual que
     * orderByAccentInsensitive() lo es para Builder.
     */
    public function test_recipients_list_is_ordered_alphabetically_by_name_without_accents(): void
    {
        $admin = $this->admin();
        $deliverable = Deliverable::factory()->create();

        $zoe = User::factory()->create(['name' => 'Zoe Ramírez']);
        $angela = User::factory()->create(['name' => 'Ángela Torres']);
        $beatriz = User::factory()->create(['name' => 'Beatriz Gómez']);

        Evidence::factory()->create(['deliverable_id' => $deliverable->id, 'user_id' => $zoe->id]);
        Evidence::factory()->create(['deliverable_id' => $deliverable->id, 'user_id' => $angela->id]);
        Evidence::factory()->create(['deliverable_id' => $deliverable->id, 'user_id' => $beatriz->id]);

        Livewire::actingAs($admin)
            ->test(DeliverableRecipients::class, ['deliverable' => $deliverable])
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('user.name')->all() === [
                'Ángela Torres',
                'Beatriz Gómez',
                'Zoe Ramírez',
            ]);
    }

    /**
     * RF4: cambiar el obligatorio/opcional de UN destinatario puntual no
     * debe afectar a otro destinatario con la misma vinculación — la
     * matriz del entregable solo se usa al resolver, nunca después.
     */
    public function test_rf4_changing_one_recipients_mandatory_value_does_not_affect_another_with_the_same_employment_type(): void
    {
        $admin = $this->admin();
        $deliverable = Deliverable::factory()->create();

        $teacherA = User::factory()->create(['employment_type' => 'planta']);
        $teacherB = User::factory()->create(['employment_type' => 'planta']);
        $deliverable->recipients()->attach([
            $teacherA->id => ['is_mandatory' => true],
            $teacherB->id => ['is_mandatory' => true],
        ]);
        Evidence::factory()->create(['deliverable_id' => $deliverable->id, 'user_id' => $teacherA->id]);
        Evidence::factory()->create(['deliverable_id' => $deliverable->id, 'user_id' => $teacherB->id]);

        Livewire::actingAs($admin)
            ->test(DeliverableRecipients::class, ['deliverable' => $deliverable])
            ->call('updateRecipientMandatory', $teacherA->id, false)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('deliverable_recipients', [
            'deliverable_id' => $deliverable->id,
            'user_id' => $teacherA->id,
            'is_mandatory' => false,
        ]);
        $this->assertFalse($deliverable->fresh()->recipientIsMandatory($teacherA->id));
        $this->assertTrue($deliverable->fresh()->recipientIsMandatory($teacherB->id));
    }

    /**
     * RF4/auditoría: todo cambio de destinatario debe quedar auditado
     * (reglas-sigae.md: "todo cambio de datos debe quedar auditado").
     */
    public function test_rf4_mandatory_change_is_audited(): void
    {
        $admin = $this->admin();
        $deliverable = Deliverable::factory()->create();
        $teacher = User::factory()->create(['employment_type' => 'planta']);
        $deliverable->recipients()->attach($teacher->id, ['is_mandatory' => true]);
        Evidence::factory()->create(['deliverable_id' => $deliverable->id, 'user_id' => $teacher->id]);

        Livewire::actingAs($admin)
            ->test(DeliverableRecipients::class, ['deliverable' => $deliverable])
            ->call('updateRecipientMandatory', $teacher->id, false);

        $log = AuditLog::where('action', 'deliverable_recipient_mandatory_changed')
            ->where('auditable_id', $deliverable->id)
            ->first();

        $this->assertNotNull($log);
        $this->assertEquals($admin->id, $log->user_id);
        $this->assertEquals($teacher->id, $log->metadata['user_id']);
        $this->assertTrue($log->metadata['previous_is_mandatory']);
        $this->assertFalse($log->metadata['is_mandatory']);
    }

    /**
     * Un docente (sin acceso a esta pantalla en absoluto — ni siquiera
     * 'view', ver DeliverablePolicy::canManage()) no puede llegar aquí por
     * URL directa.
     */
    public function test_a_teacher_cannot_reach_the_recipients_screen_by_url(): void
    {
        $teacher = User::factory()->create(['is_active' => true]);
        $teacher->roles()->attach(Role::where('name', RoleName::Teacher->value)->first());
        $deliverable = Deliverable::factory()->create();

        Livewire::actingAs($teacher)
            ->test(DeliverableRecipients::class, ['deliverable' => $deliverable])
            ->assertForbidden();
    }
}
