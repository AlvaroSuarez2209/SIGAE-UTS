<?php

namespace App\Services\Import;

use App\Services\Reports\ReportTheme;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Hoja "Instrucciones" de las dos plantillas de importación (Docente y
 * Administrador) — diseño completo con el mismo azul institucional que el
 * resto de la hoja "Plantilla" (App\Services\Reports\ReportTheme): título
 * en banner, subtítulo, bloque "Antes de empezar" con viñetas cortas,
 * tabla de columnas (Columna | ¿Obligatoria? | Qué escribir | Ejemplo |
 * Error común), tabla de "Errores que rechazan la fila" (Mensaje | Cómo
 * corregirlo) y "Ejemplo de fila completa" como tabla horizontal (una
 * columna por campo, una fila por escenario). Esta clase arma las filas de
 * App\Exports\TeacherImportInstructionsSheet y
 * App\Exports\AdminImportInstructionsSheet (ambas FromArray) y les
 * devuelve en qué fila de Excel quedó cada bloque, para que puedan
 * aplicarle su propio formato (banners, encabezados en negrita, ajuste de
 * texto, anchos fijos) sin tener que adivinar ni duplicar esos números.
 */
final class InstructionsSheetBuilder
{
    public const COLUMN_TABLE_HEADER = ['Columna', '¿Obligatoria?', 'Qué escribir', 'Ejemplo', 'Error común'];

    // Las celdas B y C quedan vacías a propósito: el valor real de "Cómo
    // corregirlo" va en D, porque se combina con E (D:E) en applyStyles() —
    // escribirlo en B (como si la fila tuviera solo 2 columnas) lo deja
    // dentro de la combinación A:C, donde PhpSpreadsheet solo muestra el
    // valor de la celda superior izquierda (A) y el de D:E queda vacío.
    public const ERRORS_TABLE_HEADER = ['Mensaje', '', '', 'Cómo corregirlo'];

