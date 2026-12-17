<?php

namespace App\Services\Distribution;

use InvalidArgumentException;

/**
 * Prompt 1 (horas con decimales): las horas de cada actividad son horas
 * académicas (45 min) con hasta 2 decimales
 * (`teacher_assignments.assigned_hours` es `decimal(5,2)`), mientras que el
 * tope semanal por tipo de vinculación vive en horas de 60 min
 * (EmploymentTypeHourLimit). Nada de esto se compara en floats:
 *
 * - Horas académicas -> CENTIHORAS (horas académicas x 100, enteras):
 *   "5,33" -> 533; "0,66" -> 66; "4" -> 400.
 * - La decisión de aceptar/rechazar (RF5: suma x 45 + minutos de fracción
 *   <= tope x 60) se hace en CENTIMINUTOS (minutos x 100, enteros): una
 *   centihora x 45 da centiminutos EXACTOS, sin ninguna división —
 *   533 centihoras -> 23.985 centiminutos (239,85 min), nunca
 *   240 min por redondear antes de comparar. Redondear antes de comparar
 *   aceptaría 26,67 en medio tiempo (26,67 x 45 = 1.200,15 min, que SÍ
 *   supera el tope de 1.200 min, pero redondea a 1.200 exactos).
 * - Los mensajes ("llega a X horas académicas, tope Y, reduce Z") se arman
 *   en CENTIHORAS, no en centiminutos: la fracción adicional entra ahí con
 *   su etiqueta aproximada ya usada en pantalla (15 min = "0,33", 30 min =
 *   "0,66" — aproximaciones conocidas de 1/3 y 2/3, nunca exactas). Son dos
 *   unidades a propósito: centiminutos para decidir (exacto, real),
 *   centihoras con la etiqueta aproximada para mostrar (coherente con lo
 *   que el propio selector de fracción ya le muestra a Coordinación).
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
     * ningún periodo académico (ver docs/reglas-sigae.md: no cambiar este
     * 17 aunque el periodo real abarque más semanas).
     */
    public const SEMESTER_WEEKS = 17;

    /** @var list<int> */
    public const VALID_EXTRA_MINUTES = [0, 15, 30];

    /**
     * Convierte un valor decimal (string, con coma o punto, hasta 2
     * decimales — AssignmentForm ya normaliza y valida el formato antes de
     * llegar aquí) a centihoras (horas académicas x 100), SIN pasar por
     * float: "5,33" -> 533; "4" -> 400; "0,66" -> 66. Cualquier decimal
     * más allá del segundo se trunca (no se redondea), ya que la
     * validación de AssignmentForm nunca deja pasar un tercer decimal.
     */
    public static function hundredthsFromDecimalString(string $value): int
    {
        $value = str_replace(',', '.', trim($value));
        [$whole, $decimal] = array_pad(explode('.', $value, 2), 2, '0');

        $whole = $whole === '' ? '0' : $whole;
        $decimal = str_pad(substr($decimal, 0, 2), 2, '0', STR_PAD_RIGHT);

        return ((int) $whole) * 100 + (int) $decimal;
    }

    /**
     * "53,33" / "5" / "0,66" — nunca ceros sobrantes (RF8).
     */
    public static function formatHundredthsAsDecimal(int $hundredths): string
    {
        $whole = intdiv($hundredths, 100);
        $decimal = $hundredths % 100;

        if ($decimal === 0) {
            return (string) $whole;
        }

        $decimalDigits = rtrim(str_pad((string) $decimal, 2, '0', STR_PAD_LEFT), '0');

        return "{$whole},{$decimalDigits}";
    }

    /**
     * Centihoras EXACTAS a centiminutos (x45, sin ninguna división): la
     * unidad en la que de verdad se decide si una suma cabe en el tope
     * (RF5). 533 centihoras (5,33 horas académicas) -> 23.985 centiminutos
     * (239,85 min).
     */
    public static function centiminutesFromHundredths(int $hundredths): int
    {
        return $hundredths * self::ACADEMIC_HOUR_MINUTES;
    }

    /**
     * Minutos de la fracción adicional (0, 15 o 30) a centiminutos, para
     * sumarlos junto a centiminutesFromHundredths() en la misma unidad.
     */
    public static function centiminutesFromExtraMinutes(int $extraMinutes): int
    {
        return $extraMinutes * 100;
    }

    /**
     * El tope semanal de EmploymentTypeHourLimit (horas de 60 min) a
     * centiminutos — tope x 60 x 100, siempre un múltiplo exacto de 100
     * porque el tope mismo es un entero de horas de 60 min.
     */
    public static function weeklyLimitCentiminutes(int $weeklyHourLimit): int
    {
        return $weeklyHourLimit * self::CLOCK_HOUR_MINUTES * 100;
    }

    /**
     * 0 si $totalCentiminutes no supera el tope (llegar justo al tope se
     * acepta); el exceso en centiminutos si lo supera.
     */
    public static function exceedsByCentiminutes(int $totalCentiminutes, int $limitCentiminutes): int
    {
        return max(0, $totalCentiminutes - $limitCentiminutes);
    }

    /**
     * El tope semanal (horas de 60 min) a centihoras de hora académica —
     * floor, nunca redondeo hacia arriba: floor(horas x 60 x 100 / 45). 40
     * h -> 5.333 (53,33 horas académicas); 20 h -> 2.666 (26,66). Es la
     * cifra "tope" (Y) que se muestra en el mensaje de rechazo y en la
     * pantalla de Topes de horas — nunca se usa para decidir aceptar o
     * rechazar (eso lo hace weeklyLimitCentiminutes(), exacto).
     */
    public static function weeklyLimitHundredths(int $weeklyHourLimit): int
    {
        return intdiv($weeklyHourLimit * self::CLOCK_HOUR_MINUTES * 100, self::ACADEMIC_HOUR_MINUTES);
    }

    /**
     * Centihoras-equivalente de la fracción adicional, SOLO para mostrar
     * en los mensajes y totales en pantalla — las mismas etiquetas
     * aproximadas que ya usa el selector de fracción (15 min = "0,33", 30
     * min = "0,66": aproximaciones de 1/3 y 2/3, nunca exactas). La
     * decisión real de aceptar/rechazar nunca pasa por aquí, usa
     * centiminutesFromExtraMinutes() (exacto, en minutos).
     */
    public static function extraMinutesLabelHundredths(int $extraMinutes): int
    {
        return match ($extraMinutes) {
            0 => 0,
            15 => 33,
            30 => 66,
            default => throw new InvalidArgumentException("Fracción inválida: {$extraMinutes}"),
        };
    }

    /**
     * "53,33 horas académicas (2.400 min)" — formato único para mostrar un
     * total o un tope en centihoras junto a su equivalencia en minutos
     * (siempre exacta aquí: nunca se llama con una cifra que mezcle la
     * fracción adicional, solo con topes o sumas de asignaciones).
     */
    public static function describeHundredths(int $hundredths): string
    {
        $hoursLabel = self::formatHundredthsAsDecimal($hundredths);
        $minutesLabel = number_format(intdiv($hundredths * self::ACADEMIC_HOUR_MINUTES, 100), 0, ',', '.');

        return "{$hoursLabel} horas académicas ({$minutesLabel} min)";
    }

    /**
     * Acumulado del semestre (17 semanas): el total semanal, en centihoras
     * de hora académica, x 17 — multiplicación entera exacta, nunca pierde
     * precisión (RF10).
     */
    public static function semesterHundredths(int $weeklyHundredths): int
    {
        return $weeklyHundredths * self::SEMESTER_WEEKS;
    }

    /**
     * Prompt 4 (quién entrega), RF1: tope de Cátedra a centiminutos — a
     * diferencia de weeklyLimitCentiminutes() (que convierte de horas de 60
     * min), aquí el tope YA está en horas académicas (45 min) directas, así
     * que la conversión es la misma que centiminutesFromHundredths() sobre
     * el tope expresado en centihoras (tope entero x 100). "20 horas
     * académicas" -> 2.000 centihoras -> 90.000 centiminutos (900 min).
     * Nunca se multiplica por 60 — esa es justo la conversión que esta
     * vinculación NO debe usar (ver docs/reglas-sigae.md).
     */
    public static function catedraLimitCentiminutes(int $academicHourLimit): int
    {
        return self::centiminutesFromHundredths($academicHourLimit * 100);
    }
}
