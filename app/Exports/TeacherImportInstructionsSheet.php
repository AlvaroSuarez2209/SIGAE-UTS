<?php

namespace App\Exports;

use App\Services\Import\InstructionsSheetBuilder;
use App\Services\TeacherImport\TeacherImportService;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Mejora de usabilidad de la plantilla: diseño visual completo (ver
 * App\Services\Import\InstructionsSheetBuilder) con el mismo azul
 * institucional que la hoja "Plantilla" — título en banner, bloque "Antes
 * de empezar", tabla de columnas, tabla de errores que rechazan la fila, y
 * un ejemplo de fila completa para 3 escenarios distintos.
 */
class TeacherImportInstructionsSheet implements Export, FromArray, WithEvents, WithTitle
{
    private const FIELD_HEADERS = [...TeacherImportService::REQUIRED_HEADERS, ...TeacherImportService::OPTIONAL_HEADERS];

    // Las 4 primeras columnas (tipo_documento..correo_institucional) no
    // llevan ancho propio: comparten las columnas B-E con la tabla de
    // columnas (¿Obligatoria?/Qué escribir/Ejemplo/Error común), que
    // necesita ese espacio para su texto largo — ver
    // InstructionsSheetBuilder::applyStyles().
    private const FIELD_WIDTHS = [
        'codigo_programa' => 30,
        'roles' => 22,
        'estado' => 16,
        'tipo_vinculacion' => 24,
        'fecha_inicio_vinculacion' => 22,
        'fecha_fin_vinculacion' => 22,
        'es_lider' => 16,
        'misional_o_proceso' => 26,
        'periodo' => 16,
        'fecha_desde' => 20,
    ];

    private function build(): array
    {
        return InstructionsSheetBuilder::build(
            title: 'Instrucciones para la importación masiva de docentes',
            subtitle: 'Guía completa de la plantilla de Docente, Líder y Auditor — léela antes de diligenciar la hoja "Plantilla".',
            beforeYouStartBullets: [
                'No cambies los nombres de las columnas de la hoja "Plantilla".',
                'Borra las filas de ejemplo antes de importar tus propias filas.',
                'Máximo '.TeacherImportService::MAX_ROWS.' filas por archivo.',
                'Los docentes creados reciben un correo para establecer su propia contraseña — no se incluye ninguna contraseña en este archivo.',
            ],
            guides: TeacherImportService::columnGuides(),
            rejectionReasons: TeacherImportService::rejectionReasons(),
            fieldHeaders: self::FIELD_HEADERS,
            exampleScenarios: TeacherImportService::exampleScenarios(),
            maxRows: TeacherImportService::MAX_ROWS,
            examplePlaceholder: TeacherImportTemplateDataSheet::EXAMPLE_PROGRAM_PLACEHOLDER,
        );
    }

    public function array(): array
    {
        return $this->build()['rows'];
    }

    public function title(): string
    {
        return 'Instrucciones';
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $built = $this->build();

                $sheet->getColumnDimension('A')->setWidth(30);
                $sheet->getColumnDimension('B')->setWidth(16);
                $sheet->getColumnDimension('C')->setWidth(55);
                $sheet->getColumnDimension('D')->setWidth(22);
                $sheet->getColumnDimension('E')->setWidth(45);

                foreach (self::FIELD_HEADERS as $i => $header) {
                    if (! isset(self::FIELD_WIDTHS[$header])) {
                        continue;
                    }

                    $column = Coordinate::stringFromColumnIndex($i + 2);
                    $sheet->getColumnDimension($column)->setWidth(self::FIELD_WIDTHS[$header]);
                }

                InstructionsSheetBuilder::applyStyles($sheet, $built, $built['exampleTable']['columnCount']);
            },
        ];
    }
}
