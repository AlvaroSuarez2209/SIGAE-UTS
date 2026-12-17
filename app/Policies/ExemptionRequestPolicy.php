<?php

namespace App\Policies;

use App\Enums\ExemptionRequestStatus;
use App\Enums\RoleName;
use App\Models\ExemptionRequest;
use App\Models\User;
use App\Services\Exemptions\ExemptionDeciderResolver;

class ExemptionRequestPolicy
{
    /**
     * RF16: aprobar/rechazar — exige además que siga Pendiente (una
     * decisión ya tomada no se puede repetir desde aquí; RF19 cubre
     * revertir una exención YA aprobada, que es una acción distinta sobre
     * Evidence, no sobre esta solicitud).
     */
    public function decide(User $user, ExemptionRequest $exemptionRequest): bool
    {
        return $exemptionRequest->status === ExemptionRequestStatus::Pending
            && ExemptionDeciderResolver::canDecide($user, $exemptionRequest->evidence);
    }

    /**
     * RF22: el soporte adjunto solo lo ve el docente dueño, quien puede
     * decidir esta solicitud (no solo quien ya decidió — cualquiera que
     * esté en condiciones de hacerlo necesita poder revisarlo antes),
     * Coordinación y Administrador.
     */
    public function view(User $user, ExemptionRequest $exemptionRequest): bool
    {
        return $user->id === $exemptionRequest->evidence->user_id
            || $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])
            || ExemptionDeciderResolver::canDecide($user, $exemptionRequest->evidence);
    }
}
