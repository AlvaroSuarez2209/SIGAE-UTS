<?php

namespace App\Services\Reviews;

use App\Enums\RoleName;
use App\Models\Activity;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\Leadership;
use App\Models\TeacherAssignment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prompt 2 (líderes por actividad y orden de revisión), RF8: único lugar
 * del código que decide quién revisa una evidencia — los prompts 3, 5, 13
 * y 14 deben llamar a esta clase en vez de repetir la regla. Reemplaza la
 * lógica que antes vivía repartida entre Evidence::isReviewableBy() y
 * User::canLeadAssignment() (Evidence::scopeReviewableBy() sigue siendo
 * una segunda expresión de la MISMA regla, en SQL, por rendimiento en
 * listados — ver su propio docblock allá).
 *
 * Orden (se detiene en el primer nivel con al menos un revisor vigente,
 * tras excluir siempre al autor — RF9):
 *   0. Revisor asignado (prompt 5, RF4-RF16) — ver assignedReviewersFor().
 *   1. Líder de la actividad.
 *   2. Líder del subcomponente (si la actividad tiene uno asignado).
 *   3. Líder del componente.
 *   4. Líder de todo el programa.
 *   5. Coordinación (todos los coordinadores activos, igual que hoy).
 *   6. Administrador — SOLO si el paso 5 queda vacío tras excluir al
 *      autor (RF14: "si el autor es el único coordinador, pasa al
 *      administrador").
 *
 * Dos casos saltan directo al paso 5 (y pueden llegar al 6), ignorando a
 * propósito cualquier liderazgo de "todo el programa" que exista (CA4):
 * un compromiso transversal (nunca tiene actividad) y una actividad
 * marcada "Sin líder" (RF10, Activity::no_leader). Un revisor asignado
 * (nivel 0) nunca se salta por esto — RF14/RF16 lo ponen primero, sin
 * excepción.
 */
class ReviewerResolver
{
    public static function reviewersFor(Evidence $evidence): Collection
    {
        $assigned = self::excludingAuthor($evidence, self::assignedReviewersFor($evidence));

        if ($assigned->isNotEmpty()) {
            return $assigned;
        }

        return self::leadershipCascadeFor($evidence);
    }

    /**
     * Niveles 1-6 solos, sin pasar por el revisor asignado (nivel 0) —
     * Prompt 5, RF22: App\Services\Reports\ReportBuilder lo usa para la
     * columna "Líder(es)" (quién lidera la actividad, exista o no un
     * revisor asignado encima), por separado de la columna "Revisor"
     * (reviewersFor(), quién de verdad decide ahora mismo).
     */
    public static function leadershipCascadeFor(Evidence $evidence): Collection
    {
        if ($evidence->deliverable->isCrossCutting()) {
            return self::coordinationOrAdministrator($evidence);
        }

        $assignment = $evidence->matchingTeacherAssignment();

        if (! $assignment) {
            return self::coordinationOrAdministrator($evidence);
        }

        $activity = $evidence->deliverable->activity;

        if ($activity->no_leader) {
            return self::coordinationOrAdministrator($evidence);
        }

        foreach (self::levelSpecs($activity) as [$activityId, $subcomponentId, $componentId]) {
            $users = self::excludingAuthor(
                $evidence,
                self::usersAtLevel($assignment, $activityId, $subcomponentId, $componentId)
            );

            if ($users->isNotEmpty()) {
                return $users;
            }
        }

        return self::coordinationOrAdministrator($evidence);
    }

    public static function canReview(User $user, Evidence $evidence): bool
    {
        if ($user->id === $evidence->user_id) {
            return false;
        }

        return self::reviewersFor($evidence)->contains(fn (User $candidate) => $candidate->id === $user->id);
    }

    /**
     * ¿Existe AL MENOS UN líder vigente cubriendo este ámbito, en
     * cualquiera de los 4 niveles, sea quien sea? Usado por
     * Evidence::scopeReviewableBy() para saber si el respaldo de
     * Coordinación/Administrador aplica a una actividad concreta, sin
     * tener que resolver quién exactamente.
     */
    public static function hasAnyLeaderCovering(TeacherAssignment $assignment, Activity $activity): bool
    {
        foreach (self::levelSpecs($activity) as [$activityId, $subcomponentId, $componentId]) {
            if (self::leadershipQueryAtLevel($assignment, $activityId, $subcomponentId, $componentId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prompt 5 (revisores asignados y reparto), RF4/RF10/RF15/RF16: nivel
     * 0 real. null (sin revisor asignado) devuelve vacío — todo sigue
     * funcionando como en el prompt 2. 'shared' (RF10) devuelve todo el
     * pool activo (cualquiera decide, RF10: "basta la decisión de uno").
     * 'split' devuelve el revisor puntual de ESTE destinatario — si está
     * inactivo (RF15: "si el revisor se desactiva") o nunca se le asignó
     * uno, devuelve vacío y reviewersFor() cae sola a la cascada de
     * líderes/coordinación/administrador, exactamente igual que si nunca
     * hubiera existido un revisor asignado.
     *
     * Lee de relaciones ya cargadas cuando existen (mismo criterio que
     * Deliverable::recipientIsMandatory()) para no disparar una consulta
     * nueva por evidencia en un listado — ver el docblock de
     * scopeReviewableBy() para la versión en SQL de esta misma regla.
     */
    private static function assignedReviewersFor(Evidence $evidence): Collection
    {
        $deliverable = $evidence->deliverable;

        return match ($deliverable->reviewer_sharing_mode) {
            'shared' => self::onlyActive(
                $deliverable->relationLoaded('reviewers') ? $deliverable->reviewers : $deliverable->reviewers()->get()
            ),
            'split' => self::splitReviewerFor($deliverable, $evidence->user_id),
            default => collect(),
        };
    }

    private static function splitReviewerFor(Deliverable $deliverable, int $recipientUserId): Collection
    {
        if ($deliverable->relationLoaded('recipients')) {
            $reviewerId = $deliverable->recipients->firstWhere('id', $recipientUserId)?->pivot->reviewer_id;
        } else {
            $reviewerId = DB::table('deliverable_recipients')
                ->where('deliverable_id', $deliverable->id)
                ->where('user_id', $recipientUserId)
                ->value('reviewer_id');
        }

        if ($reviewerId === null) {
            return collect();
        }

        $reviewer = User::find($reviewerId);

        return $reviewer && $reviewer->is_active ? collect([$reviewer]) : collect();
    }

    private static function onlyActive(Collection $users): Collection
    {
        return $users->filter(fn (User $user) => $user->is_active)->values();
    }

    /**
     * Los 4 niveles de RF8, en orden, como [activityId, subcomponentId,
     * componentId] (exactamente uno lleno, o los 3 null = todo el
     * programa) — se salta el nivel subcomponente si la actividad no
     * pertenece a ninguno, en vez de ofrecer un nivel que nunca podría
     * tener un líder.
     */
    private static function levelSpecs(Activity $activity): array
    {
        $levels = [[$activity->id, null, null]];

        if ($activity->subcomponent_id) {
            $levels[] = [null, $activity->subcomponent_id, null];
        }

        $levels[] = [null, null, $activity->component_id];
        $levels[] = [null, null, null];

        return $levels;
    }

    private static function leadershipQueryAtLevel(TeacherAssignment $assignment, ?int $activityId, ?int $subcomponentId, ?int $componentId)
    {
        return Leadership::query()
            ->where('academic_period_id', $assignment->academic_period_id)
            ->where('program_unit_id', $assignment->program_unit_id)
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->atLevel($activityId, $subcomponentId, $componentId);
    }

    private static function usersAtLevel(TeacherAssignment $assignment, ?int $activityId, ?int $subcomponentId, ?int $componentId): Collection
    {
        $userIds = self::leadershipQueryAtLevel($assignment, $activityId, $subcomponentId, $componentId)->pluck('user_id');

        return User::whereIn('id', $userIds)->get();
    }

    /**
     * Visibilidad pública desde el prompt 3 (la exención debe ser
     * validada): App\Services\Exemptions\ExemptionDeciderResolver la
     * reutiliza tal cual para RF9/RF10 (un líder nunca decide su propia
     * solicitud ni la de otro líder; cae directo a este mismo respaldo).
     */
    public static function coordinationOrAdministrator(Evidence $evidence): Collection
    {
        $coordinators = self::excludingAuthor($evidence, Evidence::coordinationUsers());

        if ($coordinators->isNotEmpty()) {
            return $coordinators;
        }

        return self::excludingAuthor(
            $evidence,
            User::whereHas('roles', fn ($query) => $query->where('name', RoleName::Administrator->value))
                ->where('is_active', true)
                ->get()
        );
    }

    private static function excludingAuthor(Evidence $evidence, Collection $users): Collection
    {
        return $users->reject(fn (User $user) => $user->id === $evidence->user_id)->values();
    }
}