    /**
     * @param  list<string>  $beforeYouStartBullets
     * @param  list<ColumnGuide>  $guides
     * @param  list<array{message: string, fix: string}>  $rejectionReasons
     * @param  list<string>  $fieldHeaders  columnas de la fila horizontal de ejemplo, en el mismo orden que $guides
     * @param  list<array{label: string, values: array<string, string>}>  $exampleScenarios
     * @return array{
     *     rows: list<list<string>>,
     *     titleRow: int,
     *     subtitleRow: int,
     *     beforeYouStart: array{titleRow: int, bodyRows: array{0: int, 1: int}},
     *     columnTable: array{headerRow: int, bodyRows: array{0: int, 1: int}},
     *     errorsTable: array{headerRow: int, bodyRows: array{0: int, 1: int}},
     *     exampleTable: array{headerRow: int, bodyRows: array{0: int, 1: int}, columnCount: int},
     *     importantBox: array{row: int},
     * }
     */
    public static function build(
        string $title,
        string $subtitle,
        array $beforeYouStartBullets,
        array $guides,
        array $rejectionReasons,
        array $fieldHeaders,
        array $exampleScenarios,
        string $examplePlaceholder,
    ): array {
        $rows = [];

        $titleRow = 1;
        $rows[] = [$title];

        $subtitleRow = 2;
        $rows[] = [$subtitle];

        $rows[] = [''];

        $beforeYouStartTitleRow = count($rows) + 1;
        $rows[] = ['Antes de empezar'];

        $beforeYouStartBodyStart = count($rows) + 1;
        foreach ($beforeYouStartBullets as $bullet) {
            $rows[] = ['• '.$bullet];
        }
        $beforeYouStartBodyEnd = count($rows);

        $rows[] = [''];

        $columnTableHeaderRow = count($rows) + 1;
        $rows[] = self::COLUMN_TABLE_HEADER;

        $columnTableBodyStart = count($rows) + 1;
        foreach ($guides as $guide) {
            $rows[] = [
                $guide->header,
                $guide->requirement->label(),
                $guide->whatToWrite,
                $guide->example,
                $guide->commonError,
            ];
        }
        $columnTableBodyEnd = count($rows);

        $rows[] = [''];
        $rows[] = ['Errores que rechazan la fila'];

        $errorsTableHeaderRow = count($rows) + 1;
        $rows[] = self::ERRORS_TABLE_HEADER;

        $errorsTableBodyStart = count($rows) + 1;
        foreach ($rejectionReasons as $reason) {
            $rows[] = [$reason['message'], '', '', $reason['fix']];
        }
        $errorsTableBodyEnd = count($rows);

        $rows[] = [''];
        $rows[] = ['Ejemplo de fila completa'];

        $exampleTableHeaderRow = count($rows) + 1;
        $rows[] = ['Escenario', ...$fieldHeaders];

        $exampleTableBodyStart = count($rows) + 1;
        foreach ($exampleScenarios as $scenario) {
            $rows[] = [
                $scenario['label'],
                ...array_map(
                    fn (string $header) => $scenario['values'][$header] === '' ? '(vacío)' : $scenario['values'][$header],
                    $fieldHeaders
                ),
            ];
        }
        $exampleTableBodyEnd = count($rows);

        $rows[] = [''];

        $importantBoxRow = count($rows) + 1;
        $rows[] = ['IMPORTANTE: reemplaza "'.$examplePlaceholder.'" en codigo_programa por el nombre exacto de un programa de tu propio catálogo antes de agregar tus filas. Es un marcador de posición a propósito — ningún programa real se llama así. Si subes la plantilla sin editar esa columna, la fila de ejemplo será rechazada ("no existe en los programas académicos registrados"): es el comportamiento esperado, no un error del sistema.'];

        return [
            'rows' => $rows,
            'titleRow' => $titleRow,
            'subtitleRow' => $subtitleRow,
            'beforeYouStart' => [
                'titleRow' => $beforeYouStartTitleRow,
                'bodyRows' => [$beforeYouStartBodyStart, $beforeYouStartBodyEnd],
            ],
            'columnTable' => [
                'headerRow' => $columnTableHeaderRow,
                'bodyRows' => [$columnTableBodyStart, $columnTableBodyEnd],
            ],
            'errorsTable' => [
                'headerRow' => $errorsTableHeaderRow,
                'bodyRows' => [$errorsTableBodyStart, $errorsTableBodyEnd],
            ],
            'exampleTable' => [
                'headerRow' => $exampleTableHeaderRow,
                'bodyRows' => [$exampleTableBodyStart, $exampleTableBodyEnd],
                'columnCount' => count($fieldHeaders) + 1,
            ],
            'importantBox' => ['row' => $importantBoxRow],
        ];
    }

