<?php

namespace App\Exports;

use App\Services\Import\InstructionsSheetBuilder;
use App\Services\Reports\ReportTheme;
use App\Services\TeacherImport\TeacherImportService;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Mejora de usabilidad de la plantilla: antes era una lista de párrafos
 * largos, uno por columna — ahora es una tabla (ver
 * App\Services\Import\InstructionsSheetBuilder) más dos bloques de texto
 * con los mensajes reales de rechazo y un ejemplo de fila completa.
 */
class TeacherImportInstructionsSheet implements Export, FromArray, WithEvents, WithTitle
{
    private function build(): array
    {
        return InstructionsSheetBuilder::build(
            title: 'Instrucciones para la importación masiva de docentes',
            introLines: [
                'No cambies los nombres de las columnas de la hoja "Plantilla".',
                'Los docentes creados reciben un correo para establecer su propia contraseña — no se incluye ninguna contraseña en este archivo.',
            ],
            guides: TeacherImportService::columnGuides(),
            rejectionReasons: TeacherImportService::rejectionReasons(),
            exampleRow: array_combine(
                [...TeacherImportService::REQUIRED_HEADERS, ...TeacherImportService::OPTIONAL_HEADERS],
                (new TeacherImportTemplateDataSheet)->array()[0]
            ),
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

                $sheet->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 13]]);

                // Anchos fijos (no autosize): la tabla no debe depender de
                // cuánto texto tenga cada celda para decidir su ancho —
                // ver tarea 4 del encargo (usabilidad de las plantillas).
                $sheet->getColumnDimension('A')->setWidth(28);
                $sheet->getColumnDimension('B')->setWidth(14);
                $sheet->getColumnDimension('C')->setWidth(55);
                $sheet->getColumnDimension('D')->setWidth(22);
                $sheet->getColumnDimension('E')->setWidth(42);

                $headerRow = $built['tableHeaderRow'];
                [$bodyStart, $bodyEnd] = $built['tableBodyRows'];

                $sheet->getStyle("A{$headerRow}:E{$headerRow}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => ltrim(ReportTheme::BRAND_PRIMARY, '#')],
                    ],
                ]);

                $sheet->getStyle("A{$bodyStart}:E{$bodyEnd}")->applyFromArray([
                    'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
                ]);

                // Alto fijo y generoso para que ninguna celda envuelta
                // quede cortada visualmente (ver tarea 4) — no se calcula
                // a partir del texto real de cada fila, a propósito.
                for ($row = $headerRow; $row <= $bodyEnd; $row++) {
                    $sheet->getRowDimension($row)->setRowHeight(60);
                }
            },
        ];
    }
}
