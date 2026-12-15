<?php

namespace Tests\Feature\Admin;

use App\Enums\RoleName;
use App\Exports\TeacherImportTemplateDataSheet;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\TeacherImport\TeacherImportService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class TeacherImportTemplateTest extends TestCase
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

    /**
     * Revisión de la directora, punto 8: el asistente (y su plantilla)
     * pasa de ser de Administración a ser exclusivo de Coordinación.
     */
    public function test_coordination_can_download_the_import_template(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $response = $this->actingAs($coordination)->get('/admin/users/import/template');

        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));
    }

    public function test_administrator_cannot_download_the_import_template(): void
    {
        $admin = $this->userWithRole(RoleName::Administrator);

        $this->actingAs($admin)->get('/admin/users/import/template')->assertForbidden();
    }

    public function test_teacher_cannot_download_the_import_template(): void
    {
        $teacher = $this->userWithRole(RoleName::Teacher);

        $this->actingAs($teacher)->get('/admin/users/import/template')->assertForbidden();
    }

    /**
     * No solo que el archivo se descargue sin errores: verifica el formato
     * real pedido (encabezado en negrita, encabezado congelado, ancho de
     * columna ajustado, listas desplegables en roles/estado) abriendo el
     * .xlsx generado con PhpSpreadsheet, igual que lo abriría Excel.
     */
    public function test_the_template_file_has_the_expected_formatting(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $response = $this->actingAs($coordination)->get('/admin/users/import/template');

        $tmpPath = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        file_put_contents($tmpPath, $response->streamedContent());

        $spreadsheet = IOFactory::load($tmpPath);
        $sheet = $spreadsheet->getSheetByName('Plantilla');

        $this->assertNotNull($sheet);

        // Los encabezados viven en la fila 1 (sin fila de avisos encima):
        // ajuste tras la segunda revisión de la directora, que pidió
        // quitar la fila roja y volver a dejar los encabezados en la fila
        // 1, manteniendo la detección flexible de encabezados en el
        // importador por compatibilidad con archivos antiguos.
        $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        $this->assertSame('FFFFFF', $sheet->getStyle('A1')->getFont()->getColor()->getRGB());
        $this->assertNotEmpty($sheet->getStyle('A1')->getFill()->getStartColor()->getRGB());

        $this->assertSame('A2', $sheet->getFreezePane());

        // Anchos fijos (no ShouldAutoSize) — ver tarea 1 del encargo:
        // "codigo_programa" (la columna que se veía cortada) debe quedar
        // en un ancho razonable, no en el valor por defecto de ~8.43.
        $this->assertGreaterThanOrEqual(18, $sheet->getColumnDimension('E')->getWidth());
        $this->assertLessThanOrEqual(30, $sheet->getColumnDimension('E')->getWidth());

        $this->assertNotNull($sheet->getCell('F2')->getDataValidation());
        $this->assertStringContainsString('Docente', $sheet->getCell('F2')->getDataValidation()->getFormula1());
        $this->assertNotNull($sheet->getCell('G2')->getDataValidation());
        $this->assertStringContainsString('Activo', $sheet->getCell('G2')->getDataValidation()->getFormula1());

        // tipo_vinculacion: columna opcional agregada al final (H),
        // también con su propia lista desplegable.
        $this->assertSame('tipo_vinculacion', $sheet->getCell('H1')->getValue());
        $this->assertNotNull($sheet->getCell('H2')->getDataValidation());
        $this->assertStringContainsString('Planta', $sheet->getCell('H2')->getDataValidation()->getFormula1());

        // Nota del encabezado (tarea 3 del encargo): detalle largo en un
        // comentario sobre la celda del nombre de columna.
        $this->assertStringContainsString('Tipo de documento', $sheet->getComment('A1')->getText()->getPlainText());

        unlink($tmpPath);
    }

    /**
     * Reporte de la directora, punto 3 de la revisión de perfil
     * Administrador: la fila de ejemplo usaba "Ingeniería de Sistemas"
     * como codigo_programa — un programa real que puede no existir en
     * el catálogo de un despliegue dado, y cuya ausencia rechazaba la
     * fila con un error confuso al subir la plantilla sin editarla.
     */
    public function test_the_example_row_uses_the_generic_placeholder_not_a_real_program_name(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $response = $this->actingAs($coordination)->get('/admin/users/import/template');

        $tmpPath = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        file_put_contents($tmpPath, $response->streamedContent());

        $spreadsheet = IOFactory::load($tmpPath);
        $sheet = $spreadsheet->getSheetByName('Plantilla');

        $this->assertSame(TeacherImportTemplateDataSheet::EXAMPLE_PROGRAM_PLACEHOLDER, $sheet->getCell('E2')->getValue());

        $instructions = $spreadsheet->getSheetByName('Instrucciones');
        $this->assertNotNull($instructions);
        $instructionsText = collect(range(1, $instructions->getHighestRow()))
            ->map(fn ($row) => (string) $instructions->getCell("A{$row}")->getValue())
            ->implode(' ');
        $this->assertStringContainsString(TeacherImportTemplateDataSheet::EXAMPLE_PROGRAM_PLACEHOLDER, $instructionsText);

        unlink($tmpPath);
    }

    /**
     * Garantiza que la fila de ejemplo, sin editar, nunca se importa
     * por accidente — sin importar qué programas existan en un
     * despliegue dado, EXAMPLE_PROGRAM_PLACEHOLDER nunca coincide con
     * ninguno real, así que la fila siempre se rechaza.
     */
    public function test_the_example_row_is_always_rejected_when_imported_unedited(): void
    {
        ProgramUnit::factory()->create(['name' => 'Ingeniería de Sistemas']);
        ProgramUnit::factory()->create(['name' => TeacherImportTemplateDataSheet::EXAMPLE_PROGRAM_PLACEHOLDER.' pero no exacto']);

        $exampleRow = (new TeacherImportTemplateDataSheet)->array()[0];
        $headers = (new TeacherImportTemplateDataSheet)->headings();

        $row = collect(array_combine($headers, $exampleRow));
        $rows = new Collection([$row]);

        $administrator = $this->userWithRole(RoleName::Administrator);

        $result = app(TeacherImportService::class)->validateRows($rows, $administrator);

        $this->assertSame('reject', $result[0]['action']);
        $this->assertTrue(
            collect($result[0]['errors'])->contains(fn ($e) => str_contains($e, 'no existe en los programas académicos registrados'))
        );

        $this->assertDatabaseMissing('users', ['email' => $exampleRow[3]]);
    }

    /**
     * Hallazgo tras revisión: la tabla "Errores que rechazan la fila"
     * escribía el valor de "Cómo corregirlo" en la columna B, pero esa
     * columna queda dentro de la combinación A:C de "Mensaje" — Excel solo
     * muestra el valor de la celda superior izquierda de una combinación,
     * así que "Cómo corregirlo" (combinada D:E) se veía vacía. También
     * confirma que "Máximo N filas por archivo" ya no se repite: vive
     * solo en el bloque "Antes de empezar".
     */
    public function test_every_rejection_reason_has_a_non_empty_fix_and_the_max_rows_note_is_not_duplicated(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);

        $response = $this->actingAs($coordination)->get('/admin/users/import/template');

        $tmpPath = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        file_put_contents($tmpPath, $response->streamedContent());

        $spreadsheet = IOFactory::load($tmpPath);
        $instructions = $spreadsheet->getSheetByName('Instrucciones');
        $this->assertNotNull($instructions);

        $headerRow = null;
        for ($row = 1; $row <= $instructions->getHighestRow(); $row++) {
            if ($instructions->getCell("A{$row}")->getValue() === 'Mensaje') {
                $headerRow = $row;

                break;
            }
        }

        $this->assertNotNull($headerRow, 'No se encontró el encabezado "Mensaje" de la tabla de errores.');
        $this->assertSame('Cómo corregirlo', $instructions->getCell("D{$headerRow}")->getValue());

        $checkedRows = 0;

        for ($row = $headerRow + 1; (string) $instructions->getCell("A{$row}")->getValue() !== ''; $row++) {
            $this->assertNotSame(
                '',
                trim((string) $instructions->getCell("D{$row}")->getValue()),
                "La celda D{$row} (\"Cómo corregirlo\") está vacía."
            );
            $checkedRows++;
        }

        $this->assertGreaterThan(0, $checkedRows);

        $maxRowsMentions = collect(range(1, $instructions->getHighestRow()))
            ->filter(fn ($row) => str_contains((string) $instructions->getCell("A{$row}")->getValue(), 'Máximo'))
            ->count();

        $this->assertSame(1, $maxRowsMentions);

        unlink($tmpPath);
    }
}