    /**
     * Formato compartido entre TeacherImportInstructionsSheet y
     * AdminImportInstructionsSheet, para no duplicar esta lógica entre
     * ambas — $totalColumns es el ancho máximo real de la hoja (1 +
     * cantidad de campos de la tabla de ejemplo horizontal, que siempre es
     * mayor o igual a las 5 columnas de la tabla de columnas).
     *
     * @param  array<string, mixed>  $built  resultado de self::build()
     */
    public static function applyStyles(Worksheet $sheet, array $built, int $totalColumns): void
    {
        $lastColumn = Coordinate::stringFromColumnIndex($totalColumns);

        $sheet->getStyle("A{$built['titleRow']}:{$lastColumn}{$built['titleRow']}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => self::solidFill(ReportTheme::BRAND_PRIMARY_DARK),
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->mergeCells("A{$built['titleRow']}:{$lastColumn}{$built['titleRow']}");
        $sheet->getRowDimension($built['titleRow'])->setRowHeight(30);

        $sheet->getStyle("A{$built['subtitleRow']}:{$lastColumn}{$built['subtitleRow']}")->applyFromArray([
            'font' => ['italic' => true, 'color' => ['rgb' => self::rgb(ReportTheme::TEXT_SECONDARY)]],
        ]);
        $sheet->mergeCells("A{$built['subtitleRow']}:{$lastColumn}{$built['subtitleRow']}");
        $sheet->getRowDimension($built['subtitleRow'])->setRowHeight(20);

        $beforeYouStart = $built['beforeYouStart'];
        $sheet->getStyle("A{$beforeYouStart['titleRow']}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => self::rgb(ReportTheme::BRAND_PRIMARY_DARK)]],
        ]);

        [$beforeYouStartStart, $beforeYouStartEnd] = $beforeYouStart['bodyRows'];
        for ($row = $beforeYouStartStart; $row <= $beforeYouStartEnd; $row++) {
            $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray([
                'fill' => self::solidFill(ReportTheme::SURFACE_MUTED),
                'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
            ]);
            $sheet->mergeCells("A{$row}:{$lastColumn}{$row}");
            $sheet->getRowDimension($row)->setRowHeight(22);
        }

        self::styleTable(
            $sheet,
            headerRow: $built['columnTable']['headerRow'],
            bodyRows: $built['columnTable']['bodyRows'],
            lastColumn: 'E',
            rowHeight: 65,
        );

        $errorsTable = $built['errorsTable'];
        $sheet->getStyle("A{$errorsTable['headerRow']}:E{$errorsTable['headerRow']}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => self::solidFill(ReportTheme::BRAND_PRIMARY),
        ]);
        $sheet->mergeCells("A{$errorsTable['headerRow']}:C{$errorsTable['headerRow']}");
        $sheet->mergeCells("D{$errorsTable['headerRow']}:E{$errorsTable['headerRow']}");

        [$errorsBodyStart, $errorsBodyEnd] = $errorsTable['bodyRows'];
        for ($row = $errorsBodyStart; $row <= $errorsBodyEnd; $row++) {
            $sheet->mergeCells("A{$row}:C{$row}");
            $sheet->mergeCells("D{$row}:E{$row}");
            self::styleTableRow($sheet, $row, 'E', $row - $errorsBodyStart, rowHeight: 50);
        }

        self::styleTable(
            $sheet,
            headerRow: $built['exampleTable']['headerRow'],
            bodyRows: $built['exampleTable']['bodyRows'],
            lastColumn: $lastColumn,
            rowHeight: 50,
        );

        $importantBoxRow = $built['importantBox']['row'];
        $sheet->getStyle("A{$importantBoxRow}:{$lastColumn}{$importantBoxRow}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => self::solidFill('FFF4CE'),
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::rgb(ReportTheme::BORDER_SUBTLE)]]],
        ]);
        $sheet->mergeCells("A{$importantBoxRow}:{$lastColumn}{$importantBoxRow}");
        $sheet->getRowDimension($importantBoxRow)->setRowHeight(75);
    }

    /**
     * @param  array{0: int, 1: int}  $bodyRows
     */
    private static function styleTable(Worksheet $sheet, int $headerRow, array $bodyRows, string $lastColumn, int $rowHeight): void
    {
        $sheet->getStyle("A{$headerRow}:{$lastColumn}{$headerRow}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => self::solidFill(ReportTheme::BRAND_PRIMARY),
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::rgb(ReportTheme::BORDER_SUBTLE)]]],
        ]);

        [$bodyStart, $bodyEnd] = $bodyRows;

        for ($row = $bodyStart; $row <= $bodyEnd; $row++) {
            self::styleTableRow($sheet, $row, $lastColumn, $row - $bodyStart, $rowHeight);
        }
    }

    private static function styleTableRow(Worksheet $sheet, int $row, string $lastColumn, int $rowOffset, int $rowHeight): void
    {
        $style = [
            'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::rgb(ReportTheme::BORDER_SUBTLE)]]],
        ];

        if ($rowOffset % 2 === 1) {
            $style['fill'] = self::solidFill(ReportTheme::SURFACE_MUTED);
        }

        $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray($style);
        $sheet->getRowDimension($row)->setRowHeight($rowHeight);
    }

    private static function solidFill(string $hex): array
    {
        return ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::rgb($hex)]];
    }

    private static function rgb(string $hex): string
    {
        return ltrim($hex, '#');
    }
}
