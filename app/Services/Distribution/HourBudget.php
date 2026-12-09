<?php

namespace App\Services\Distribution;

use InvalidArgumentException;

/**
 * Segunda revisión de la directora, punto 5: las horas de cada actividad
 * se cargan en "horas académicas" (45 min), pero el tope semanal por
 * tipo de vinculación vive en horas de 60 min (EmploymentTypeHourLimit) —
 * todo se compara en MINUTOS, nunca en floats, para que el tope exacto
 * (p. ej. 53 horas académicas + 15 min = 2.400 min = 40 horas de 60 min)
 * se acepte sin error de redondeo de punto flotante.
 *
 * Servicio puro: sin acceso a base de datos ni al contenedor, solo
 * aritmética entera — toda la lógica de "a qué tipo de vinculación
 * corresponde este tope" vive en AssignmentForm, que es quien sí conoce
 * el modelo EmploymentTypeHourLimit.
 */
class HourBudget
{
    public const ACADEMIC_HOUR_MINUTES = 45;

    public const CLOCK_HOUR_MINUTES = 60;

    /**
     * Semanas de un semestre — fijo, no se deriva de las fechas reales de
     * ningún periodo académico (ver SUPUESTO 1 del prompt de esta fase).
     */
    public const SEMESTER_WEEKS = 17;

    /** @var list<int> */
    public const VALID_EXTRA_MINUTES = [0, 15, 30];

    /**
     * Horas académicas (45 min cada una) más la fracción adicional (0, 15
     * o 30 min) de App\Models\TeacherPeriodExtraMinutes, en minutos
     * totales.
     */
    public static function academicHoursToMinutes(int $academicHours, int $extraMinutes = 0): int
    {
        return ($academicHours * self::ACADEMIC_HOUR_MINUTES) + $extraMinutes;
    }

    /**
     * El tope semanal de EmploymentTypeHourLimit (horas de 60 min) a
     * minutos, para comparar en la misma unidad que academicHoursToMinutes().
     */
    public static function weeklyLimitMinutes(int $weeklyHourLimit): int
    {
        return $weeklyHourLimit * self::CLOCK_HOUR_MINUTES;
    }

    /**
     * 0 si $totalMinutes no supera el tope (llegar justo al tope se
     * acepta); el exceso en minutos si lo supera.
     */
    public static function exceedsBy(int $totalMinutes, int $limitMinutes): int
    {
        return max(0, $totalMinutes - $limitMinutes);
    }

    public static function semesterMinutes(int $weeklyMinutes): int
    {
        return $weeklyMinutes * self::SEMESTER_WEEKS;
    }

    /**
     * "N horas académicas" o "N horas académicas + M min" — nunca
     * "+ 0 min" cuando el resto es exacto.
     */
    public static function describeMinutes(int $minutes): string
    {
        $academicHours = intdiv($minutes, self::ACADEMIC_HOUR_MINUTES);
        $remainder = $minutes % self::ACADEMIC_HOUR_MINUTES;

        $label = $academicHours.' '.($academicHours === 1 ? 'hora académica' : 'horas académicas');

        return $remainder > 0 ? "{$label} + {$remainder} min" : $label;
    }

    /**
     * Las 3 únicas fracciones que ofrece el selector de la pantalla de
     * distribución: se muestran como decimal (0,33 / 0,66) pero se
     * guardan y se calculan en minutos exactos.
     */
    public static function fractionToMinutes(float $fraction): int
    {
        return match (true) {
            $fraction === 0.0 => 0,
            $fraction === 0.33 => 15,
            $fraction === 0.66 => 30,
            default => throw new InvalidArgumentException("Fracción inválida: {$fraction}"),
        };
    }
}
