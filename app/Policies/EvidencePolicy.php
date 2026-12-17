<?php

namespace App\Policies;

use App\Enums\EvidenceStatus;
use App\Enums\RoleName;
use App\Models\Evidence;
use App\Models\ExemptionRequest;
use App\Models\User;

class EvidencePolicy
{
    public function view(User $user, Evidence $evidence): bool
    {
        return $evidence->isViewableBy($user);
    }

    public function update(User $user, Evidence $evidence): bool
    {
        return $user->id === $evidence->user_id;
    }

    public function review(User $user, Evidence $evidence): bool
    {
        return $evidence->isReviewableBy($user);
    }

    /**
     * "Permiso especial" para reabrir una evidencia ya aprobada — exige
     * quedar registrado en la bitácora de auditoría (módulo 10). El chequeo
     * de estado vive aquí (no solo en ReviewShow::reopen()) para que
     * Gate::denies('reopen', ...) refleje la regla completa — lo necesita
     * ReviewShow::mount(), que autoriza la página si el usuario puede
     * revisar O reabrir, y antes dejaba pasar a un Administrador que en
     * realidad no podía hacer nada útil ahí (reopen() sobre una evidencia
     * no aprobada no hacía nada, pero la policy por sí sola no lo reflejaba).
     */
    public function reopen(User $user, Evidence $evidence): bool
    {
        return $user->hasRole(RoleName::Administrator) && $evidence->status === EvidenceStatus::Approved;
    }

    /**
     * Prompt 3 (la exención debe ser validada), RF1/RF12/RF20: el docente
     * ya NO puede eximirse a sí mismo de un solo clic — debe pasar por
     * ExemptionRequest (ver requestExemption()/withdrawExemptionRequest()
     * más abajo y App\Models\ExemptionRequest::approve()). Administrador/
     * Coordinación conservan la capacidad de marcar/quitar una exención de
     * forma directa sobre la evidencia de OTRO, pero nunca sobre la suya
     * propia (RF12: "nadie decide su propia solicitud, por ningún
     * camino" — esto incluye el camino directo, no solo la solicitud).
     *
     * Bloqueado en Enviada (hay una revisión en curso), Aprobada (el
     * resultado ya es definitivo) y Exenta (usar removeExemption).
     * Cualquier otro estado es elegible, incluyendo Borrador y Vencida.
     */
    public function markExempt(User $user, Evidence $evidence): bool
    {
        return $user->id !== $evidence->user_id
            && $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])
            && ! in_array($evidence->status, [EvidenceStatus::Submitted, EvidenceStatus::Approved, EvidenceStatus::Exempt], true);
    }

    public function removeExemption(User $user, Evidence $evidence): bool
    {
        return $user->id !== $evidence->user_id
            && $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])
            && $evidence->status === EvidenceStatus::Exempt;
    }

    /**
     * RF1/RF7: el dueño de la evidencia pide la exención (nunca otra
     * persona en su nombre) — solo mientras esté en un estado editable y
     * el periodo siga abierto; nunca si ya está Aprobada ni si ya hay una
     * solicitud pendiente (RF5, ver ExemptionRequest::pendingFor()).
     */
    public function requestExemption(User $user, Evidence $evidence): bool
    {
        return $user->id === $evidence->user_id
            && ! in_array($evidence->status, [EvidenceStatus::Submitted, EvidenceStatus::Approved, EvidenceStatus::Exempt], true)
            && $evidence->deliverable->acceptsEvidenceSubmissions()
            && ! ExemptionRequest::pendingFor($evidence);
    }

    /**
     * RF6: el dueño puede retirar su propia solicitud en cualquier
     * momento mientras siga Pendiente.
     */
    public function withdrawExemptionRequest(User $user, Evidence $evidence): bool
    {
        return $user->id === $evidence->user_id;
    }
}
