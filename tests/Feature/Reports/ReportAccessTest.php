<?php

namespace Tests\Feature\Reports;

use App\Enums\EvidenceStatus;
use App\Enums\RoleName;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\InstitutionSettings;
use App\Models\Role;
use App\Models\ProgramUnit;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\Reports\ReportBuilder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ReportAccessTest extends TestCase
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

    public function test_teacher_and_leader_cannot_access_reports(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);
        $leader = $this->userWithRole(RoleName::Leader);

        $this->actingAs($teacher)->get('/reports/consolidated')->assertForbidden();
        $this->actingAs($leader)->get('/reports/consolidated')->assertForbidden();
    }

    public function test_administrator_coordination_and_auditor_can_access_reports(): void
    {
        foreach ([RoleName::Administrator, RoleName::Coordination, RoleName::Auditor] as $role) {
            $user = $this->userWithRole($role);
            $this->actingAs($user)->get('/reports/consolidated')->assertOk();
        }
    }

    public function test_teacher_report_pdf_download_is_forbidden_for_a_teacher(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create();

        $this->actingAs($teacher)
            ->get("/reports/teacher/pdf?teacher={$teacher->id}&period={$period->id}")
            ->assertForbidden();
    }

    public function test_teacher_report_pdf_downloads_as_a_pdf_file(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)
            ->get("/reports/teacher/pdf?teacher={$teacher->id}&period={$period->id}");

        $response->assertOk();
        $this->assertEquals('application/pdf', $response->headers->get('content-type'));
    }

    public function test_teacher_report_file_name_uses_the_teacher_id_not_their_name(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $teacher->update(['name' => 'Diego Apellido Docente']);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);

        $pdf = $this->actingAs($admin)
            ->get("/reports/teacher/pdf?teacher={$teacher->id}&period={$period->id}");
        $excel = $this->actingAs($admin)
            ->get("/reports/teacher/excel?teacher={$teacher->id}&period={$period->id}");

        foreach ([$pdf, $excel] as $response) {
            $disposition = strtolower($response->headers->get('content-disposition'));

            $this->assertStringContainsString("informe-individual-{$teacher->id}-2026-1", $disposition);
            $this->assertStringNotContainsString('diego', $disposition);
            $this->assertStringNotContainsString('apellido', $disposition);
            $this->assertStringNotContainsString('docente', $disposition);
        }
    }

    public function test_activity_report_file_name_still_describes_the_activity_no_personal_data_to_anonymize(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);
        $activity = Activity::factory()->create(['name' => 'Clases teóricas']);

        $response = $this->actingAs($admin)
            ->get("/reports/activity/pdf?activity={$activity->id}&period={$period->id}");

        $this->assertStringContainsString('clases-teoricas', $response->headers->get('content-disposition'));
    }

    public function test_consolidated_excel_downloads_as_a_spreadsheet(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");

        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));
    }

    public function test_activity_report_excel_downloads_as_a_spreadsheet(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();

        $response = $this->actingAs($admin)
            ->get("/reports/activity/excel?activity={$activity->id}&period={$period->id}");

        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));
    }

    /**
     * Prioridad 6, parte 2: los enlaces de drill-down pasan period+activity
     * como query params para que ActivityReport arranque ya filtrado — este
     * test confirma que el componente de verdad los lee (#[Url]), no solo
     * que el Dashboard arma el href correcto.
     */
    public function test_activity_report_reads_period_and_activity_from_the_query_string(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);
        $activity = Activity::factory()->create(['name' => 'Clases teóricas']);

        $this->actingAs($admin)
            ->get(route('reports.activity', ['period' => $period->id, 'activity' => $activity->id]))
            ->assertOk()
            ->assertSee('Clases teóricas');
    }

    /**
     * Mismo caso para TeacherReport (destino del drill-down de "Consolidado
     * por docente" en el Dashboard).
     */
    public function test_teacher_report_reads_period_and_teacher_from_the_query_string(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $teacher->update(['name' => 'Docente De Prueba']);

        $this->actingAs($admin)
            ->get(route('reports.teacher', ['period' => $period->id, 'teacher' => $teacher->id]))
            ->assertOk()
            ->assertSee('Docente De Prueba');
    }

    /**
     * Prioridad 6, punto 2: el Excel exportado quedaba sin ningún rastro de
     * la identidad institucional configurable (Prioridad 3) — solo el PDF
     * la usaba. Verifica el contenido real de la celda, no solo que el
     * archivo descargue — ver ReportTheme::styleExcelSheet().
     */
    public function test_excel_export_includes_the_configured_institution_name_in_its_header(): void
    {
        InstitutionSettings::current()->update(['name' => 'Institución de Prueba XYZ']);

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();

        $this->assertStringContainsString('Institución de Prueba XYZ', (string) $sheet->getCell('A1')->getValue());

        unlink($tempPath);
    }

    /**
     * Prioridad 6, punto 2: el Excel no mostraba fecha/hora de generación,
     * a diferencia del PDF. Verifica el contenido real de la celda.
     */
    public function test_excel_export_includes_the_generation_timestamp(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();

        $this->assertStringContainsString('Generado el', (string) $sheet->getCell('A3')->getValue());

        unlink($tempPath);
    }

    /**
     * Reporte de la directora, punto 5: el Excel exportado no dejaba
     * ningún rastro de los filtros aplicados (periodo, docente,
     * actividad, estado) — a diferencia del PDF, que ya los mostraba.
     * Mismo umbral que el PDF (ExportsTabularReport::pdf(),
     * $minFiltersToShow = 2 para los informes del módulo 9): con periodo
     * + docente activos, debe verse la línea completa, incluido estado.
     */
    public function test_excel_export_includes_the_applied_filters_summary(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);
        $teacher = $this->userWithRole(RoleName::Teacher);

        $response = $this->actingAs($admin)->get(
            "/reports/consolidated/excel?period={$period->id}&teacher={$teacher->id}&status=approved"
        );
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();
        $cellA4 = (string) $sheet->getCell('A4')->getValue();

        $this->assertStringContainsString('Filtros aplicados:', $cellA4);
        $this->assertStringContainsString('Periodo: 2026-1', $cellA4);
        $this->assertStringContainsString("Docente: {$teacher->name}", $cellA4);
        $this->assertStringContainsString('Estado: Aprobado', $cellA4);

        unlink($tempPath);
    }

    /**
     * Reporte de la directora, punto 5: a diferencia del informe
     * Consolidado (que ya etiquetaba Docente/Actividad), el informe
     * individual por docente nunca anunciaba al propio docente como
     * filtro aplicado, aunque es un parámetro obligatorio tan "filtro"
     * como el periodo — mismo texto en PDF y Excel, comparten el mismo
     * arreglo $filtersSummary en el controlador.
     */
    public function test_teacher_report_excel_labels_the_teacher_as_an_applied_filter(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);
        $teacher = $this->userWithRole(RoleName::Teacher);

        $response = $this->actingAs($admin)->get("/reports/teacher/excel?period={$period->id}&teacher={$teacher->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();
        $cellA4 = (string) $sheet->getCell('A4')->getValue();

        $this->assertStringContainsString('Filtros aplicados:', $cellA4);
        $this->assertStringContainsString('Periodo: 2026-1', $cellA4);
        $this->assertStringContainsString("Docente: {$teacher->name}", $cellA4);

        unlink($tempPath);
    }

    /**
     * Mismo hallazgo que el informe por docente: la actividad nunca se
     * anunciaba como filtro aplicado en el informe por actividad.
     */
    public function test_activity_report_excel_labels_the_activity_as_an_applied_filter(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create(['name' => '2026-1']);
        $activity = Activity::factory()->create(['name' => 'Preparación de clase']);

        $response = $this->actingAs($admin)->get("/reports/activity/excel?period={$period->id}&activity={$activity->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();
        $cellA4 = (string) $sheet->getCell('A4')->getValue();

        $this->assertStringContainsString('Filtros aplicados:', $cellA4);
        $this->assertStringContainsString('Periodo: 2026-1', $cellA4);
        $this->assertStringContainsString("Actividad: {$activity->component->name} — {$activity->name}", $cellA4);

        unlink($tempPath);
    }

    /**
     * Mismo umbral que el PDF: con un solo filtro activo (el periodo,
     * siempre presente en los 4 informes del módulo 9), la línea de
     * filtros no debe aparecer — repetirla sería redundante con el
     * título del informe, que ya deja claro de qué periodo se trata.
     */
    public function test_excel_export_omits_the_filters_summary_with_only_one_filter_active(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();

        $this->assertStringNotContainsString('Filtros aplicados:', (string) $sheet->getCell('A4')->getValue());

        unlink($tempPath);
    }

    /**
     * Prioridad 6, punto 6: cuando hay más de un filtro activo, el PDF debe
     * mostrar una sección explícita "Filtros aplicados:" en vez de dejarlo
     * solo implícito en el título — probado directamente sobre la plantilla
     * (sin pasar por DomPDF), que es lo que de verdad decide si se muestra.
     */
    public function test_pdf_template_shows_filters_summary_only_when_more_than_one_filter_is_active(): void
    {
        // La plantilla ahora también muestra quién generó el documento
        // (cuadro de seguimiento, punto 20) — necesita un usuario
        // autenticado, igual que en producción (la ruta real siempre pasa
        // por el middleware de rol).
        $this->actingAs($this->userWithRole(RoleName::Administrator));

        $report = ['title' => 'Informe de prueba', 'sections' => [], 'summary' => null];

        $htmlWithFilters = view('reports.pdf.report', $report + [
            'filtersSummary' => ['Periodo' => '2026-1', 'Estado' => 'Aprobado'],
        ])->render();

        $this->assertStringContainsString('Filtros aplicados:', $htmlWithFilters);
        $this->assertStringContainsString('Periodo: 2026-1', $htmlWithFilters);
        $this->assertStringContainsString('Estado: Aprobado', $htmlWithFilters);

        $htmlWithOnlyPeriod = view('reports.pdf.report', $report + ['filtersSummary' => null])->render();

        $this->assertStringNotContainsString('Filtros aplicados:', $htmlWithOnlyPeriod);
    }

    /**
     * Prioridad 6, punto 5: una falla real durante la generación (acá
     * simulada con un logo institucional corrupto, el mismo ejemplo que
     * pidió verificar) nunca debe llegar al usuario como una página 500
     * cruda — debe volver al informe con un mensaje claro en español.
     */
    public function test_excel_export_shows_a_friendly_error_instead_of_a_raw_500_when_generation_fails(): void
    {
        Storage::fake('institution');
        Storage::disk('institution')->put('logo-mark/corrupt.png', 'esto no es una imagen real');
        InstitutionSettings::current()->update(['logo_mark_path' => 'logo-mark/corrupt.png']);

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");

        $response->assertRedirect(route('reports.consolidated', ['period' => $period->id]));
        $this->assertSame(
            'No se pudo generar el documento. Intenta de nuevo o contacta al administrador si el problema persiste.',
            session('error')
        );

        // Bloque de ajustes de interfaz, punto 5 (parte 2): el bloque propio
        // de este informe se reemplazó por <x-flash-message />, registrado
        // en layouts/app.blade.php — confirma que el mensaje de verdad se
        // ve en la pantalla a la que redirige, no solo que quedó en sesión.
        $this->actingAs($admin)
            ->get(route('reports.consolidated', ['period' => $period->id]))
            ->assertSee('No se pudo generar el documento. Intenta de nuevo o contacta al administrador si el problema persiste.');
    }

    /**
     * Bloque de ajustes de interfaz, punto 5 (parte 2): mismo caso que el
     * de "Consolidado" de arriba, pero para los otros 3 informes cuyo
     * bloque local también se reemplazó por <x-flash-message /> — cada uno
     * es su propia vista Blade, así que hay que confirmarlo en las 4, no
     * solo en una.
     */
    public function test_teacher_excel_export_failure_message_is_visible_on_the_real_report_page(): void
    {
        Storage::fake('institution');
        Storage::disk('institution')->put('logo-mark/corrupt.png', 'esto no es una imagen real');
        InstitutionSettings::current()->update(['logo_mark_path' => 'logo-mark/corrupt.png']);

        $admin = $this->userWithRole(RoleName::Administrator);
        $teacher = $this->userWithRole(RoleName::Teacher);
        $period = AcademicPeriod::factory()->create();

        $this->actingAs($admin)->get("/reports/teacher/excel?teacher={$teacher->id}&period={$period->id}");

        $this->actingAs($admin)
            ->get(route('reports.teacher', ['teacher' => $teacher->id, 'period' => $period->id]))
            ->assertSee('No se pudo generar el documento. Intenta de nuevo o contacta al administrador si el problema persiste.');
    }

    public function test_activity_excel_export_failure_message_is_visible_on_the_real_report_page(): void
    {
        Storage::fake('institution');
        Storage::disk('institution')->put('logo-mark/corrupt.png', 'esto no es una imagen real');
        InstitutionSettings::current()->update(['logo_mark_path' => 'logo-mark/corrupt.png']);

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();

        $this->actingAs($admin)->get("/reports/activity/excel?activity={$activity->id}&period={$period->id}");

        $this->actingAs($admin)
            ->get(route('reports.activity', ['activity' => $activity->id, 'period' => $period->id]))
            ->assertSee('No se pudo generar el documento. Intenta de nuevo o contacta al administrador si el problema persiste.');
    }

    public function test_cross_cutting_excel_export_failure_message_is_visible_on_the_real_report_page(): void
    {
        Storage::fake('institution');
        Storage::disk('institution')->put('logo-mark/corrupt.png', 'esto no es una imagen real');
        InstitutionSettings::current()->update(['logo_mark_path' => 'logo-mark/corrupt.png']);

        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();

        $this->actingAs($admin)->get("/reports/cross-cutting/excel?period={$period->id}");

        $this->actingAs($admin)
            ->get(route('reports.cross-cutting', ['period' => $period->id]))
            ->assertSee('No se pudo generar el documento. Intenta de nuevo o contacta al administrador si el problema persiste.');
    }

    /**
     * Un id inexistente en la URL sigue siendo un 404 real — el manejo de
     * errores de la generación no debe disfrazar esto como un "no se pudo
     * generar" genérico.
     */
    public function test_export_with_a_nonexistent_period_id_still_returns_a_real_404(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $this->actingAs($admin)
            ->get('/reports/consolidated/excel?period=999999')
            ->assertNotFound();
    }

    /**
     * Cuadro de seguimiento, punto 20: ni el PDF ni el Excel dejaban
     * constancia de quién generó el archivo, solo de cuándo. Verifica el
     * contenido real de la celda, igual que las pruebas de identidad/fecha
     * de arriba.
     */
    public function test_excel_export_includes_who_generated_it(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $admin->update(['name' => 'Coordinadora De Prueba']);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();
        $this->assertStringContainsString('por Coordinadora De Prueba', (string) $sheet->getCell('A3')->getValue());

        unlink($tempPath);
    }

    public function test_pdf_template_includes_who_generated_it(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $admin->update(['name' => 'Coordinadora De Prueba']);
        $this->actingAs($admin);

        $html = view('reports.pdf.report', [
            'title' => 'Informe de prueba',
            'sections' => [],
            'summary' => null,
        ])->render();

        $this->assertStringContainsString('por Coordinadora De Prueba', $html);
    }

    /**
     * Cuadro de seguimiento, punto 20: cuando una sección no tiene filas,
     * el PDF ya mostraba "Sin datos." (ver report.blade.php) pero el Excel
     * dejaba la tabla con solo encabezados, sin ninguna indicación
     * explícita — un periodo sin ninguna asignación ni evidencia expone
     * el caso en las 3 secciones del informe consolidado.
     */
    public function test_excel_export_shows_an_explicit_message_when_a_section_has_no_rows(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $spreadsheet = IOFactory::load($tempPath);
        $this->assertSame(3, $spreadsheet->getSheetCount());

        // Solo "Consolidado por docente..." (hoja 0, sin ninguna evidencia)
        // y "Resumen por docente" (sin ningún docente con evidencias) están
        // realmente vacías. "Resumen por estado" SIEMPRE tiene una fila por
        // cada EvidenceStatus, aunque su conteo sea 0 — eso no es "sin
        // datos", es la cuenta real (cero) de cada estado.
        foreach ([$spreadsheet->getSheet(0), $spreadsheet->getSheetByName('Resumen por docente')] as $sheet) {
            $cells = collect($sheet->toArray())->flatten()->filter()->all();
            $this->assertContains('Sin datos.', $cells, "La hoja '{$sheet->getTitle()}' no muestra 'Sin datos.' estando vacía.");
        }

        unlink($tempPath);
    }

    /**
     * Cuadro de seguimiento, punto 20: el archivo exportado debe traer
     * exactamente los mismos datos que arma ReportBuilder (la misma fuente
     * que alimenta la pantalla) para el mismo conjunto de filtros, y en el
     * mismo orden alfabético. 'Zoe'/'Ana' se crean fuera de orden a
     * propósito para que la comparación no pase por casualidad.
     */
    public function test_consolidated_excel_summary_matches_report_builder_for_the_same_filters_and_is_sorted(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();

        $zoe = $this->userWithRole(RoleName::Teacher);
        $zoe->update(['name' => 'Zoe Ramírez']);
        $ana = $this->userWithRole(RoleName::Teacher);
        $ana->update(['name' => 'Ana Torres']);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'is_mandatory' => true,
        ]);
        $deliverable->recipients()->attach([$zoe->id, $ana->id]);

        foreach ([$zoe, $ana] as $teacher) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
            Evidence::factory()->create([
                'user_id' => $teacher->id,
                'deliverable_id' => $deliverable->id,
                'status' => $teacher->is($zoe) ? EvidenceStatus::Approved : EvidenceStatus::Pending,
            ]);
        }

        $expectedRows = collect(ReportBuilder::consolidated($period)['sections'])
            ->firstWhere('title', 'Resumen por docente')['rows'];

        $response = $this->actingAs($admin)->get("/reports/consolidated/excel?period={$period->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getSheetByName('Resumen por docente');
        $actualRows = array_values(array_filter(
            $sheet->toArray(),
            fn ($row) => in_array($row[0] ?? null, ['Ana Torres', 'Zoe Ramírez'], true)
        ));

        unlink($tempPath);

        $this->assertEquals(['Ana Torres', 'Zoe Ramírez'], array_column($actualRows, 0));
        $this->assertEquals($expectedRows[0], array_slice($actualRows[0], 0, 4));
        $this->assertEquals($expectedRows[1], array_slice($actualRows[1], 0, 4));
    }

    /**
     * Prompt 1 (horas con decimales), RF9/RF10: sustituto automatizado de
     * la prueba en pantalla pedida por el prompt (un docente medio tiempo
     * guardando 0,66 y uno tiempo completo guardando 5,33) — no se pudo
     * abrir un navegador real en este entorno (ver entrega final), así que
     * esta prueba pasa por las mismas rutas HTTP y la misma vista
     * (Distribución, informe individual en pantalla, el mismo HTML que
     * dompdf convierte a PDF, y el Excel real) que vería Coordinación o
     * Administración.
     */
    public function test_decimal_hours_show_with_a_comma_on_screen_and_pdf_and_as_a_real_number_in_excel(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();

        $halfTimeTeacher = $this->userWithRole(RoleName::Teacher);
        $halfTimeTeacher->update(['employment_type' => 'medio_tiempo_11m']);
        $fullTimeTeacher = $this->userWithRole(RoleName::Teacher);
        $fullTimeTeacher->update(['employment_type' => 'tiempo_completo_11m']);

        TeacherAssignment::factory()->create([
            'user_id' => $halfTimeTeacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => '0.66',
        ]);
        TeacherAssignment::factory()->create([
            'user_id' => $fullTimeTeacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => '5.33',
        ]);

        // Distribución: coma, sin ceros sobrantes (RF8).
        $this->actingAs($admin)
            ->get("/distribution?periodFilter={$period->id}")
            ->assertSee('0,66')
            ->assertSee('5,33');

        // Informe individual en pantalla (misma vista que Coordinación/Administración).
        $this->actingAs($admin)
            ->get(route('reports.teacher', ['teacher' => $halfTimeTeacher->id, 'period' => $period->id]))
            ->assertSee('0,66');
        $this->actingAs($admin)
            ->get(route('reports.teacher', ['teacher' => $fullTimeTeacher->id, 'period' => $period->id]))
            ->assertSee('5,33');

        // PDF: se renderiza el mismo HTML que dompdf convierte a PDF.
        $this->assertStringContainsString(
            '0,66',
            view('reports.pdf.report', ReportBuilder::teacher($halfTimeTeacher, $period))->render()
        );
        $this->assertStringContainsString(
            '5,33',
            view('reports.pdf.report', ReportBuilder::teacher($fullTimeTeacher, $period))->render()
        );

        // Excel: celda numérica real (con punto), no texto (RF9).
        $response = $this->actingAs($admin)
            ->get("/reports/teacher/excel?teacher={$halfTimeTeacher->id}&period={$period->id}");
        $response->assertOk();

        $tempPath = tempnam(sys_get_temp_dir(), 'sigae-excel-test').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        $sheet = IOFactory::load($tempPath)->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, true);
        $headerRow = null;
        foreach ($rows as $rowIndex => $row) {
            if (in_array('Horas asignadas', $row, true)) {
                $headerRow = $rowIndex;
                break;
            }
        }
        $this->assertNotNull($headerRow, 'La hoja no tiene la columna "Horas asignadas".');

        $column = array_search('Horas asignadas', $rows[$headerRow], true);
        $cell = $sheet->getCell($column.($headerRow + 1));

        unlink($tempPath);

        $this->assertSame(0.66, $cell->getValue());
        $this->assertSame(
            \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC,
            $cell->getDataType(),
            'La celda de horas asignadas debe quedar como número en Excel, no como texto.'
        );
    }
}
