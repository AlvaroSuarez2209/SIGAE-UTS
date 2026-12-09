<?php

namespace App\Services\Import;

/**
 * Guía de una columna de una plantilla de importación (Docente/Líder o
 * Administrador/Coordinación) — una sola fuente para los 3 lugares donde
 * esa guía aparece: la fila de avisos y la nota del encabezado de
 * App\Exports\TeacherImportTemplateDataSheet/AdminImportTemplateDataSheet,
 * y la tabla de la hoja "Instrucciones"
 * (TeacherImportInstructionsSheet/AdminImportInstructionsSheet).
 */
final class ColumnGuide
{
    public function __construct(
        public readonly string $header,
        public readonly bool $required,
        /** Texto corto (máx. ~60 caracteres) para la fila de avisos sobre el encabezado. */
        public readonly string $notice,
        /** Detalle largo: qué escribir en la columna. */
        public readonly string $whatToWrite,
        public readonly string $example,
        public readonly string $commonError,
    ) {}
}
