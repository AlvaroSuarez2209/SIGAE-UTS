<?php

namespace Tests\Feature\Admin;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceStatus;
use App\Enums\RoleName;
use App\Livewire\Admin\Users\UserForm;
use App\Livewire\Admin\Users\UserIndex;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserManagementTest extends TestCase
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

    public function test_administrator_can_view_user_list(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $this->actingAs($admin)
            ->get('/admin/users')
            ->assertOk();
    }

    public function test_teacher_cannot_view_user_list(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)
            ->get('/admin/users')
            ->assertForbidden();
    }

    public function test_leader_cannot_view_user_list(): void
    {
        $leader = $this->userWithRole(RoleName::Leader);

        $this->actingAs($leader)
            ->get('/admin/users')
            ->assertForbidden();
    }

    /**
     * Revisión de la directora, puntos 7 y 8: crear un Docente/Líder ya no
     * es un rol que Administración gestione — pasa a ser exclusivo de
     * Coordinación (ver UserPolicy::managedRoleNames()).
     */
    public function test_coordination_can_create_a_user_with_roles(): void
    {
        // La ruta HTTP /admin/users sigue siendo exclusiva de Administrador
        // en este punto (punto 8 es quien la abre a Coordinación) — $admin
        // solo se usa más abajo para la petición real que confirma el
        // flash, nunca para crear al docente (eso ya es de Coordinación).
        $admin = $this->userWithRole(RoleName::Administrator);
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(UserForm::class)
            ->set('name', 'Nuevo Docente')
            ->set('email', 'nuevo.docente@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', $programUnit->id)
            ->call('save')
            ->assertRedirect(route('admin.users.index', ['search' => '', 'roleFilter' => '']));

        // Bloque de ajustes de interfaz, punto 5: este flash se perdía —
        // redirigía a admin.users.index, que no tenía ningún bloque que lo
        // mostrara. Confirma con una petición real (no Livewire::test(),
        // que no renderiza el layout) que ahora sí llega.
        $this->actingAs($admin)->get(route('admin.users.index'))->assertSee('Usuario guardado correctamente.');

        $this->assertDatabaseHas('users', ['email' => 'nuevo.docente@sigae.local']);

        $created = User::where('email', 'nuevo.docente@sigae.local')->first();
        $this->assertTrue($created->hasRole(RoleName::Teacher));
    }

    /**
     * Revisión del diagnóstico de document_type/program_unit_id: antes
     * solo los llenaba la importación masiva — ahora UserForm también
     * puede crearlos y editarlos, persistiendo ambos. La creación la hace
     * Coordinación (dueña del rol Docente desde la revisión de la
     * directora, puntos 7 y 8); la edición posterior la hace Administración
     * para confirmar que sigue pudiendo editar tipo_documento/programa en
     * cuentas de roles que ya no gestiona (ver UserPolicy::canManage()).
     */
    public function test_document_type_and_program_unit_are_saved_on_create_and_on_edit(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $programUnit = ProgramUnit::factory()->create();
        $otherProgramUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(UserForm::class)
            ->set('name', 'Nuevo Docente')
            ->set('email', 'nuevo.docente.datos@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', $programUnit->id)
            ->call('save')
            ->assertRedirect(route('admin.users.index', ['search' => '', 'roleFilter' => '']));

        $created = User::where('email', 'nuevo.docente.datos@sigae.local')->first();
        $this->assertEquals('CC', $created->document_type);
        $this->assertEquals($programUnit->id, $created->program_unit_id);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $created])
            ->set('document_type', 'CE')
            ->set('program_unit_id', $otherProgramUnit->id)
            ->call('save')
            ->assertRedirect(route('admin.users.index', ['search' => '', 'roleFilter' => '']));

        $created->refresh();
        $this->assertEquals('CE', $created->document_type);
        $this->assertEquals($otherProgramUnit->id, $created->program_unit_id);
    }

    public function test_document_type_and_program_unit_are_required_for_teacher_or_leader(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('name', 'Sin Datos De Programa')
            ->set('email', 'sindatos@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Leader->value])
            ->call('save')
            ->assertHasErrors(['document_type', 'program_unit_id']);

        $this->assertDatabaseMissing('users', ['email' => 'sindatos@sigae.local']);
    }

    /**
     * A diferencia de Docente/Líder, un rol exclusivamente de gestión
     * (Administrador, Coordinación, Auditor) no necesita tipo de
     * documento ni programa de adscripción — "programa de adscripción"
     * no tiene sentido real para esos roles (ver diagnóstico).
     */
    public function test_document_type_and_program_unit_are_optional_for_management_only_roles(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('name', 'Coordinadora Sin Programa')
            ->set('email', 'coordinadora.sinprograma@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Coordination->value])
            ->call('save')
            ->assertRedirect(route('admin.users.index', ['search' => '', 'roleFilter' => '']));

        $created = User::where('email', 'coordinadora.sinprograma@sigae.local')->first();
        $this->assertNull($created->document_type);
        $this->assertNull($created->program_unit_id);
    }

    public function test_a_nonexistent_program_unit_is_rejected(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('name', 'Nuevo Docente')
            ->set('email', 'programainexistente@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', 999999)
            ->call('save')
            ->assertHasErrors('program_unit_id');

        $this->assertDatabaseMissing('users', ['email' => 'programainexistente@sigae.local']);
    }

    /**
     * Aviso informativo (nunca bloqueante): solo debe aparecer cuando
     * editar a esta persona sí podría malinterpretarse como un cambio de
     * distribución real — es decir, cuando ya tiene asignaciones o
     * liderazgos vigentes en el periodo activo. Nunca al crear una cuenta
     * nueva, ni al editar a alguien sin ninguno de los dos.
     */
    public function test_program_change_notice_appears_only_with_vigente_assignments_or_leaderships(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $activity = Activity::factory()->create();

        $teacherWithAssignment = $this->userWithRole(RoleName::Teacher, [
            'document_type' => 'CC',
            'program_unit_id' => $programUnit->id,
        ]);
        TeacherAssignment::factory()->create([
            'user_id' => $teacherWithAssignment->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        $teacherWithoutAssignment = $this->userWithRole(RoleName::Teacher, [
            'document_type' => 'CC',
            'program_unit_id' => $programUnit->id,
        ]);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $teacherWithAssignment])
            ->assertSee('no modifica su distribución ni sus liderazgos actuales');

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $teacherWithoutAssignment])
            ->assertDontSee('no modifica su distribución ni sus liderazgos actuales');

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->assertDontSee('no modifica su distribución ni sus liderazgos actuales');
    }

    /**
     * Cambio de presentación (reordenar los campos): el "(opcional)" de
     * Tipo de documento y Programa debe seguir reaccionando en vivo al
     * marcar/desmarcar Docente o Líder — reordenar los campos no debe
     * tocar el `wire:model.live` de los checkboxes de rol.
     */
    /**
     * Cuenta ocurrencias de "(opcional)" en vez de solo su presencia:
     * desde que se agregó el campo de tipo de vinculación (siempre
     * opcional, incluso para Docente/Líder — ver UserForm::showsEmploymentType())
     * y, fase B, sus fechas (opcionales salvo para los tipos de 4 meses —
     * ver UserForm::employmentTypeRequiresDates()), el texto nunca
     * desaparece del todo al marcar Docente: sube de 2 (tipo de documento
     * + programa) a 3 (vinculación + sus dos fechas, mientras no se elija
     * un tipo de 4 meses).
     */
    public function test_the_optional_hint_reacts_live_to_toggling_teacher_or_leader(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $component = Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('selectedRoles', [RoleName::Coordination->value]);

        $this->assertSame(2, substr_count($component->html(), '(opcional)'));

        $component->set('selectedRoles', [RoleName::Coordination->value, RoleName::Teacher->value]);

        $this->assertSame(3, substr_count($component->html(), '(opcional)'));

        $component->set('selectedRoles', [RoleName::Coordination->value]);

        $this->assertSame(2, substr_count($component->html(), '(opcional)'));
    }

    /**
     * Fase B: elegir un tipo de 4 meses quita el "(opcional)" de las dos
     * fechas de vinculación (se vuelven obligatorias), sin afectar el de
     * tipo de documento/programa ni el del propio tipo de vinculación.
     */
    public function test_the_optional_hint_on_employment_dates_disappears_for_a_four_month_type(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $component = Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('selectedRoles', [RoleName::Teacher->value]);

        $this->assertSame(3, substr_count($component->html(), '(opcional)'));

        $component->set('employment_type', 'tiempo_completo_4m');

        $this->assertSame(1, substr_count($component->html(), '(opcional)'));
    }

    public function test_the_leader_role_note_only_appears_when_that_role_is_checked(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->assertDontSee('Este rol no define qué lidera.')
            ->set('selectedRoles', [RoleName::Teacher->value, RoleName::Leader->value])
            ->assertSee('Este rol no define qué lidera. Asigna su misional o proceso en Líderes, o con la columna es_lider de la plantilla de importación.');
    }

    public function test_a_four_month_type_without_dates_is_rejected(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(UserForm::class)
            ->set('name', 'Docente 4M')
            ->set('email', 'docente.4m@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', $programUnit->id)
            ->set('employment_type', 'tiempo_completo_4m')
            ->call('save')
            ->assertHasErrors(['employment_starts_at' => 'required', 'employment_ends_at' => 'required']);

        $this->assertDatabaseMissing('users', ['email' => 'docente.4m@sigae.local']);
    }

    public function test_an_employment_end_date_before_the_start_date_is_rejected(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(UserForm::class)
            ->set('name', 'Docente Fechas Invertidas')
            ->set('email', 'docente.fechas@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', $programUnit->id)
            ->set('employment_type', 'tiempo_completo_4m')
            ->set('employment_starts_at', '2026-08-15')
            ->set('employment_ends_at', '2026-08-01')
            ->call('save')
            ->assertHasErrors(['employment_ends_at' => 'after_or_equal']);

        $this->assertDatabaseMissing('users', ['email' => 'docente.fechas@sigae.local']);
    }

    public function test_an_11m_or_planta_type_accepts_empty_employment_dates(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(UserForm::class)
            ->set('name', 'Docente 11M')
            ->set('email', 'docente.11m@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', $programUnit->id)
            ->set('employment_type', 'tiempo_completo_11m')
            ->call('save')
            ->assertHasNoErrors(['employment_starts_at', 'employment_ends_at']);

        $created = User::where('email', 'docente.11m@sigae.local')->first();
        $this->assertNotNull($created);
        $this->assertSame('tiempo_completo_11m', $created->employment_type);
        $this->assertNull($created->employment_starts_at);
        $this->assertNull($created->employment_ends_at);

        $plantaProgramUnit = ProgramUnit::factory()->create();
        $plantaCoordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $plantaProgramUnit->id]);
        $plantaUser = $this->userWithRole(RoleName::Teacher, ['program_unit_id' => $plantaProgramUnit->id]);

        Livewire::actingAs($plantaCoordination)
            ->test(UserForm::class, ['user' => $plantaUser])
            ->set('employment_type', 'planta')
            ->call('save')
            ->assertHasNoErrors(['employment_starts_at', 'employment_ends_at']);
    }

    public function test_saving_without_an_employment_type_keeps_it_undefined(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(UserForm::class)
            ->set('name', 'Docente Sin Tipo')
            ->set('email', 'docente.sintipo@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', $programUnit->id)
            ->call('save')
            ->assertHasNoErrors();

        $created = User::where('email', 'docente.sintipo@sigae.local')->first();
        $this->assertNull($created->employment_type);
    }

    public function test_editing_a_user_loads_their_saved_employment_type_and_dates(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher, [
            'employment_type' => 'tiempo_completo_4m',
            'employment_starts_at' => '2026-08-01',
            'employment_ends_at' => '2026-11-30',
        ]);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $teacher])
            ->assertSet('employment_type', 'tiempo_completo_4m')
            ->assertSet('employment_starts_at', '2026-08-01')
            ->assertSet('employment_ends_at', '2026-11-30');
    }

    /**
     * Bloque de ajustes de interfaz, punto 7: el botón "Guardar" no tenía
     * ningún estado de carga — mismo patrón ya usado en
     * Login/InstitutionSettingsForm/TeacherImportWizard.
     */
    public function test_the_save_button_disables_itself_and_shows_a_loading_state(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->assertSee('wire:loading.attr="disabled"', false)
            ->assertSee('wire:target="save"', false)
            ->assertSee('Guardando...');
    }

    public function test_creating_a_user_requires_at_least_one_role(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('name', 'Sin Rol')
            ->set('email', 'sinrol@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [])
            ->call('save')
            ->assertHasErrors('selectedRoles');
    }

    public function test_creating_a_user_with_a_weak_password_fails_validation(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserForm::class)
            ->set('name', 'Nuevo Docente')
            ->set('email', 'otro.docente@sigae.local')
            ->set('password', 'password123')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->call('save')
            ->assertHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'otro.docente@sigae.local']);
    }

    public function test_password_is_optional_when_editing_an_existing_user(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $existing = $this->userWithRole(RoleName::Teacher, [
            'document_type' => 'CC',
            'program_unit_id' => ProgramUnit::factory()->create()->id,
        ]);
        $originalPassword = $existing->password;

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $existing])
            ->set('name', 'Nombre Actualizado')
            ->set('password', '')
            ->call('save')
            ->assertRedirect(route('admin.users.index', ['search' => '', 'roleFilter' => '']));

        $existing->refresh();
        $this->assertEquals('Nombre Actualizado', $existing->name);
        $this->assertEquals($originalPassword, $existing->password);
    }

    public function test_administrator_can_toggle_another_users_active_status(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $teacher);

        $this->assertFalse($teacher->fresh()->is_active);
    }

    public function test_administrator_cannot_deactivate_their_own_account(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $admin)
            ->assertForbidden();

        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_removing_teacher_role_is_blocked_when_user_has_pending_evidences(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        Evidence::factory()->create(['user_id' => $teacher->id, 'status' => EvidenceStatus::Submitted]);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $teacher])
            ->set('selectedRoles', [RoleName::Coordination->value])
            ->call('save')
            ->assertHasErrors('selectedRoles');

        $this->assertTrue($teacher->fresh()->hasRole(RoleName::Teacher));
    }

    public function test_removing_teacher_role_is_allowed_when_no_pending_evidences(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        Evidence::factory()->create(['user_id' => $teacher->id, 'status' => EvidenceStatus::Approved]);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $teacher])
            ->set('selectedRoles', [RoleName::Coordination->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($teacher->fresh()->hasRole(RoleName::Teacher));
    }

    /**
     * Réplica del alcance exacto que usa User::canLeadAssignment() —
     * período + programa + actividad, dentro de starts_at/ends_at — para
     * dejar una revisión "Submitted" realmente pendiente bajo el
     * liderazgo del usuario que se le intenta quitar el rol Líder.
     */
    private function submittedEvidenceUnderLeadership(User $leader): Evidence
    {
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
            'starts_at' => now()->subMonth(),
            'ends_at' => null,
        ]);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);

        return Evidence::factory()->create([
            'deliverable_id' => $deliverable->id,
            'user_id' => $teacher->id,
            'status' => EvidenceStatus::Submitted,
        ]);
    }

    public function test_removing_leader_role_is_blocked_when_user_has_pending_reviews(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $this->submittedEvidenceUnderLeadership($leader);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $leader])
            ->set('selectedRoles', [RoleName::Coordination->value])
            ->call('save')
            ->assertHasErrors('selectedRoles');

        $this->assertTrue($leader->fresh()->hasRole(RoleName::Leader));
    }

    public function test_removing_leader_role_is_allowed_when_no_pending_reviews(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $evidence = $this->submittedEvidenceUnderLeadership($leader);
        $evidence->update(['status' => EvidenceStatus::Approved]);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $leader])
            ->set('selectedRoles', [RoleName::Coordination->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($leader->fresh()->hasRole(RoleName::Leader));
    }

    public function test_adding_a_role_is_never_blocked_by_pending_work(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher, [
            'document_type' => 'CC',
            'program_unit_id' => ProgramUnit::factory()->create()->id,
        ]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'status' => EvidenceStatus::Submitted]);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $teacher])
            ->set('selectedRoles', [RoleName::Teacher->value, RoleName::Coordination->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($teacher->fresh()->hasRole(RoleName::Teacher));
        $this->assertTrue($teacher->fresh()->hasRole(RoleName::Coordination));
    }

    public function test_role_removal_guard_is_skipped_when_deactivating_the_user(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        Evidence::factory()->create(['user_id' => $teacher->id, 'status' => EvidenceStatus::Submitted]);

        Livewire::actingAs($admin)
            ->test(UserForm::class, ['user' => $teacher])
            ->set('is_active', false)
            ->set('selectedRoles', [RoleName::Coordination->value])
            ->call('save')
            ->assertHasNoErrors();

        $teacher->refresh();
        $this->assertFalse($teacher->is_active);
        $this->assertFalse($teacher->hasRole(RoleName::Teacher));
    }

    public function test_deactivating_a_teacher_is_blocked_when_user_has_pending_evidences(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        Evidence::factory()->create(['user_id' => $teacher->id, 'status' => EvidenceStatus::Submitted]);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $teacher)
            ->assertSet('deactivationError', fn ($message) => str_contains($message, '1 evidencia pendiente'))
            ->assertDispatched('confirm-modal', fn ($name, $params) => str_contains($params['body'], '1 evidencia pendiente'));

        $this->assertTrue($teacher->fresh()->is_active);
    }

    public function test_deactivating_a_teacher_is_allowed_when_no_pending_evidences(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        Evidence::factory()->create(['user_id' => $teacher->id, 'status' => EvidenceStatus::Approved]);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $teacher)
            ->assertSet('deactivationError', '')
            ->assertNotDispatched('confirm-modal');

        $this->assertFalse($teacher->fresh()->is_active);
    }

    public function test_deactivating_a_leader_is_blocked_when_user_has_pending_reviews(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $this->submittedEvidenceUnderLeadership($leader);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $leader)
            ->assertSet('deactivationError', fn ($message) => str_contains($message, '1 revisión pendiente'))
            ->assertDispatched('confirm-modal', fn ($name, $params) => str_contains($params['body'], '1 revisión pendiente'));

        $this->assertTrue($leader->fresh()->is_active);
    }

    public function test_deactivating_a_leader_is_allowed_when_no_pending_reviews(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $leader = $this->userWithRole(RoleName::Leader);
        $evidence = $this->submittedEvidenceUnderLeadership($leader);
        $evidence->update(['status' => EvidenceStatus::Approved]);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $leader)
            ->assertSet('deactivationError', '')
            ->assertNotDispatched('confirm-modal');

        $this->assertFalse($leader->fresh()->is_active);
    }

    public function test_reactivating_a_user_is_never_blocked_by_pending_work(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher, ['is_active' => false]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'status' => EvidenceStatus::Submitted]);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('toggleActive', $teacher)
            ->assertSet('deactivationError', '')
            ->assertNotDispatched('confirm-modal');

        $this->assertTrue($teacher->fresh()->is_active);
    }

    public function test_user_search_by_name_is_accent_insensitive(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $this->userWithRole(RoleName::Teacher, ['name' => 'Andrés Peña']);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->set('search', 'andres pena')
            ->assertViewHas('users', fn ($users) => $users->total() === 1
                && $users->first()->name === 'Andrés Peña');
    }

    /**
     * Punto 6 (ampliación): el desempate por id importa para que la
     * paginación no repita ni pierda filas cuando varios usuarios
     * comparten el mismo nombre normalizado.
     */
    public function test_user_index_pagination_is_stable_with_duplicate_normalized_names(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teachers = User::factory()->count(30)->create(['name' => 'Usuario repetido', 'is_active' => true]);
        $teachers->each(fn ($user) => $user->roles()->attach(Role::where('name', RoleName::Teacher->value)->first()));

        $page1 = Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('gotoPage', 1)
            ->viewData('users');

        $page2 = Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->call('gotoPage', 2)
            ->viewData('users');

        $seenIds = $page1->pluck('id')->merge($page2->pluck('id'))
            ->filter(fn ($id) => $teachers->pluck('id')->contains($id));

        $this->assertSame($teachers->pluck('id')->sort()->values()->all(), $seenIds->sort()->values()->all());
        $this->assertSame($seenIds->unique()->count(), $seenIds->count());
    }

    /**
     * Lote "más reciente primero": el listado de usuarios ya no es
     * alfabético, es por fecha de creación descendente (con id
     * descendente como desempate). El filtro de rol (selector, no se
     * toca por este lote) sigue alfabético — ver
     * test_role_filter_options_remain_alphabetical.
     */
    public function test_user_index_lists_most_recently_created_first(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $oldest = $this->userWithRole(RoleName::Auditor, ['name' => 'Primero creado']);
        $middle = $this->userWithRole(RoleName::Auditor, ['name' => 'Segundo creado']);
        $newest = $this->userWithRole(RoleName::Auditor, ['name' => 'Tercero creado']);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->assertViewHas('users', fn ($users) => $users->pluck('id')->take(3)->all() === [
                $newest->id,
                $middle->id,
                $oldest->id,
            ]);
    }

    /**
     * Lote "más reciente primero": el selector de filtro por rol (no
     * una tabla, un <select>) no se toca por este lote — sigue
     * alfabético e insensible a tildes.
     */
    public function test_role_filter_options_remain_alphabetical(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        Livewire::actingAs($admin)
            ->test(UserIndex::class)
            ->assertViewHas('roles', fn ($roles) => $roles->pluck('label')->all() === $roles->pluck('label')->sortBy(
                fn ($label) => iconv('UTF-8', 'ASCII//TRANSLIT', $label)
            )->values()->all());
    }

    /**
     * Lote "más reciente primero", punto 3: el nuevo usuario debe verse
     * sin tener que paginar — UserForm::save() redirige a una URL sin
     * "page" en la query, así que la página siempre vuelve a ser 1 sin
     * necesidad de un resetPage() explícito en el índice.
     */
    public function test_creating_a_user_redirects_to_an_url_without_a_page_parameter(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);
        $teachers = User::factory()->count(30)->create(['is_active' => true]);
        $teachers->each(fn ($user) => $user->roles()->attach(Role::where('name', RoleName::Teacher->value)->first()));

        // Confirma que, estando en la página 2, sigue habiendo filas ahí
        // (de lo contrario la prueba de abajo no demostraría nada).
        Livewire::withQueryParams(['page' => 2])
            ->actingAs($coordination)
            ->test(UserIndex::class)
            ->assertViewHas('users', fn ($users) => $users->currentPage() === 2 && $users->count() > 0);

        $form = Livewire::actingAs($coordination)
            ->test(UserForm::class)
            ->set('name', 'Usuario más reciente')
            ->set('email', 'usuario.reciente@sigae.local')
            ->set('password', 'Password123!')
            ->set('selectedRoles', [RoleName::Teacher->value])
            ->set('document_type', 'CC')
            ->set('program_unit_id', $programUnit->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('admin.users.index', ['search' => '', 'roleFilter' => '']));

        $redirectUrl = $form->effects['redirect'] ?? null;
        $this->assertNotNull($redirectUrl);

        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
        $this->assertArrayNotHasKey('page', $query);

        $final = Livewire::withQueryParams([])->actingAs($coordination)->test(UserIndex::class);
        $users = $final->viewData('users');
        $this->assertSame(1, $users->currentPage(), 'current page');
        $this->assertSame('Usuario más reciente', $users->first()->name, 'first user name');
    }
}
