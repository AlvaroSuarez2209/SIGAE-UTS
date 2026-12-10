<?php

namespace App\Services\Import;

/**
 * Qué tan obligatoria es una columna de una plantilla de importación, para
 * la columna "¿Obligatoria?" de la tabla de la hoja "Instrucciones" — ver
 * App\Services\Import\ColumnGuide. "Condicional" es una columna que no es
 * obligatoria por sí sola, pero se vuelve obligatoria según el valor de
 * otra columna de la misma fila (ver ColumnGuide::$whatToWrite de cada una
 * para la condición exacta).
 */
enum ColumnRequirement: string
{
    case Required = 'required';
    case Optional = 'optional';
    case Conditional = 'conditional';

    public function label(): string
    {
        return match ($this) {
            self::Required => 'Sí',
            self::Optional => 'No',
            self::Conditional => 'Condicional',
        };
    }
}
