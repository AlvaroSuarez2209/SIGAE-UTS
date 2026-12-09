<?php

namespace App\Exports;

use App\Services\TeacherImport\TeacherImportService;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;

class TeacherImportInstructionsSheet implements Export, FromArray, WithTitle
{
    public function array(): array
    {
        return [
            ['Instrucciones para la importación masiva de docentes'],
            [''],
            ['No cambies los nombres de las columnas de la hoja "Plantilla".'],
            ['tipo_documento: uno de '.implode(', ', TeacherImportService::DOCUMENT_TYPES).'.'],
            ['numero_documento: sin puntos ni espacios.'],
            ['nombre_completo: nombre y apellidos completos del docente.'],
            ['correo_institucional: correo con el que el docente iniciará sesión.'],
            ['codigo_programa: debe coincidir con el nombre exacto de un programa académico ya registrado en Catálogos > Programas académicos.'],
            ['roles: Docente, Líder y/o Auditor, separados por coma si es más de uno (ej. "Docente, Líder"). No se permite ningún otro rol desde esta plantilla.'],
            ['estado: Activo o Inactivo.'],
            ['tipo_vinculacion (opcional): Planta, Tiempo completo 11M, Medio tiempo 11M, Tiempo completo 4M o Medio tiempo 4M (11M = de febrero a diciembre, 4M = 4 meses por semestre, según fechas). Puedes dejarla vacía — la persona queda "Sin definir" y se puede completar después desde Usuarios. En una actualización, dejarla vacía NUNCA borra el valor que esa persona ya tenía.'],
            ['fecha_inicio_vinculacion y fecha_fin_vinculacion (opcionales, formato AAAA-MM-DD): fechas de la vinculación. OBLIGATORIAS las dos cuando tipo_vinculacion es Tiempo completo 4M o Medio tiempo 4M (si falta alguna, la fila se rechaza); opcionales para los demás tipos. La fecha fin no puede ser anterior a la fecha inicio. Igual que tipo_vinculacion, dejarlas vacías en una actualización nunca borra un valor ya guardado.'],
            ['es_lider (opcional): Sí o No. "Sí" garantiza el rol Líder (aunque la columna roles no lo incluya) y crea su responsabilidad real (a diferencia de solo marcar el rol Líder en roles, que no deja ningún ámbito configurado): exige diligenciar también misional_o_proceso, periodo y fecha_desde — si falta alguna, la fila se rechaza. "No" o vacía nunca crea ningún liderazgo; si de todos modos diligenciaste misional_o_proceso, periodo o fecha_desde, esas columnas se ignoran y se avisa en el reporte, pero la fila no se rechaza. Reimportar la misma fila "Sí" no duplica el liderazgo.'],
            ['misional_o_proceso (obligatoria solo si es_lider es Sí): debe coincidir con el nombre exacto de un programa académico activo de Catálogos > Programas académicos — mismo catálogo que codigo_programa.'],
            ['periodo (obligatoria solo si es_lider es Sí): debe coincidir con el nombre exacto de un periodo académico en planeación o activo.'],
            ['fecha_desde (obligatoria solo si es_lider es Sí, formato AAAA-MM-DD): fecha desde la que el liderazgo queda vigente (sin fecha de fin — igual que crear un liderazgo sin fecha de fin desde Líderes).'],
            [''],
            ['Los docentes creados reciben un correo para establecer su propia contraseña — no se incluye ninguna contraseña en este archivo.'],
            [''],
            ['IMPORTANTE: la fila de ejemplo de la hoja "Plantilla" usa "'.TeacherImportTemplateDataSheet::EXAMPLE_PROGRAM_PLACEHOLDER.'" como marcador de posición en codigo_programa a propósito — ningún programa real se llama así. Reemplázalo por el nombre exacto de un programa de tu propio catálogo antes de agregar tus filas. Si subes la plantilla sin editar esa columna, esa fila será rechazada ("no existe en los programas académicos registrados") — es el comportamiento esperado, no un error del sistema.'],
            [''],
            ['Máximo '.TeacherImportService::MAX_ROWS.' filas por archivo.'],
        ];
    }

    public function title(): string
    {
        return 'Instrucciones';
    }
}
