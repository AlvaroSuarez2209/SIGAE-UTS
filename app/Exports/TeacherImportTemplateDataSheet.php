<?php

namespace App\Exports;

use App\Enums\EmploymentType;
use App\Services\Reports\ReportTheme;
use App\Services\TeacherImport\TeacherImportService;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Hoja de datos de la plantilla de importación de docentes — encabezados
 * en la fila 1 (congelada) y una fila de ejemplo correctamente
 * diligenciada. Formato (ver registerEvents()): encabezado en negrita con
 * el mismo azul de marca que usan los informes exportables
 * (App\Services\Reports\ReportTheme), anchos de columna fijos (no
 * ShouldAutoSize: ver App\Services\Import\ColumnGuide), un comentario por
 * encabezado con el detalle de qué escribir, y listas desplegables en
 * "roles", "estado", tipo_vinculacion y es_lider para prevenir errores de
 * tipeo antes de subir el archivo.
 *
 * Los encabezados viven en la fila 1 — App\Services\Import\
 * TemplateHeaderRowLocator sigue permitiendo que los importadores lean
 * archivos con los encabezados en cualquier otra fila (compatibilidad con
 * plantillas antiguas), pero la plantilla que se descarga hoy ya no
 * necesita esa fila adicional.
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
class TeacherImportTemplateDataSheet implements Export, FromArray, WithEvents, WithHeadings, WithTitle
{
    public const EXAMPLE_PROGRAM_PLACEHOLDER = 'NOMBRE_DE_TU_PROGRAMA_AQUI';

    private const COLUMN_WIDTHS = [
        'tipo_documento' => 16,
        'numero_documento' => 20,
        'nombre_completo' => 28,
        'correo_institucional' => 30,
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
                $headings = $this->headings();
                $lastColumn = Coordinate::stringFromColumnIndex(count($headings));
                $guides = TeacherImportService::columnGuides();

                foreach ($guides as $i => $guide) {
                    $column = Coordinate::stringFromColumnIndex($i + 1);
                    $sheet->getColumnDimension($column)->setWidth(self::COLUMN_WIDTHS[$guide->header]);

                    $comment = $sheet->getComment("{$column}1");
                    $comment->getText()->createTextRun("{$guide->whatToWrite} Ejemplo: {$guide->example}. Error común: {$guide->commonError}");
                    $comment->setWidth('260px');
                    $comment->setHeight('130px');
                }

                $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => ltrim(ReportTheme::BRAND_PRIMARY, '#')],
                    ],
                ]);

                $sheet->freezePane('A2');

                $lastRow = TeacherImportService::MAX_ROWS + 1;

                $noticeFor = fn (string $header) => collect($guides)->firstWhere('header', $header)->notice;

                $rolesValidation = $this->listValidation('Docente,Líder,Auditor', $noticeFor('roles'));
                $estadoValidation = $this->listValidation('Activo,Inactivo', $noticeFor('estado'));
                $employmentTypeOptions = implode(',', array_map(
                    fn (EmploymentType $c) => $c->label(),
                    EmploymentType::cases()
                ));
                $employmentTypeValidation = $this->listValidation($employmentTypeOptions, $noticeFor(TeacherImportService::EMPLOYMENT_TYPE_HEADER));
                $isLeaderValidation = $this->listValidation('Sí,No', $noticeFor(TeacherImportService::IS_LEADER_HEADER));

                for ($row = 2; $row <= $lastRow; $row++) {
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
