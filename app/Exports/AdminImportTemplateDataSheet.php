<?php

namespace App\Exports;

use App\Services\AdminImport\AdminImportService;
use App\Services\Reports\ReportTheme;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Hoja de datos de la plantilla de importación de administradores/
 * coordinadores (ver App\Exports\TeacherImportTemplateDataSheet, mismo
 * patrón de formato, fila de avisos y mismas columnas de documento/
 * programa — revisión de la directora, puntos 3 y 6: las columnas de cada
 * plantilla deben coincidir con los campos de su formulario de creación, y
 * UserForm pide tipo de documento, documento y programa de adscripción a
 * cualquier rol, no solo a Docente/Líder). Solo tipo_vinculacion queda
 * fuera de esta plantilla — ese campo sí es exclusivo de Docente/Líder,
 * que el Administrador no crea.
 */
class AdminImportTemplateDataSheet implements Export, FromArray, ShouldAutoSize, WithCustomStartCell, WithEvents, WithHeadings, WithTitle
{
    public const EXAMPLE_PROGRAM_PLACEHOLDER = 'NOMBRE_DE_TU_PROGRAMA_AQUI';

    public function headings(): array
    {
        return AdminImportService::REQUIRED_HEADERS;
    }

    public function array(): array
    {
        return [
            ['CC', '1234567890', 'Ana María Pérez Gómez', 'ana.perez@uts.edu.co', self::EXAMPLE_PROGRAM_PLACEHOLDER, 'Coordinación', 'Activo'],
        ];
    }

    public function title(): string
    {
        return 'Plantilla';
    }

    /**
     * Deja la fila 1 libre para los avisos (ver registerEvents()):
     * encabezados en la fila 2, fila de ejemplo en la fila 3 — mismo
     * criterio que TeacherImportTemplateDataSheet.
     */
    public function startCell(): string
    {
        return 'A2';
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings()));
                $guides = AdminImportService::columnGuides();

                foreach ($guides as $i => $guide) {
                    $column = Coordinate::stringFromColumnIndex($i + 1);
                    $sheet->setCellValue("{$column}1", $i === 0 ? TeacherImportTemplateDataSheet::FIRST_CELL_NOTICE : $guide->notice);

                    $comment = $sheet->getComment("{$column}2");
                    $comment->getText()->createTextRun("{$guide->whatToWrite} Ejemplo: {$guide->example}. Error común: {$guide->commonError}");
                    $comment->setWidth('260px');
                    $comment->setHeight('130px');
                }

                $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
                    'font' => ['color' => ['rgb' => 'B3261E']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FBECEB']],
                    'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(45);

                $sheet->getStyle("A2:{$lastColumn}2")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => ltrim(ReportTheme::BRAND_PRIMARY, '#')],
                    ],
                ]);

                $sheet->freezePane('A3');

                $lastRow = AdminImportService::MAX_ROWS + 2;

                $noticeFor = fn (string $header) => collect($guides)->firstWhere('header', $header)->notice;

                $rolesValidation = $this->listValidation('Administrador,Coordinación', $noticeFor('roles'));
                $estadoValidation = $this->listValidation('Activo,Inactivo', $noticeFor('estado'));

                for ($row = 3; $row <= $lastRow; $row++) {
                    $sheet->getCell("F{$row}")->setDataValidation(clone $rolesValidation);
                    $sheet->getCell("G{$row}")->setDataValidation(clone $estadoValidation);
                }
            },
        ];
    }

    private function listValidation(string $commaSeparatedOptions, string $prompt): DataValidation
    {
        $validation = new DataValidation;
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setErrorStyle(DataValidation::STYLE_STOP);
        $validation->setAllowBlank(true);
        $validation->setShowInputMessage(true);
        $validation->setShowErrorMessage(true);
        $validation->setShowDropDown(true);
        $validation->setErrorTitle('Valor no válido');
        $validation->setError('Selecciona un valor de la lista.');
        $validation->setPromptTitle('Selecciona un valor');
        $validation->setPrompt($prompt);
        $validation->setFormula1('"'.$commaSeparatedOptions.'"');

        return $validation;
    }
}
