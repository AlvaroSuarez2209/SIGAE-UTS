<?php

namespace App\Services;

use App\Models\AcademicPeriod;
use App\Models\TeacherAssignment;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * IDs de los docentes bajo el ámbito de liderazgo vigente de un líder en un
 * periodo — misma noción de vigencia que User::canLeadAssignment()
 * (starts_at <= now <= ends_at o sin fin), aplicada "al revés": en vez de
 * responder "¿puede este líder revisar ESTA asignación puntual?", resuelve
 * "¿qué asignaciones caen bajo alguno de los liderazgos vigentes de este
 * líder?". Usado por el filtro "líder" del Dashboard (Coordinación) y del
 * informe Consolidado (Prioridad 6) — antes de esto, cada uno habría
 * reimplementado la misma lógica de vigencia por separado.
 */
class LeadershipScope
{
    public static function teacherIdsLedBy(User $leader, AcademicPeriod $period): Collection
    {
        $leaderships = $leader->leaderships()
            ->where('academic_period_id', $period->id)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->get();

        return $leaderships
            ->flatMap(function ($leadership) use ($period) {
                $query = TeacherAssignment::where('academic_period_id', $period->id)
                    ->where('program_unit_id', $leadership->program_unit_id);

                if ($leadership->activity_id) {
                    $query->where('activity_id', $leadership->activity_id);
                }

                return $query->pluck('user_id');
            })
            ->unique()
            ->values();
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): ¿tiene este
     * usuario AL MENOS un liderazgo vigente, en cualquier periodo? Es la
     * comprobación "gruesa" para decidir si puede crear algo en absoluto
     * (DeliverablePolicy::create()/DeliverableTemplatePolicy::create()) y
     * para el estado vacío de DeliverableIndex/TemplateIndex ("no tienes un
     * liderazgo vigente"). Nunca cachea el resultado entre peticiones — se
     * vuelve a consultar en cada request, para que perder el liderazgo
     * vigente quite el acceso de inmediato.
     */
    public static function hasAnyVigenteLeadership(User $user): bool
    {
        return $user->leaderships()
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->exists();
    }

    /**
     * IDs de periodo donde este usuario tiene al menos un liderazgo
     * vigente — usado para acotar el selector de periodo de DeliverableForm
     * y el filtro de periodo de DeliverableIndex a lo que el líder puede
     * de verdad gestionar.
     */
    public static function ledPeriodIds(User $user): Collection
    {
        return $user->leaderships()
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->pluck('academic_period_id')
            ->unique()
            ->values();
    }

    /**
     * IDs de actividad que este usuario lidera (con liderazgo vigente) en
     * un periodo dado. A diferencia de teacherIdsLedBy() (que resuelve
     * docentes a partir de TeacherAssignment), esto resuelve ACTIVIDADES:
     * si el liderazgo trae activity_id, es esa única actividad; si no (todo
     * el programa), son todas las actividades que de verdad tengan alguna
     * asignación docente en ese programa+periodo — Activity no tiene
     * program_unit_id propio (es un catálogo independiente de ProgramUnit),
     * así que "actividades del programa" solo existe, en la práctica, a
     * través de TeacherAssignment.
     */
    public static function ledActivityIdsInPeriod(User $user, int $academicPeriodId): Collection
    {
        $leaderships = $user->leaderships()
            ->where('academic_period_id', $academicPeriodId)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->get();

        return $leaderships
            ->flatMap(function ($leadership) use ($academicPeriodId) {
                if ($leadership->activity_id) {
                    return [$leadership->activity_id];
                }

                return TeacherAssignment::where('academic_period_id', $academicPeriodId)
                    ->where('program_unit_id', $leadership->program_unit_id)
                    ->pluck('activity_id');
            })
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * ¿Puede este usuario gestionar (crear/editar) un entregable ligado a
     * esta actividad, en este periodo, por alguno de sus liderazgos
     * vigentes? Entregables transversales (sin actividad) nunca pasan por
     * aquí — quedan fuera del ámbito del líder (ver DeliverablePolicy).
     */
    public static function canLeadActivityInPeriod(User $user, int $academicPeriodId, int $activityId): bool
    {
        return self::ledActivityIdsInPeriod($user, $academicPeriodId)->contains($activityId);
    }
}
