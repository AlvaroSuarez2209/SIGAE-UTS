<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\Import;

/**
 * Clase mínima (sin WithHeadingRow a propósito): Excel::toCollection()
 * devuelve así cada fila cruda, 0-based por posición de columna, sin
 * asumir que los encabezados viven en ninguna fila fija — necesario desde
 * que la hoja "Plantilla" agregó una fila de avisos encima de los
 * encabezados (ver App\Services\Import\TemplateHeaderRowLocator, que es
 * quien de verdad encuentra la fila de encabezados). Toda la validación y
 * el procesamiento viven en App\Services\TeacherImport\TeacherImportService
 * y App\Services\AdminImport\AdminImportService, no aquí.
 * implements Import: interfaz marcador que Maatwebsite Excel v4 exige en
 * Excel::toCollection() (mismo patrón que `Export` en ReportExport).
 */
class RawSheetImport implements Import {}
