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

    public function view(User $user, Deliverable $deliverable): bool
    {
        return $this->canManage($user, $deliverable);
    }

    public function update(User $user, Deliverable $deliverable): bool
    {
        return $this->canManage($user, $deliverable);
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
}
