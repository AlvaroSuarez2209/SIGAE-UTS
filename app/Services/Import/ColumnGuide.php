<?php

namespace App\Services\Import;

/**
 * Guía de una columna de una plantilla de importación (Docente/Líder o
 * Administrador/Coordinación) — una sola fuente para los 2 lugares donde
 * esa guía aparece: la nota del encabezado y el mensaje de entrada de las
 * celdas con lista desplegable, ambos en
 * App\Exports\TeacherImportTemplateDataSheet/AdminImportTemplateDataSheet,
 * y la tabla de la hoja "Instrucciones"
 * (TeacherImportInstructionsSheet/AdminImportInstructionsSheet, vía
 * App\Services\Import\InstructionsSheetBuilder).
 */
final class ColumnGuide
{
    public function __construct(
        public readonly string $header,
        public readonly ColumnRequirement $requirement,
        /** Texto corto para el mensaje de entrada de las celdas con lista desplegable (roles, estado, tipo_vinculacion, es_lider). */
        public readonly string $notice,
        /** Detalle largo: qué escribir en la columna (incluye la condición exacta cuando $requirement es Conditional). */
        public readonly string $whatToWrite,
        public readonly string $example,
        public readonly string $commonError,
    ) {}
}
