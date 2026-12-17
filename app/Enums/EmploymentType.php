<?php

namespace App\Enums;

/**
 * Tipo de vinculación de un Docente/Líder — `users.employment_type` sigue
 * siendo una columna de texto plano, nunca cast a este enum, mismo
 * criterio que App\Enums\DocumentType (ver su docblock): el resto del
 * código (AssignmentForm, la importación) compara el valor crudo tal cual.
 *
 * Segunda revisión de la directora, punto 5: los 4 valores originales
 * (tiempo_completo, medio_tiempo_1m) tenían un error de nomenclatura —
 * "1M" quería decir "11M" (de febrero a diciembre, no "1 mes"). Se
 * renombran a *_11m y se agrega un quinto valor, tiempo_completo_4m, que
 * antes no existía (solo había medio_tiempo_4m). Ver la migración de
 * datos 2026_12_08_000002 para la conversión de los valores ya guardados.
 */
enum EmploymentType: string
{
    case Planta = 'planta';
    case TiempoCompleto11M = 'tiempo_completo_11m';
    case MedioTiempo11M = 'medio_tiempo_11m';
    case TiempoCompleto4M = 'tiempo_completo_4m';
    case MedioTiempo4M = 'medio_tiempo_4m';

    /**
     * Prompt 4 (quién entrega): sexto valor — a diferencia de los otros 5,
     * su tope semanal son horas ACADÉMICAS (45 min) directas, nunca horas
     * de 60 min convertidas (ver HourBudget::catedraLimitCentiminutes()) y
     * admite un aviso no bloqueante antes de llegar al tope real (ver
     * EmploymentTypeHourLimit::warning_hour_limit).
     */
    case Catedra = 'catedra';

    public function label(): string
    {
        return match ($this) {
            self::Planta => 'Planta',
            self::TiempoCompleto11M => 'Tiempo completo 11M',
            self::MedioTiempo11M => 'Medio tiempo 11M',
            self::TiempoCompleto4M => 'Tiempo completo 4M',
            self::MedioTiempo4M => 'Medio tiempo 4M',
            self::Catedra => 'Cátedra',
        };
    }

    /**
     * Vigencia dicha por la directora para cada tipo — puramente
     * descriptiva, nunca usada para validar fechas (eso es el punto B,
     * fase aparte). Los 11M (Planta incluida) se consideran continuos o
     * de febrero a diciembre; los 4M dependen de las fechas reales de
     * vinculación de cada docente (ver users.employment_starts_at/
     * employment_ends_at, fase B).
     */
    public function vigenciaDescription(): string
    {
        return match ($this) {
            self::Planta => 'Continua durante todo el año',
            self::TiempoCompleto11M, self::MedioTiempo11M => 'De febrero a diciembre',
            self::TiempoCompleto4M, self::MedioTiempo4M => '4 meses por semestre, según fechas',
            self::Catedra => 'Según fechas de vinculación, por periodo',
        };
    }

    /**
     * Fase B: los tipos de 4 meses son los únicos con fechas de vinculación
     * reales que importan — las que acotan qué entregables puede recibir el
     * docente (ver User::isEligibleRecipientOf()) y los únicos excluidos de
     * los entregables marcados "Entrega del intersemestral" (los 11M,
     * Planta incluida, sí trabajan en el intersemestral).
     */
    public function isFourMonth(): bool
    {
        return in_array($this, [self::TiempoCompleto4M, self::MedioTiempo4M], true);
    }

    /**
     * Prompt 4 (quién entrega), RF1: igual que isFourMonth() pero incluye
     * también Cátedra — mismo criterio de fechas de vinculación reales
     * (users.employment_starts_at/ends_at obligatorias en UserForm, misma
     * exclusión del intersemestral) que ya aplicaba a los tipos de 4 meses.
     * Se deja isFourMonth() intacto (nombre y alcance) para no romper su
     * semántica original; este método es el que ahora usan
     * User::isEligibleRecipientOf()/UserForm/TeacherImportService.
     */
    public function isDateBound(): bool
    {
        return $this->isFourMonth() || $this === self::Catedra;
    }

    /**
     * Prompt 4, RF1: solo Cátedra tiene tope semanal en horas académicas
     * (45 min) directas — los otros 5 se guardan y convierten en horas de
     * 60 min (ver HourBudget::weeklyLimitCentiminutes() vs.
     * HourBudget::catedraLimitCentiminutes()).
     */
    public function hasAcademicHourLimit(): bool
    {
        return $this === self::Catedra;
    }
}
