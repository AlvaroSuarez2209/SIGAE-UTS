<?php

namespace App\Services\Import;

/**
 * Las 6 columnas idénticas entre la plantilla de Docente/Líder/Auditor
 * (TeacherImportService) y la de Administrador/Coordinación
 * (AdminImportService) — mismo nombre, mismo criterio de validación, mismo
 * texto de ayuda. "roles" queda fuera a propósito: aunque la columna se
 * llama igual en ambas, los roles permitidos (y por lo tanto su guía) son
 * distintos en cada plantilla.
 */
final class SharedColumnGuides
{
    /**
     * @return array<string, ColumnGuide> indexado por nombre de columna
     */
    public static function base(): array
    {
        $guides = [
            new ColumnGuide(
                header: 'tipo_documento',
                requirement: ColumnRequirement::Required,
                notice: 'Uno de CC, CE, TI o PA',
                whatToWrite: 'Tipo de documento: CC, CE, TI o PA.',
                example: 'CC',
                commonError: 'Escribir "cédula" en vez de la sigla CC.',
            ),
            new ColumnGuide(
                header: 'numero_documento',
                requirement: ColumnRequirement::Required,
                notice: 'Solo números, sin puntos ni espacios',
                whatToWrite: 'Número de documento, sin puntos ni espacios.',
                example: '1234567890',
                commonError: 'Incluir puntos (1.234.567) o espacios.',
            ),
            new ColumnGuide(
                header: 'nombre_completo',
                requirement: ColumnRequirement::Required,
                notice: 'Nombre y apellidos completos',
                whatToWrite: 'Nombre y apellidos completos de la persona.',
                example: 'Ana María Pérez Gómez',
                commonError: 'Dejar solo el nombre o solo el apellido.',
            ),
            new ColumnGuide(
                header: 'correo_institucional',
                requirement: ColumnRequirement::Required,
                notice: 'Correo con el que iniciará sesión',
                whatToWrite: 'Correo con el que la persona iniciará sesión.',
                example: 'ana.perez@uts.edu.co',
                commonError: 'Escribir un correo personal, no el institucional.',
            ),
            new ColumnGuide(
                header: 'codigo_programa',
                requirement: ColumnRequirement::Required,
                notice: 'Nombre exacto de un programa activo del catálogo',
                whatToWrite: 'Nombre exacto de un programa académico activo (Catálogos > Programas académicos).',
                example: 'Ingeniería de Sistemas',
                commonError: 'Escribir una sigla o un nombre que no coincide exacto.',
            ),
            new ColumnGuide(
                header: 'estado',
                requirement: ColumnRequirement::Required,
                notice: 'Activo o Inactivo',
                whatToWrite: 'Activo o Inactivo.',
                example: 'Activo',
                commonError: 'Escribir Sí/No en vez de Activo/Inactivo.',
            ),
        ];

        return collect($guides)->keyBy('header')->all();
    }
}
