<?php

namespace Tests\Unit\TeacherImport;

use App\Enums\RoleName;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\TeacherImport\TeacherImportService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherImportServiceTest extends TestCase
{
    use RefreshDatabase;

    private TeacherImportService $service;

    /**
     * Actor por defecto de este archivo: Administrador, nunca restringido
     * a un programa propio (ver User::isRestrictedToOwnProgramUnit()) —
     * estas pruebas ya existían antes de la restricción por programa del
     * ajuste 15-dic (prompt 1) y no la ejercitan, así que deben seguir
     * comportándose exactamente igual. La restricción de Coordinación
     * tiene su propia prueba dedicada más abajo.
     */
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->service = app(TeacherImportService::class);

        $this->actor = User::factory()->create(['is_active' => true]);
        $this->actor->roles()->attach(Role::where('name', RoleName::Administrator->value)->first());
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'tipo_documento' => 'CC',
            'numero_documento' => '1000000001',
            'nombre_completo' => 'Ana María Pérez',
            'correo_institucional' => 'ana.perez@uts.edu.co',
            'codigo_programa' => 'Ingeniería de Sistemas',
            'roles' => 'Docente',
            'estado' => 'Activo',
        ], $overrides);
    }

    private function validate(array $rows): array
    {
        $collection = collect($rows)->map(fn (array $row) => collect($row));

        return $this->service->validateRows($collection, $this->actor);
    }

    public function test_a_fully_valid_row_is_resolved_as_create(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([$this->row()]);

        $this->assertSame([], $result[0]['errors']);
        $this->assertSame('create', $result[0]['action']);
        $this->assertSame(2, $result[0]['row_number']);
        $this->assertSame(['teacher'], $result[0]['resolved_role_names']);
        $this->assertTrue($result[0]['is_active']);
    }

    public function test_missing_required_fields_are_rejected(): void
    {
        $result = $this->validate([$this->row(['nombre_completo' => '', 'correo_institucional' => ''])]);

        $this->assertNotEmpty($result[0]['errors']);
        $this->assertSame('reject', $result[0]['action']);
    }

    public function test_invalid_email_format_is_rejected(): void
    {
        $result = $this->validate([$this->row(['correo_institucional' => 'no-es-un-correo'])]);

        $this->assertNotEmpty($result[0]['errors']);
        $this->assertSame('reject', $result[0]['action']);
    }

    public function test_duplicate_document_within_the_same_file_rejects_both_rows(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([
            $this->row(['correo_institucional' => 'uno@uts.edu.co']),
            $this->row(['correo_institucional' => 'dos@uts.edu.co']),
        ]);

        $this->assertTrue(collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'duplicado dentro del archivo')));
        $this->assertTrue(collect($result[1]['errors'])->contains(fn ($e) => str_contains($e, 'duplicado dentro del archivo')));
    }

    public function test_duplicate_email_within_the_same_file_rejects_both_rows(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([
            $this->row(['numero_documento' => '1']),
            $this->row(['numero_documento' => '2']),
        ]);

        $this->assertTrue(collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'correo institucional está duplicado')));
        $this->assertTrue(collect($result[1]['errors'])->contains(fn ($e) => str_contains($e, 'correo institucional está duplicado')));
    }

    public function test_unknown_program_code_is_rejected(): void
    {
        $result = $this->validate([$this->row(['codigo_programa' => 'Programa Inexistente'])]);

        $this->assertTrue(collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'no existe en los programas académicos')));
        $this->assertSame('reject', $result[0]['action']);
    }

    /**
     * Cuadro de seguimiento, punto 13: "verifica que los códigos de
     * programa salgan del catálogo real y solo de los programas
     * activos". Antes, codigo_programa se comparaba contra TODOS los
     * programas (ProgramUnit::query() sin scope), así que uno inactivo
     * se aceptaba igual, al contrario de ProgramUnit::active() (HasActiveScope)
     * que ya usa el resto del sistema (Dashboard, Consolidado, UserForm).
     */
    public function test_inactive_program_code_is_rejected_the_same_way_as_an_unknown_one(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería Agroindustrial', 'is_active' => false]);

        $result = $this->validate([$this->row(['codigo_programa' => 'Ingeniería Agroindustrial'])]);

        $this->assertTrue(collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'no existe en los programas académicos')));
        $this->assertSame('reject', $result[0]['action']);
    }

    public function test_program_code_matches_regardless_of_case_or_accents(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([$this->row(['codigo_programa' => 'ingenieria de sistemas'])]);

        $this->assertSame([], $result[0]['errors']);
    }

    public function test_invalid_role_is_rejected(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([$this->row(['roles' => 'Supervisor'])]);

        $this->assertTrue(collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'no es válido para esta importación')));
    }

    /**
     * Decisión de diseño explícita del diagnóstico: aunque "Administrador"
     * existe en la tabla roles, esta plantilla nunca debe poder crear uno —
     * un CSV no es una vía legítima para otorgar ese rol.
     */
    public function test_administrator_role_is_not_allowed_from_the_import_template(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([$this->row(['roles' => 'Administrador'])]);

        $this->assertTrue(collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'no es válido para esta importación')));
        $this->assertSame('reject', $result[0]['action']);
    }

    public function test_combined_teacher_and_leader_roles_are_both_resolved(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([$this->row(['roles' => 'Docente, Líder'])]);

        $this->assertSame([], $result[0]['errors']);
        $this->assertEqualsCanonicalizing(['teacher', 'leader'], $result[0]['resolved_role_names']);
    }

    public function test_invalid_document_type_is_rejected(): void
    {
        $result = $this->validate([$this->row(['tipo_documento' => 'XX'])]);

        $this->assertNotEmpty($result[0]['errors']);
    }

    public function test_invalid_estado_value_is_rejected(): void
    {
        $result = $this->validate([$this->row(['estado' => 'Suspendido'])]);

        $this->assertNotEmpty($result[0]['errors']);
    }

    public function test_row_matching_an_existing_user_is_resolved_as_update(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $existing = User::factory()->create(['document_number' => '1000000001', 'name' => 'Nombre Viejo']);

        $result = $this->validate([$this->row()]);

        $this->assertSame('update', $result[0]['action']);
        $this->assertSame($existing->id, $result[0]['existing_user_id']);
    }

    public function test_row_identical_to_an_existing_user_is_resolved_as_skip(): void
    {
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $existing = User::factory()->create([
            'document_number' => '1000000001',
            'document_type' => 'CC',
            'name' => 'Ana María Pérez',
            'email' => 'ana.perez@uts.edu.co',
            'program_unit_id' => $programUnit->id,
            'is_active' => true,
        ]);
        $existing->roles()->attach(Role::where('name', 'teacher')->first());

        $result = $this->validate([$this->row()]);

        $this->assertSame('skip', $result[0]['action']);
    }

    public function test_document_and_email_pointing_to_two_different_existing_users_is_rejected(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        User::factory()->create(['document_number' => '1000000001', 'email' => 'otro-correo@uts.edu.co']);
        User::factory()->create(['document_number' => '999', 'email' => 'ana.perez@uts.edu.co']);

        $result = $this->validate([$this->row()]);

        $this->assertSame('reject', $result[0]['action']);
        $this->assertTrue(collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'usuarios distintos')));
    }

    public function test_row_numbers_start_at_two_matching_the_real_excel_row(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $result = $this->validate([
            $this->row(['numero_documento' => '1', 'correo_institucional' => 'uno@uts.edu.co']),
            $this->row(['numero_documento' => '2', 'correo_institucional' => 'dos@uts.edu.co']),
        ]);

        $this->assertSame(2, $result[0]['row_number']);
        $this->assertSame(3, $result[1]['row_number']);
    }

    /**
     * Reporte de la directora, punto 1: "al subir dos veces un archivo
     * idéntico, la vista previa dice «Sin cambios» pero el resumen
     * final cuenta la cuenta como «actualizada»". Causa exacta:
     * commit() -> commitRow() nunca miraba $row['action'] (ya resuelto
     * como 'skip' por resolveAction(), igual que en la vista previa) —
     * siempre llamaba a User::update() y contaba 'updated', sin importar
     * si había algún cambio real. Esta prueba reproduce commit() (no
     * solo validateRows(), ya cubierto por
     * test_row_identical_to_an_existing_user_is_resolved_as_skip()) y
     * confirma que ni siquiera debe escribirse nada: updated_at no debe
     * cambiar.
     */
    public function test_committing_a_row_identical_to_an_existing_user_is_counted_as_skipped_and_writes_nothing(): void
    {
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $existing = User::factory()->create([
            'document_number' => '1000000001',
            'document_type' => 'CC',
            'name' => 'Ana María Pérez',
            'email' => 'ana.perez@uts.edu.co',
            'program_unit_id' => $programUnit->id,
            'is_active' => true,
            'updated_at' => now()->subDay(),
        ]);
        $existing->roles()->attach(Role::where('name', 'teacher')->first());

        $result = $this->validate([$this->row()]);
        $this->assertSame('skip', $result[0]['action']);

        $summary = $this->service->commit($result, $this->actor);

        $this->assertSame(0, $summary['updated']);
        $this->assertSame(0, $summary['created']);
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(0, $summary['rejected']);

        $existing->refresh();
        $this->assertTrue($existing->updated_at->isYesterday(), 'No debió escribirse nada sobre una fila sin cambios reales.');
    }

    /**
     * Ajustes 15-dic, prompt 1: Coordinación restringida a su propio
     * programa (ver User::isRestrictedToOwnProgramUnit()) no puede
     * importar filas de otro programa — ni crear ni actualizar.
     */
    public function test_coordination_restricted_to_its_own_program_cannot_import_a_row_from_another_program(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $ownProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería Electrónica']);

        $coordination = User::factory()->create(['is_active' => true, 'program_unit_id' => $ownProgram->id]);
        $coordination->roles()->attach(Role::where('name', RoleName::Coordination->value)->first());

        $collection = collect([$this->row()])->map(fn (array $row) => collect($row));
        $result = $this->service->validateRows($collection, $coordination);

        $this->assertSame('reject', $result[0]['action']);
        $this->assertTrue(
            collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'no corresponde a tu propio programa'))
        );
        $this->assertDatabaseMissing('users', ['email' => $this->row()['correo_institucional']]);
    }

    public function test_coordination_restricted_to_its_own_program_can_import_a_row_from_its_program(): void
    {
        $ownProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);

        $coordination = User::factory()->create(['is_active' => true, 'program_unit_id' => $ownProgram->id]);
        $coordination->roles()->attach(Role::where('name', RoleName::Coordination->value)->first());

        $collection = collect([$this->row()])->map(fn (array $row) => collect($row));
        $result = $this->service->validateRows($collection, $coordination);

        $this->assertSame([], $result[0]['errors']);
        $this->assertSame('create', $result[0]['action']);
    }

    /**
     * Un usuario ya existente de OTRO programa queda fuera de la
     * importación para una Coordinación restringida, aunque el archivo no
     * le cambie ningún dato — mismo criterio que UserPolicy::canManage().
     */
    public function test_coordination_restricted_to_its_own_program_cannot_import_an_existing_user_from_another_program(): void
    {
        $otherProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $ownProgram = ProgramUnit::factory()->create(['name' => 'Ingeniería Electrónica']);

        User::factory()->create([
            'document_number' => '1000000001',
            'email' => 'ana.perez@uts.edu.co',
            'program_unit_id' => $otherProgram->id,
            'is_active' => true,
        ]);

        $coordination = User::factory()->create(['is_active' => true, 'program_unit_id' => $ownProgram->id]);
        $coordination->roles()->attach(Role::where('name', RoleName::Coordination->value)->first());

        // codigo_programa apunta al propio programa de la coordinadora
        // (pasa esa validación), pero el usuario ya existente (mismo
        // documento/correo) pertenece a otro programa distinto — el
        // bloqueo real debe venir de resolveAction(), no de la columna.
        $collection = collect([$this->row(['codigo_programa' => 'Ingeniería Electrónica'])])->map(fn (array $row) => collect($row));
        $result = $this->service->validateRows($collection, $coordination);

        $this->assertSame('reject', $result[0]['action']);
        $this->assertTrue(
            collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'otro programa'))
        );
    }
}
