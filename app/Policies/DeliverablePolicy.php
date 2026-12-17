<?php

namespace App\Policies;

use App\Enums\RoleName;
use App\Models\Deliverable;
use App\Models\User;
use App\Services\LeadershipScope;

/**
 * Ajuste de permisos (líder en Entregables/Plantillas): única fuente de la
 * regla de ámbito del líder sobre Entregables — nunca repartida en
 * condicionales por los distintos componentes Livewire (DeliverableForm,
 * DeliverableIndex, DeliverableRecipients). Administrador y Coordinación
 * nunca se restringen (Coordinación no tiene, hoy, ninguna limitación por
 * programa para Entregables — a diferencia de UserPolicy/Usuarios, ver
 * User::isRestrictedToOwnProgramUnit(), que es exclusiva de esa pantalla).
 */
class DeliverablePolicy
{
    public function create(User $user): bool
    {
        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])) {
            return true;
        }

        if ($user->hasRole(RoleName::Leader)) {
            return LeadershipScope::hasAnyVigenteLeadership($user);
        }

        return false;
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas, punto 2): VER
     * sigue siendo solo de ámbito (nunca de autoría) — el líder debe
     * seguir viendo en el listado los entregables de otros líderes,
     * Coordinación o Administrador dentro de su propio ámbito, aunque no
     * pueda tocarlos (ver canManageOwn()).
     */
    public function view(User $user, Deliverable $deliverable): bool
    {
        return $this->canManage($user, $deliverable);
    }

    /**
     * A diferencia de view(), EDITAR exige además ser el autor — mismo
     * criterio que DeliverableTemplatePolicy::update().
     */
    public function update(User $user, Deliverable $deliverable): bool
    {
        return $this->canManageOwn($user, $deliverable);
    }

    /**
     * Administrador/Coordinación mantienen su comportamiento actual (sin
     * restricción); el líder solo sobre los suyos propios, y nunca si ya
     * tienen evidencia (deliverable_reference_files/evidences son
     * historial real — ver CatalogDeletionChecker::blockersForDeliverable()).
     */
    public function delete(User $user, Deliverable $deliverable): bool
    {
        if ($user->hasRole(RoleName::Administrator)) {
            return true;
        }

        // Coordinación nunca pudo eliminar (sin cambios) — se comprueba
        // antes de canManageOwn() porque esa delega en canManage(), que
        // SÍ le concede alcance total a Coordinación (para ver/editar),
        // cosa que aquí no aplica.
        if ($user->hasRole(RoleName::Coordination)) {
            return false;
        }

        return $this->canManageOwn($user, $deliverable);
    }

    /**
     * Prompt 5 (revisores asignados y reparto), RF4/RF5/RF6: mismo ámbito
     * que update() (RF5: nunca en transversales ni fuera de su actividad)
     * más el candado de RF6 — una vez Coordinación/Administrador asignó o
     * cambió el pool de este entregable, un Líder ya no puede volver a
     * guardar aquí (CA6), aunque sí puede seguir viendo la pantalla (ver
     * App\Livewire\Deliverables\DeliverableReviewers::mount(), que exige
     * 'view', no esta — el candado solo bloquea la acción de guardar).
     */
    public function assignReviewers(User $user, Deliverable $deliverable): bool
    {
        return $this->canManageOwn($user, $deliverable) && ! $deliverable->reviewersLockedFor($user);
    }

    /**
     * Comprobación de ámbito en el momento de guardar (crear o editar),
     * antes de que exista (o se persista) un Deliverable — DeliverableForm
     * la usa para rechazar en servidor un periodo/actividad fuera del
     * ámbito del líder, incluida una petición manipulada que nunca pasó por
     * los selectores ya filtrados de la vista. Un líder nunca puede crear
     * un entregable transversal (sin actividad) — esa combinación queda
     * exclusiva de administrador/coordinación.
     *
     * Gate::authorize('createWithinScope', [Deliverable::class, ...]) exige
     * ese primer elemento solo para resolver esta policy —
     * Gate::callPolicyMethod() lo quita del array antes de llamar a este
     * método, así que aquí no aparece como parámetro.
     */
    public function createWithinScope(User $user, int $academicPeriodId, string $scopeType, ?int $activityId): bool
    {
        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])) {
            return true;
        }

        if (! $user->hasRole(RoleName::Leader)) {
            return false;
        }

        if ($scopeType !== 'activity' || $activityId === null) {
            return false;
        }

        return LeadershipScope::canLeadActivityInPeriod($user, $academicPeriodId, $activityId);
    }

    private function canManage(User $user, Deliverable $deliverable): bool
    {
        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])) {
            return true;
        }

        if (! $user->hasRole(RoleName::Leader) || $deliverable->isCrossCutting()) {
            return false;
        }

        return LeadershipScope::canLeadActivityInPeriod($user, $deliverable->academic_period_id, $deliverable->activity_id);
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas, punto 2): lo
     * mismo que canManage(), pero además exige autoría para el líder —
     * un entregable con created_by null (creado antes de esta columna)
     * queda exclusivo de administrador/coordinación, igual que una
     * plantilla sin autor (ver DeliverableTemplatePolicy::update()).
     * Administrador/Coordinación nunca pasan por aquí: ya volvieron
     * true en canManage().
     */
    private function canManageOwn(User $user, Deliverable $deliverable): bool
    {
        if (! $this->canManage($user, $deliverable)) {
            return false;
        }

        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])) {
            return true;
        }

        return $deliverable->created_by === $user->id;
    }
}
