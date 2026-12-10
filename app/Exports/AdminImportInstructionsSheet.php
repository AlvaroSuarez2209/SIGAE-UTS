<?php

namespace App\Exports;

use App\Services\AdminImport\AdminImportService;
use App\Services\Import\InstructionsSheetBuilder;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Ver App\Exports\TeacherImportInstructionsSheet — mismo criterio y mismo
 * constructor/formato compartido (App\Services\Import\
 * InstructionsSheetBuilder), sin las columnas de vinculación ni
 * liderazgo.
 */
class AdminImportInstructionsSheet implements Export, FromArray, WithEvents, WithTitle
{
    private const FIELD_HEADERS = AdminImportService::REQUIRED_HEADERS;

    // Ver TeacherImportInstructionsSheet::FIELD_WIDTHS — las 4 primeras
    // columnas comparten ancho con la tabla de columnas.
    private const FIELD_WIDTHS = [
        'codigo_programa' => 30,
        'roles' => 22,
        'estado' => 16,
    ];

    private function build(): array
    {
        return InstructionsSheetBuilder::build(
            title: 'Instrucciones para la importación masiva de usuarios administrativos',
            subtitle: 'Guía completa de la plantilla de Administrador y Coordinación — léela antes de diligenciar la hoja "Plantilla".',
            beforeYouStartBullets: [
                'No cambies los nombres de las columnas de la hoja "Plantilla".',
                'Borra la fila de ejemplo antes de importar tus propias filas.',
                'Máximo '.AdminImportService::MAX_ROWS.' filas por archivo.',
                'Las personas creadas reciben un correo para establecer su propia contraseña — no se incluye ninguna contraseña en este archivo.',
            ],
            guides: AdminImportService::columnGuides(),
            rejectionReasons: AdminImportService::rejectionReasons(),
            fieldHeaders: self::FIELD_HEADERS,
            exampleScenarios: AdminImportService::exampleScenarios(),
            maxRows: AdminImportService::MAX_ROWS,
            examplePlaceholder: AdminImportTemplateDataSheet::EXAMPLE_PROGRAM_PLACEHOLDER,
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
