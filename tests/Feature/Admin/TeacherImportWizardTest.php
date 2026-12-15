<?php

namespace Tests\Feature\Admin;

use App\Enums\RoleName;
use App\Livewire\Admin\Users\TeacherImportWizard;
use App\Models\AcademicPeriod;
use App\Models\AuditLog;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class TeacherImportWizardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function userWithRole(RoleName $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('name', $role->value)->first());

        return $user;
    }

    private function csv(array $rows): UploadedFile
    {
        $header = 'tipo_documento,numero_documento,nombre_completo,correo_institucional,codigo_programa,roles,estado';
        $lines = array_map(fn (array $r) => implode(',', $r), $rows);

        return UploadedFile::fake()->createWithContent('docentes.csv', implode("\n", [$header, ...$lines]));
    }

    /**
     * Mismo encabezado que csv(), con la columna opcional
     * tipo_vinculacion agregada al final — separado de csv() para no
     * tocar ninguna de las pruebas existentes (que ya prueban que esta
     * columna, al no estar presente, nunca bloquea el archivo).
     */
    private function csvWithEmploymentType(array $rows): UploadedFile
    {
        $header = 'tipo_documento,numero_documento,nombre_completo,correo_institucional,codigo_programa,roles,estado,tipo_vinculacion';
        $lines = array_map(fn (array $r) => implode(',', $r), $rows);

        return UploadedFile::fake()->createWithContent('docentes.csv', implode("\n", [$header, ...$lines]));
    }

    /**
     * Mismo encabezado que csvWithEmploymentType(), con las 6 columnas de
     * la fase C (fechas de vinculación + bloque "¿Es líder?") agregadas al
     * final — separado de las demás por el mismo motivo que
     * csvWithEmploymentType(): no tocar ninguna prueba existente que ya
     * cubre el caso de estas columnas ausentes.
     */
    private function csvWithLeadership(array $rows): UploadedFile
    {
        $header = 'tipo_documento,numero_documento,nombre_completo,correo_institucional,codigo_programa,roles,estado,tipo_vinculacion,fecha_inicio_vinculacion,fecha_fin_vinculacion,es_lider,misional_o_proceso,periodo,fecha_desde';
        $lines = array_map(fn (array $r) => implode(',', $r), $rows);

        return UploadedFile::fake()->createWithContent('docentes.csv', implode("\n", [$header, ...$lines]));
    }

    /**
     * Mejora de usabilidad de la plantilla: una fila de avisos arriba de
     * los encabezados (ver App\Exports\TeacherImportTemplateDataSheet) —
     * el texto de aviso no importa para estas pruebas, solo que NO sea
     * igual a ningún encabezado real, para confirmar que
     * App\Services\Import\TemplateHeaderRowLocator salta esta fila y
     * encuentra los encabezados en la fila 2 (datos desde la fila 3).
     */
    private function csvWithNoticeRow(array $rows): UploadedFile
    {
        $notice = 'Aviso1,Aviso2,Aviso3,Aviso4,Aviso5,Aviso6,Aviso7';
        $header = 'tipo_documento,numero_documento,nombre_completo,correo_institucional,codigo_programa,roles,estado';
        $lines = array_map(fn (array $r) => implode(',', $r), $rows);

        return UploadedFile::fake()->createWithContent('docentes.csv', implode("\n", [$notice, $header, ...$lines]));
    }

    public function test_teacher_cannot_access_the_import_wizard(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)->get('/admin/users/import')->assertForbidden();
    }

    /**
     * Revisión de la directora, punto 8: el asistente pasa de ser de
     * Administración a ser exclusivo de Coordinación.
     */
    public function test_coordination_can_access_the_import_wizard(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $this->actingAs($coordination)->get('/admin/users/import')->assertOk();
    }

    public function test_administrator_cannot_access_the_import_wizard(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $this->actingAs($admin)->get('/admin/users/import')->assertForbidden();
    }

    public function test_uploading_a_file_with_missing_columns_shows_an_error_without_writing_anything(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $file = UploadedFile::fake()->createWithContent('malo.csv', "nombre,correo\nJuan,juan@uts.edu.co");

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->assertSet('step', 'upload');

        $this->assertDatabaseCount('users', 1); // solo la coordinadora de la prueba
    }

    public function test_preview_shows_mixed_valid_and_invalid_rows_without_writing_to_the_database(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csv([
            ['CC', '1', 'Docente Válido', 'valido@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            ['CC', '2', 'Docente Programa Malo', 'invalido@uts.edu.co', 'Programa Que No Existe', 'Docente', 'Activo'],
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview');

        $component->assertSet('step', 'preview');
        $this->assertCount(2, $component->get('rows'));
        $this->assertSame([], $component->get('rows')[0]['errors']);
        $this->assertNotEmpty($component->get('rows')[1]['errors']);

        // La vista previa nunca escribe en la base de datos.
        $this->assertDatabaseMissing('users', ['email' => 'valido@uts.edu.co']);
        $this->assertDatabaseMissing('users', ['email' => 'invalido@uts.edu.co']);
    }

    /**
     * Bloque de ajustes de interfaz, punto 4: un solo clic en "Confirmar
     * importación" escribía de inmediato todo el lote — ahora pasa primero
     * por el confirm-modal compartido, mismo patrón ya usado en 8+ lugares
     * del sistema.
     */
    public function test_confirming_the_import_requires_confirmation(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csv([
            ['CC', '1', 'Docente Válido', 'valido@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        $html = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->html();

        $this->assertStringContainsString("dispatch('confirm-modal'", $html);
        $this->assertStringContainsString('Confirmar importación', $html);
        $this->assertStringContainsString('$wire.confirm()', $html);
        $this->assertDatabaseMissing('users', ['email' => 'valido@uts.edu.co']);
    }

    public function test_confirming_a_mixed_batch_only_creates_the_valid_rows_and_reports_the_rest_as_rejected(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csv([
            ['CC', '1', 'Docente Válido', 'valido@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            ['CC', '2', 'Docente Programa Malo', 'invalido@uts.edu.co', 'Programa Que No Existe', 'Docente', 'Activo'],
            ['CC', '', '', 'tampoco-es-un-correo', '', '', ''],
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm');

        $component->assertSet('step', 'result');
        $component->assertSet('summary.created', 1);
        $component->assertSet('summary.updated', 0);
        $component->assertSet('summary.skipped', 0);
        $component->assertSet('summary.rejected', 2);

        $this->assertDatabaseHas('users', ['email' => 'valido@uts.edu.co', 'is_active' => true]);
        $this->assertDatabaseMissing('users', ['email' => 'invalido@uts.edu.co']);

        $created = User::where('email', 'valido@uts.edu.co')->first();
        $this->assertTrue($created->hasRole(RoleName::Teacher));
        Notification::assertSentTo($created, ResetPasswordNotification::class);
    }

    /**
     * Revisión de la directora: tipo_vinculacion es una columna opcional
     * de esta misma plantilla — se agrega al final, el resto de columnas
     * no cambia.
     */
    public function test_a_valid_employment_type_is_saved_on_create(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csvWithEmploymentType([
            ['CC', '1', 'Docente Con Vinculación', 'convinculacion@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Medio tiempo 11M'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm')
            ->assertSet('summary.created', 1)
            ->assertSet('summary.rejected', 0);

        $this->assertSame('medio_tiempo_11m', User::where('email', 'convinculacion@uts.edu.co')->first()->employment_type);
    }

    public function test_an_invalid_employment_type_is_rejected_with_a_clear_message(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csvWithEmploymentType([
            ['CC', '1', 'Docente Con Vinculación Mala', 'vinculacionmala@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Cuarto de tiempo'],
        ]);

        $rows = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->get('rows');

        $this->assertSame('reject', $rows[0]['action']);
        $this->assertStringContainsString('El tipo de vinculación "Cuarto de tiempo" no es válido', $rows[0]['errors'][0]);
        $this->assertDatabaseMissing('users', ['email' => 'vinculacionmala@uts.edu.co']);
    }

    /**
     * "En una actualización, dejarla vacía NUNCA borra el valor que esa
     * persona ya tenía" — reimportar sin tipo_vinculacion (o con la
     * columna vacía) no debe tocar el valor que el docente ya tenía.
     */
    public function test_leaving_employment_type_blank_on_an_update_never_erases_the_existing_value(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $existing = User::factory()->create([
            'document_number' => '1',
            'name' => 'Docente Ya Vinculado',
            'email' => 'yavinculado@uts.edu.co',
            'is_active' => true,
            'employment_type' => 'planta',
        ]);

        // Mismo archivo SIN la columna tipo_vinculacion (ver csv(), no
        // csvWithEmploymentType()) — la fila sí cambia el nombre, así que
        // de todos modos resuelve a "update", no a "skip".
        $file = $this->csv([
            ['CC', '1', 'Nombre Actualizado', 'yavinculado@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm')
            ->assertSet('summary.updated', 1);

        $this->assertSame('planta', $existing->fresh()->employment_type);
    }

    /**
     * Segunda revisión de la directora, punto 5 (fase C) — tarea 4,
     * primer caso: una fila válida con "¿Es líder?" en "Sí" crea el
     * Leadership (alcance amplio, activity_id/ends_at null) y garantiza el
     * rol Líder, aunque `roles` solo traiga Docente.
     */
    public function test_a_valid_leader_row_creates_the_leadership(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);

        $file = $this->csvWithLeadership([
            ['CC', '1', 'Docente Líder', 'lider@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Planta', '', '', 'Sí', 'Ingeniería de Sistemas', '2026-1', '2026-01-15'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm')
            ->assertSet('summary.created', 1)
            ->assertSet('summary.rejected', 0);

        $user = User::where('email', 'lider@uts.edu.co')->first();
        $this->assertTrue($user->roles->pluck('name')->contains(RoleName::Leader->value));

        $leadership = Leadership::where('user_id', $user->id)->first();
        $this->assertNotNull($leadership);
        $this->assertSame($programUnit->id, $leadership->program_unit_id);
        $this->assertSame($period->id, $leadership->academic_period_id);
        $this->assertSame('2026-01-15', $leadership->starts_at->format('Y-m-d'));
        $this->assertNull($leadership->activity_id);
        $this->assertNull($leadership->ends_at);
    }

    /**
     * Segunda caso: "¿Es líder?" en "No" nunca crea el liderazgo, aunque
     * las otras 3 columnas traigan valores — solo se avisa en el reporte,
     * no se rechaza la fila.
     */
    public function test_a_no_leader_row_does_not_create_a_leadership_but_warns(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        AcademicPeriod::factory()->create(['name' => '2026-1']);

        $file = $this->csvWithLeadership([
            ['CC', '1', 'Docente No Líder', 'nolider@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Planta', '', '', 'No', 'Ingeniería de Sistemas', '2026-1', '2026-01-15'],
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview');

        $this->assertNotEmpty($component->get('rows')[0]['warnings']);

        $component->call('confirm')
            ->assertSet('summary.created', 1)
            ->assertSet('summary.warnings', 1);

        $user = User::where('email', 'nolider@uts.edu.co')->first();
        $this->assertFalse($user->roles->pluck('name')->contains(RoleName::Leader->value));
        $this->assertSame(0, Leadership::where('user_id', $user->id)->count());
    }

    /**
     * Tercer caso: "Sí" sin misional/proceso se rechaza con su mensaje
     * específico (no uno genérico) — la fila nunca se guarda.
     */
    public function test_an_incomplete_leader_row_is_rejected_with_its_message(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        AcademicPeriod::factory()->create(['name' => '2026-1']);

        $file = $this->csvWithLeadership([
            ['CC', '1', 'Docente Incompleto', 'incompleto@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Planta', '', '', 'Sí', '', '2026-1', '2026-01-15'],
        ]);

        $rows = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->get('rows');

        $this->assertSame('reject', $rows[0]['action']);
        $this->assertContains('Para crear el liderazgo debes indicar la misional o proceso.', $rows[0]['errors']);
        $this->assertDatabaseMissing('users', ['email' => 'incompleto@uts.edu.co']);
    }

    /**
     * Cuarto caso: reimportar el mismo archivo no duplica el Leadership
     * (idempotente) — la segunda vuelta resuelve a "Sin cambios".
     */
    public function test_reimporting_the_same_leader_row_does_not_duplicate_the_leadership(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        AcademicPeriod::factory()->create(['name' => '2026-1']);

        $file = $this->csvWithLeadership([
            ['CC', '1', 'Docente Líder', 'lider@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Planta', '', '', 'Sí', 'Ingeniería de Sistemas', '2026-1', '2026-01-15'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm');

        $user = User::where('email', 'lider@uts.edu.co')->first();
        $this->assertSame(1, Leadership::where('user_id', $user->id)->count());

        $secondFile = $this->csvWithLeadership([
            ['CC', '1', 'Docente Líder', 'lider@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Planta', '', '', 'Sí', 'Ingeniería de Sistemas', '2026-1', '2026-01-15'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $secondFile)
            ->call('preview')
            ->call('confirm')
            ->assertSet('summary.created', 0)
            ->assertSet('summary.updated', 0)
            ->assertSet('summary.skipped', 1);

        $this->assertSame(1, Leadership::where('user_id', $user->id)->count());
    }

    /**
     * Quinto caso: las fechas de vinculación (columnas nuevas, distintas
     * de las del liderazgo) se guardan en el usuario creado.
     */
    public function test_employment_dates_are_saved_on_create(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csvWithLeadership([
            ['CC', '1', 'Docente 4M', 'cuatromeses@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo', 'Tiempo completo 4M', '2026-02-01', '2026-05-30', '', '', '', ''],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm')
            ->assertSet('summary.created', 1)
            ->assertSet('summary.rejected', 0);

        $user = User::where('email', 'cuatromeses@uts.edu.co')->first();
        $this->assertSame('2026-02-01', $user->employment_starts_at->format('Y-m-d'));
        $this->assertSame('2026-05-30', $user->employment_ends_at->format('Y-m-d'));
    }

    public function test_a_row_matching_an_existing_user_updates_it_instead_of_creating_a_duplicate(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $existing = User::factory()->create([
            'document_number' => '1',
            'name' => 'Nombre Viejo',
            'email' => 'docente@uts.edu.co',
            'is_active' => true,
        ]);

        $file = $this->csv([
            ['CC', '1', 'Nombre Actualizado', 'docente@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm');

        $component->assertSet('summary.created', 0);
        $component->assertSet('summary.updated', 1);

        $this->assertDatabaseCount('users', 2); // coordinación + el mismo docente, no 3
        $existing->refresh();
        $this->assertSame('Nombre Actualizado', $existing->name);
        $this->assertSame($programUnit->id, $existing->program_unit_id);
        $this->assertTrue($existing->hasRole(RoleName::Teacher));

        // Un usuario ya existente nunca recibe el correo de activación de cuenta nueva.
        Notification::assertNotSentTo($existing, ResetPasswordNotification::class);
    }

    /**
     * Reporte de la directora, punto 1: "al subir dos veces un archivo
     * idéntico, la vista previa dice «Sin cambios» pero el resumen
     * final cuenta la cuenta como «actualizada»" — reproducido tal cual,
     * subiendo e importando el mismo archivo dos veces seguidas.
     */
    public function test_uploading_the_same_file_twice_shows_no_changes_both_in_preview_and_in_the_final_summary(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = fn () => $this->csv([
            ['CC', '1', 'Ana María Pérez', 'ana.perez@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        // Primera subida: crea al docente.
        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file())
            ->call('preview')
            ->call('confirm')
            ->assertSet('summary.created', 1)
            ->assertSet('summary.updated', 0)
            ->assertSet('summary.skipped', 0);

        // Segunda subida del mismo archivo, sin ningún cambio real.
        $second = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file())
            ->call('preview');

        // Vista previa: la fila se resuelve como "Sin cambios".
        $second->assertSet('rows.0.action', 'skip');

        $second->call('confirm')
            ->assertSet('summary.created', 0)
            ->assertSet('summary.updated', 0)
            ->assertSet('summary.skipped', 1)
            ->assertSet('summary.rejected', 0);

        // coordinación + el docente, nunca un segundo usuario ni una fila rechazada.
        $this->assertDatabaseCount('users', 2);
    }

    public function test_records_an_audit_log_entry_with_the_import_summary(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csv([
            ['CC', '1', 'Docente Válido', 'valido@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            ['CC', '2', 'Docente Programa Malo', 'invalido@uts.edu.co', 'Programa Que No Existe', 'Docente', 'Activo'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm');

        $log = AuditLog::where('action', 'teachers_bulk_imported')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertSame($coordination->id, $log->user_id);
        $this->assertSame(1, $log->metadata['created']);
        $this->assertSame(1, $log->metadata['rejected']);
        $this->assertSame('docentes.csv', $log->metadata['file_name']);
    }

    /**
     * Diagnóstico del asistente de importación (archivos grandes pueden
     * tardar varios segundos): preview() y confirm() ya tenían
     * wire:loading/wire:target desde la Prioridad 2 original — esto solo
     * confirma con una prueba real que ese cableado sigue presente en el
     * HTML renderizado, para que un cambio futuro no lo elimine en
     * silencio. El estado real de wire:loading es puramente de cliente
     * (Alpine/Livewire JS); esto verifica únicamente los atributos.
     */
    public function test_the_preview_button_disables_itself_and_shows_a_loading_state_while_processing(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->assertSee('wire:loading.attr="disabled"', false)
            ->assertSee('wire:target="preview"', false)
            ->assertSee('Procesando...');
    }

    public function test_the_confirm_button_disables_itself_and_shows_a_loading_state_while_importing(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csv([
            ['CC', '1', 'Docente Válido', 'valido@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->assertSee('wire:loading.attr="disabled"', false)
            ->assertSee('wire:target="confirm"', false)
            ->assertSee('Importando...');
    }

    public function test_rejected_rows_report_can_be_downloaded_after_confirming(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);

        $file = $this->csv([
            ['CC', '1', 'Docente Programa Malo', 'invalido@uts.edu.co', 'Programa Que No Existe', 'Docente', 'Activo'],
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm');

        $component->assertSet('summary.rejected', 1);

        $response = $component->call('downloadRejected');

        $response->assertFileDownloaded();
    }

    /**
     * Cuadro de seguimiento, punto 14: "procesar un lote mixto (filas
     * válidas, inválidas y repetidas) y comparar el resumen en pantalla,
     * el evento de auditoría y el reporte de rechazados (Excel): mismos
     * conteos, motivos claros por fila y mismo orden". Reproducción con
     * las 4 categorías en el mismo archivo: una fila válida nueva, una
     * fila idéntica a un docente ya existente (omitida, no "actualizada"
     * — punto 12), dos filas con el mismo documento (repetidas dentro
     * del archivo) y una con correo inválido.
     */
    public function test_a_mixed_batch_reports_the_same_counts_and_order_on_screen_in_the_audit_log_and_in_the_rejected_excel(): void
    {
        Notification::fake();

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $existing = User::factory()->create([
            'name' => 'Docente Existente',
            'document_number' => '999',
            'document_type' => 'CC',
            'email' => 'existente@uts.edu.co',
            'program_unit_id' => $programUnit->id,
            'is_active' => true,
        ]);
        $existing->roles()->attach(Role::where('name', RoleName::Teacher->value)->first());

        $file = $this->csv([
            // Fila 2: válida, nueva -> created.
            ['CC', '1', 'Docente Nuevo', 'nuevo@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            // Fila 3: idéntica al docente ya existente -> skip (punto 12).
            ['CC', '999', 'Docente Existente', 'existente@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            // Filas 4 y 5: mismo documento entre sí -> ambas rejected.
            ['CC', '2', 'Docente Repetido Uno', 'repetido.uno@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            ['CC', '2', 'Docente Repetido Dos', 'repetido.dos@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            // Fila 6: correo inválido -> rejected.
            ['CC', '3', 'Docente Correo Malo', 'esto-no-es-un-correo', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview');

        // Vista previa: cada fila resuelve a la acción esperada, en el
        // mismo orden del archivo (filas 2 a 6).
        $rows = $component->get('rows');
        $this->assertSame([2, 3, 4, 5, 6], array_column($rows, 'row_number'));
        $this->assertSame(['create', 'skip', 'reject', 'reject', 'reject'], array_column($rows, 'action'));

        $component->call('confirm');

        // Resumen en pantalla.
        $component->assertSet('summary.created', 1)
            ->assertSet('summary.updated', 0)
            ->assertSet('summary.skipped', 1)
            ->assertSet('summary.rejected', 3);

        // Evento de auditoría: mismos conteos que el resumen en pantalla.
        $log = AuditLog::where('action', 'teachers_bulk_imported')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(5, $log->metadata['processed']);
        $this->assertSame(1, $log->metadata['created']);
        $this->assertSame(0, $log->metadata['updated']);
        $this->assertSame(1, $log->metadata['skipped']);
        $this->assertSame(3, $log->metadata['rejected']);

        // Reporte de rechazados (Excel): mismas 3 filas, mismo orden
        // (filas 4, 5 y 6 del archivo) y un motivo claro y específico por
        // fila — nunca un mensaje genérico compartido entre todas.
        $download = $component->call('downloadRejected');
        $download->assertFileDownloaded('docentes-rechazados.xlsx');

        $content = base64_decode(data_get($download->effects, 'download.content'));
        $tmpPath = tempnam(sys_get_temp_dir(), 'rechazados').'.xlsx';
        file_put_contents($tmpPath, $content);

        $sheet = IOFactory::load($tmpPath)->getActiveSheet();
        $exportedRows = $sheet->toArray(null, true, true, false);
        unset($exportedRows[0]); // encabezados

        $exportedRows = array_values($exportedRows);

        $this->assertCount(3, $exportedRows);
        // Columnas: fila, tipo_documento, numero_documento, nombre_completo,
        // correo_institucional, codigo_programa, roles, estado,
        // tipo_vinculacion, fecha_inicio_vinculacion, fecha_fin_vinculacion,
        // es_lider, misional_o_proceso, periodo, fecha_desde,
        // motivo_rechazo (índice 15).
        $this->assertSame(['4', '5', '6'], array_column($exportedRows, 0));
        $this->assertStringContainsString('duplicado dentro del archivo', $exportedRows[0][15]);
        $this->assertStringContainsString('duplicado dentro del archivo', $exportedRows[1][15]);
        $this->assertStringContainsString('correo electrónico válida', $exportedRows[2][15]);

        unlink($tmpPath);
    }

    /**
     * Bug real reportado tras la Prioridad 2: el correo de activación nunca
     * llegó a Mailpit. El diagnóstico confirmó que el código estaba
     * correcto — Password::sendResetLink() encolaba bien el job, pero
     * ningún `php artisan queue:work` estaba corriendo para procesarlo
     * (QUEUE_CONNECTION=database en local exige un worker aparte). Los
     * demás tests de este archivo usan Notification::fake(), que
     * intercepta ANTES de tocar la cola real — nunca habrían detectado ese
     * escenario. Este test fuerza la conexión `database` (testing usa
     * `sync` por defecto, que ejecutaría la notificación en el momento sin
     * pasar por ninguna tabla) para verificar, sin falsear nada, que:
     * 1) el job realmente llega a la tabla `jobs` con el destinatario
     *    correcto, y 2) un worker real lo procesa sin errores.
     */
    public function test_the_activation_email_is_queued_in_the_real_jobs_table_and_processes_without_error(): void
    {
        Config::set('queue.default', 'database');

        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csv([
            ['CC', '1', 'Docente Nuevo', 'docente.nuevo@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->call('confirm');

        $teacher = User::where('email', 'docente.nuevo@uts.edu.co')->firstOrFail();

        $job = DB::table('jobs')->first();

        $this->assertNotNull($job, 'El correo de activación no se encoló en la tabla jobs real.');
        $this->assertStringContainsString('ResetPasswordNotification', $job->payload);
        $this->assertSame(0, $job->attempts, 'El job no debería haber sido tomado todavía por ningún worker.');

        // El job solo serializa un ModelIdentifier (clase + id); al
        // deserializarlo aquí, Laravel lo resuelve de vuelta a un modelo
        // real (mismo mecanismo que usa el worker) — se compara contra el
        // id real del docente creado, no contra su correo en texto plano.
        $command = unserialize(json_decode($job->payload, true)['data']['command']);
        $this->assertSame([$teacher->id], $command->notifiables->pluck('id')->all());

        // Ahora sí, un worker real procesa la cola — reproduce exactamente
        // el "php artisan queue:work" que faltó correr durante el bug real.
        $this->artisan('queue:work', ['--stop-when-empty' => true])->assertExitCode(0);

        $this->assertSame(0, DB::table('jobs')->count(), 'El job debió procesarse y salir de la cola.');
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'El procesamiento del job no debió fallar.');
    }

    /**
     * Mejora de usabilidad de la plantilla, tarea 2 y 6: un archivo con la
     * fila de avisos (encabezados en la fila 2, datos desde la fila 3) se
     * lee igual de bien que uno antiguo sin esa fila (encabezados en la
     * fila 1 — ya cubierto por las demás pruebas de este archivo, que usan
     * csv()/csvWithEmploymentType()/csvWithLeadership()).
     */
    public function test_a_file_with_a_notice_row_above_the_headers_is_read_correctly(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csvWithNoticeRow([
            ['CC', '1', 'Docente Con Aviso', 'con.aviso@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        $rows = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->assertSet('step', 'preview')
            ->get('rows');

        $this->assertCount(1, $rows);
        $this->assertSame([], $rows[0]['errors']);
        $this->assertSame('create', $rows[0]['action']);

        // La fila de avisos queda en la fila 1 (sin consecuencia visible en
        // el conteo de filas de datos ya validado arriba) — el encabezado
        // en la fila 2 hace que la primera fila de datos sea la 3, no la 2.
        $this->assertSame(3, $rows[0]['row_number']);
        $this->assertSame('Docente Con Aviso', $rows[0]['data']['nombre_completo']);
    }

    /**
     * Mejora de usabilidad de la plantilla, tarea 6: la fila de avisos
     * nunca se importa como dato — ni siquiera como una fila rechazada.
     */
    public function test_the_notice_row_is_never_imported_as_data(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $file = $this->csvWithNoticeRow([
            ['CC', '1', 'Docente De Prueba', 'prueba@uts.edu.co', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        $rows = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->get('rows');

        // Una sola fila procesada en total: la de avisos nunca llegó a
        // validateRows() como una fila más (ni válida ni rechazada).
        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString('Aviso', collect($rows)->pluck('data')->flatten()->implode(' '));
    }

    /**
     * Mejora de usabilidad de la plantilla, tarea 2 y 6: los números de
     * fila de una fila rechazada siguen coincidiendo con la fila real de
     * Excel aunque haya una fila de avisos encima de los encabezados.
     */
    public function test_rejected_row_numbers_match_the_real_excel_row_when_a_notice_row_is_present(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $file = $this->csvWithNoticeRow([
            // Fila 3 de Excel: válida (sin programa, igual se rechaza por
            // el correo, pero sirve para confirmar el número de fila).
            ['CC', '1', '', 'esto-no-es-un-correo', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
            // Fila 4 de Excel: otra fila rechazada, para confirmar que el
            // número sigue avanzando de uno en uno después de la primera.
            ['CC', '2', '', 'tampoco-es-un-correo', 'Ingeniería de Sistemas', 'Docente', 'Activo'],
        ]);

        $rows = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->get('rows');

        $this->assertSame([3, 4], array_column($rows, 'row_number'));
        $this->assertSame(['reject', 'reject'], array_column($rows, 'action'));
    }

    /**
     * Prueba de extremo a extremo con el archivo real que descarga
     * Coordinación (no una recreación en CSV): confirma que la plantilla
     * generada por TeacherImportTemplateExport — con su encabezado en la
     * fila 1 y su fila de ejemplo en la fila 2 — se puede editar y volver
     * a subir sin ningún ajuste manual de filas.
     */
    public function test_the_real_downloaded_template_can_be_edited_and_reimported(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $programUnit = ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $response = $this->actingAs($coordination)->get('/admin/users/import/template');
        $tmpPath = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        file_put_contents($tmpPath, $response->streamedContent());

        $spreadsheet = IOFactory::load($tmpPath);
        $sheet = $spreadsheet->getSheetByName('Plantilla');
        // Fila de ejemplo (fila 2): se reemplaza el marcador de programa
        // por uno real, para que la fila quede válida (el resto de la
        // fila de ejemplo ya es válido tal cual la genera la plantilla).
        $sheet->setCellValue('E2', $programUnit->name);

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($tmpPath);

        $file = UploadedFile::fake()->createWithContent('plantilla-editada.xlsx', file_get_contents($tmpPath));

        $rows = Livewire::actingAs($coordination)
            ->test(TeacherImportWizard::class)
            ->set('file', $file)
            ->call('preview')
            ->assertSet('step', 'preview')
            ->get('rows');

        $this->assertCount(1, $rows);
        $this->assertSame([], $rows[0]['errors']);
        $this->assertSame('create', $rows[0]['action']);
        // Encabezados en la fila 1, así que la única fila de datos (la de
        // ejemplo editada) es la fila 2 de Excel.
        $this->assertSame(2, $rows[0]['row_number']);

        unlink($tmpPath);
    }
}
