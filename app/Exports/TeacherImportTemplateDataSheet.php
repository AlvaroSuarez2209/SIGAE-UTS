<?php

namespace App\Exports;

use App\Enums\EmploymentType;
use App\Services\Import\ColumnGuide;
use App\Services\Reports\ReportTheme;
use App\Services\TeacherImport\TeacherImportService;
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
 * Hoja de datos de la plantilla de importación de docentes — fila de
 * avisos + encabezados + una fila de ejemplo correctamente diligenciada.
 * Formato (ver registerEvents()): fila 1 de avisos cortos en rojo sobre
 * fondo suave (uno por columna, ver App\Services\Import\ColumnGuide),
 * encabezado en la fila 2 en negrita con el mismo azul de marca que usan
 * los informes exportables (App\Services\Reports\ReportTheme), ancho de
 * columna automático (ShouldAutoSize), encabezado y avisos congelados, y
 * listas desplegables en "roles" y "estado" para prevenir errores de
 * tipeo antes de subir el archivo. La fila de avisos vive en la fila 1 a
 * propósito (WithCustomStartCell mueve encabezados y datos una fila hacia
 * abajo) — ver App\Services\Import\TemplateHeaderRowLocator, que es quien
 * permite que los importadores sigan funcionando sin asumir que los
 * encabezados están en la fila 1.
 *
 * Límite real de Excel documentado aquí, no escondido: la lista desplegable
 * de "roles" solo ofrece Docente, Líder o Auditor por separado — el formato
 * de lista de validación de datos de Excel usa la coma como separador entre
 * opciones, así que no puede ofrecer "Docente, Líder" como una opción más
 * de la misma lista sin ambigüedad. Quien necesite más de un rol debe
 * escribirlo a mano (ej. "Docente, Líder") — sigue siendo válido para
 * TeacherImportService, que no depende de cómo se llenó la celda.
 *
 * Reporte de la directora, punto 3 de la revisión de perfil Administrador:
 * el ejemplo usaba "Ingeniería de Sistemas" como codigo_programa — un
 * nombre real de programa que puede no existir en el catálogo de un
 * despliegue dado (no lo tenía el de la directora), así que subir la
 * plantilla sin editarla rechazaba la fila con un error confuso ("no
 * existe"), dando la impresión de que la importación no funcionaba.
 * EXAMPLE_PROGRAM_PLACEHOLDER es a propósito un valor que NUNCA existirá
 * en ningún catálogo real (ver TeacherImportInstructionsSheet, que explica
 * qué hacer con él) — la plantilla nunca se acopla al catálogo de un
 * despliegue concreto, y la fila de ejemplo se rechaza siempre de la misma
 * forma clara, en vez de depender de qué programas existan hoy.
 */
class TeacherImportTemplateDataSheet implements Export, FromArray, ShouldAutoSize, WithCustomStartCell, WithEvents, WithHeadings, WithTitle
{
    public const EXAMPLE_PROGRAM_PLACEHOLDER = 'NOMBRE_DE_TU_PROGRAMA_AQUI';

    public const FIRST_CELL_NOTICE = 'Lee la hoja Instrucciones. Borra las filas de ejemplo antes de importar.';

    public function headings(): array
    {
        return [...TeacherImportService::REQUIRED_HEADERS, ...TeacherImportService::OPTIONAL_HEADERS];
    }

    public function array(): array
    {
        return [
            // Las 7 columnas opcionales quedan vacías a propósito en el
            // ejemplo: una fila sin ninguna de ellas sigue siendo válida
            // (ver TeacherImportService::OPTIONAL_HEADERS).
            ['CC', '1234567890', 'Ana María Pérez Gómez', 'ana.perez@uts.edu.co', self::EXAMPLE_PROGRAM_PLACEHOLDER, 'Docente', 'Activo', '', '', '', '', '', '', ''],
        ];
    }

    public function title(): string
    {
        return 'Plantilla';
    }

    /**
     * Deja la fila 1 libre para los avisos (ver registerEvents()):
     * encabezados en la fila 2, fila de ejemplo en la fila 3.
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
                $guides = TeacherImportService::columnGuides();

                foreach ($guides as $i => $guide) {
                    $column = Coordinate::stringFromColumnIndex($i + 1);
                    $sheet->setCellValue("{$column}1", $i === 0 ? self::FIRST_CELL_NOTICE : $guide->notice);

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

                $lastRow = TeacherImportService::MAX_ROWS + 2;

                $noticeFor = fn (string $header) => collect($guides)->firstWhere('header', $header)->notice;

                $rolesValidation = $this->listValidation('Docente,Líder,Auditor', $noticeFor('roles'));
                $estadoValidation = $this->listValidation('Activo,Inactivo', $noticeFor('estado'));
                $employmentTypeOptions = implode(',', array_map(
                    fn (EmploymentType $c) => $c->label(),
                    EmploymentType::cases()
                ));
                $employmentTypeValidation = $this->listValidation($employmentTypeOptions, $noticeFor(TeacherImportService::EMPLOYMENT_TYPE_HEADER));
                $isLeaderValidation = $this->listValidation('Sí,No', $noticeFor(TeacherImportService::IS_LEADER_HEADER));

                for ($row = 3; $row <= $lastRow; $row++) {
                    $sheet->getCell("F{$row}")->setDataValidation(clone $rolesValidation);
                    $sheet->getCell("G{$row}")->setDataValidation(clone $estadoValidation);
                    $sheet->getCell("H{$row}")->setDataValidation(clone $employmentTypeValidation);
                    $sheet->getCell("K{$row}")->setDataValidation(clone $isLeaderValidation);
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
