<?php

namespace App\Exports;

use App\Enums\EmploymentType;
use App\Services\Reports\ReportTheme;
use App\Services\TeacherImport\TeacherImportService;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Hoja de datos de la plantilla de importación de docentes — encabezados +
 * una fila de ejemplo correctamente diligenciada. Formato (ver
 * registerEvents()): encabezado en negrita con el mismo azul de marca que
 * usan los informes exportables (App\Services\Reports\ReportTheme), ancho
 * de columna automático (ShouldAutoSize), encabezado congelado, y listas
 * desplegables en "roles" y "estado" para prevenir errores de tipeo antes
 * de subir el archivo.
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
class TeacherImportTemplateDataSheet implements Export, FromArray, ShouldAutoSize, WithEvents, WithHeadings, WithTitle
{
    public const EXAMPLE_PROGRAM_PLACEHOLDER = 'NOMBRE_DE_TU_PROGRAMA_AQUI';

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

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings()));

                $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => ltrim(ReportTheme::BRAND_PRIMARY, '#')],
                    ],
                ]);

                $sheet->freezePane('A2');

                $lastRow = TeacherImportService::MAX_ROWS + 1;

                $rolesValidation = $this->listValidation('Docente,Líder,Auditor');
                $estadoValidation = $this->listValidation('Activo,Inactivo');
                $employmentTypeOptions = implode(',', array_map(
                    fn (EmploymentType $c) => $c->label(),
                    EmploymentType::cases()
                ));
                $employmentTypeValidation = $this->listValidation($employmentTypeOptions);
                $isLeaderValidation = $this->listValidation('Sí,No');

                for ($row = 2; $row <= $lastRow; $row++) {
                    $sheet->getCell("F{$row}")->setDataValidation(clone $rolesValidation);
                    $sheet->getCell("G{$row}")->setDataValidation(clone $estadoValidation);
                    $sheet->getCell("H{$row}")->setDataValidation(clone $employmentTypeValidation);
                    $sheet->getCell("K{$row}")->setDataValidation(clone $isLeaderValidation);
                }
            },
        ];
    }

    private function listValidation(string $commaSeparatedOptions): DataValidation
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
        $validation->setPrompt('Elige una opción de la lista desplegable.');
        $validation->setFormula1('"'.$commaSeparatedOptions.'"');

        return $validation;
    }
}
