<?php

namespace App\Services\Import;

/**
 * Hoja "Instrucciones" de las dos plantillas de importación (Docente y
 * Administrador): antes era una lista de párrafos largos, uno por columna
 * — ahora es una tabla (Columna | ¿Obligatoria? | Qué escribir | Ejemplo |
 * Error común, una fila por columna) más dos bloques de texto plano
 * ("Errores que rechazan la fila" y "Ejemplo de fila completa"). Esta
 * clase arma las filas de App\Exports\TeacherImportInstructionsSheet y
 * App\Exports\AdminImportInstructionsSheet (ambas FromArray) y les
 * devuelve también en qué fila de Excel quedó la tabla, para que puedan
 * aplicarle su propio formato (encabezado en negrita, ajuste de texto,
 * anchos fijos) sin tener que adivinar ni duplicar esos números.
 */
final class InstructionsSheetBuilder
{
    public const TABLE_HEADER = ['Columna', '¿Obligatoria?', 'Qué escribir', 'Ejemplo', 'Error común'];

    /**
     * @param  list<string>  $introLines
     * @param  list<ColumnGuide>  $guides
     * @param  list<string>  $rejectionReasons
     * @param  array<string, string>  $exampleRow  columna => valor, en el mismo orden que $guides
     * @return array{rows: list<list<string>>, tableHeaderRow: int, tableBodyRows: array{0: int, 1: int}}
     */
    public static function build(
        string $title,
        array $introLines,
        array $guides,
        array $rejectionReasons,
        array $exampleRow,
        int $maxRows,
        string $examplePlaceholder,
    ): array {
        $rows = [[$title], ['']];

        foreach ($introLines as $line) {
            $rows[] = [$line];
        }

        $rows[] = [''];
        $tableHeaderRow = count($rows) + 1;
        $rows[] = self::TABLE_HEADER;

        foreach ($guides as $guide) {
            $rows[] = [
                $guide->header,
                $guide->required ? 'Sí' : 'No',
                $guide->whatToWrite,
                $guide->example,
                $guide->commonError,
            ];
        }

        $tableBodyRows = [$tableHeaderRow + 1, $tableHeaderRow + count($guides)];

        $rows[] = [''];
        $rows[] = ['Errores que rechazan la fila'];

        foreach ($rejectionReasons as $reason) {
            $rows[] = ['• '.$reason];
        }

        $rows[] = [''];
        $rows[] = ['Ejemplo de fila completa'];

        foreach ($exampleRow as $header => $value) {
            $rows[] = [$header.': '.($value === '' ? '(vacío)' : $value)];
        }

        $rows[] = [''];
        $rows[] = ['IMPORTANTE: la fila de ejemplo de la hoja "Plantilla" usa "'.$examplePlaceholder.'" como marcador de posición en codigo_programa a propósito — ningún programa real se llama así. Reemplázalo por el nombre exacto de un programa de tu propio catálogo antes de agregar tus filas. Si subes la plantilla sin editar esa columna, esa fila será rechazada ("no existe en los programas académicos registrados") — es el comportamiento esperado, no un error del sistema.'];
        $rows[] = [''];
        $rows[] = ['Máximo '.$maxRows.' filas por archivo.'];

        return [
            'rows' => $rows,
            'tableHeaderRow' => $tableHeaderRow,
            'tableBodyRows' => $tableBodyRows,
        ];
    }
}
