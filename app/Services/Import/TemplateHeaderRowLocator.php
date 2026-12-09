<?php

namespace App\Services\Import;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Mejora de usabilidad de las plantillas de importación: la hoja
 * "Plantilla" ahora tiene una fila de avisos ENCIMA de los encabezados
 * (ver App\Exports\TeacherImportTemplateDataSheet/AdminImportTemplateDataSheet),
 * así que los importadores ya no pueden asumir que los encabezados viven
 * en la fila 1 del archivo subido. Esta clase busca, entre las filas
 * crudas que devuelve Excel::toCollection() SIN WithHeadingRow (cada fila
 * es un array/Collection 0-based por posición de columna, sin encabezados
 * aplicados), la primera que contenga TODAS las columnas obligatorias
 * esperadas — comparadas con el mismo criterio de normalización
 * (Str::slug) que usa internamente Maatwebsite\Excel\Imports\HeadingRowFormatter
 * para WithHeadingRow, así que un archivo antiguo (encabezados en la fila
 * 1, sin fila de avisos) sigue funcionando exactamente igual que antes.
 */
class TemplateHeaderRowLocator
{
    /**
     * @param  Collection<int, Collection<int, mixed>>  $rawRows
     * @param  list<string>  $requiredHeaders
     * @return array{rowIndex: int|null, headings: array<int, string>} rowIndex es el índice 0-based de $rawRows donde se encontraron TODOS los $requiredHeaders (null si ninguna fila los tiene todos); headings siempre trae la mejor coincidencia encontrada, para poder armar un mensaje de "faltan estas columnas" incluso cuando no hubo una fila completa
     */
    public static function locate(Collection $rawRows, array $requiredHeaders): array
    {
        $best = ['rowIndex' => null, 'headings' => []];
        $bestMatchCount = -1;

        foreach ($rawRows as $index => $row) {
            $headings = collect($row)
                ->map(fn ($value) => Str::slug((string) $value, '_'))
                ->all();

            $matchCount = count(array_intersect($requiredHeaders, $headings));

            if ($matchCount > $bestMatchCount) {
                $bestMatchCount = $matchCount;
                $best = ['rowIndex' => null, 'headings' => $headings];
            }

            if (array_diff($requiredHeaders, $headings) === []) {
                return ['rowIndex' => $index, 'headings' => $headings];
            }
        }

        return $best;
    }

    /**
     * Filas de datos (después del encabezado), ya asociadas a sus nombres
     * de columna — mismo formato que entregaba Excel::toCollection() con
     * WithHeadingRow antes de este cambio, para no tocar
     * TeacherImportService::validateRows()/AdminImportService::validateRows().
     *
     * @param  Collection<int, Collection<int, mixed>>  $rawRows
     * @param  array<int, string>  $headings posición de columna (0-based) => nombre de columna, tal como lo devolvió locate()
     * @return Collection<int, Collection<string, mixed>>
     */
    public static function dataRows(Collection $rawRows, int $headerRowIndex, array $headings): Collection
    {
        return $rawRows->slice($headerRowIndex + 1)->values()->map(function ($row) use ($headings) {
            $assoc = [];

            foreach ($headings as $columnIndex => $name) {
                if ($name === '') {
                    continue;
                }

                $assoc[$name] = $row[$columnIndex] ?? null;
            }

            return collect($assoc);
        });
    }
}
