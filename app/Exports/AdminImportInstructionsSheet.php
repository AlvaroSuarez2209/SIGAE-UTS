<?php

namespace App\Exports;

use App\Services\AdminImport\AdminImportService;
use App\Services\Import\InstructionsSheetBuilder;
use App\Services\Reports\ReportTheme;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Ver App\Exports\TeacherImportInstructionsSheet — mismo criterio y mismo
 * constructor compartido (App\Services\Import\InstructionsSheetBuilder).
 */
class AdminImportInstructionsSheet implements Export, FromArray, WithEvents, WithTitle
{
    private function build(): array
    {
        return InstructionsSheetBuilder::build(
            title: 'Instrucciones para la importación masiva de administradores y coordinadores',
            introLines: [
                'No cambies los nombres de las columnas de la hoja "Plantilla".',
                'Las personas creadas reciben un correo para establecer su propia contraseña — no se incluye ninguna contraseña en este archivo.',
            ],
            guides: AdminImportService::columnGuides(),
            rejectionReasons: AdminImportService::rejectionReasons(),
            exampleRow: array_combine(
                AdminImportService::REQUIRED_HEADERS,
                (new AdminImportTemplateDataSheet)->array()[0]
            ),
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

                $sheet->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 13]]);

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

                for ($row = $headerRow; $row <= $bodyEnd; $row++) {
                    $sheet->getRowDimension($row)->setRowHeight(60);
                }
            },
        ];
    }
}
